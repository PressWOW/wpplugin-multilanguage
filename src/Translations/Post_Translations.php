<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use Throwable;
use WP_Error;
use wpdb;

/** Capability-neutral post translation-group reads, mutations, replacements, and lifecycle publication. */
final class Post_Translations extends Abstract_Translation_Service {

	private static int $savepoint_sequence = 0;
	private Post_Link_Confirmation $confirmation;
	private ?Closure $type_validation_checkpoint;

	public function __construct( private Post_Translation_Repository $repository, Language_Catalog $languages, Language_Availability $availability, Cache_Versions $cache_versions, wpdb $wpdb, ?Language_Mutation_Barrier $barrier = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null, ?Post_Link_Confirmation $confirmation = null, ?callable $type_validation_checkpoint = null ) {
		parent::__construct( $repository, $languages, $availability, $cache_versions, $wpdb, 'post', array( $wpdb->posts, $wpdb->postmeta, $wpdb->prefix . 'pwmlang_post_translations' ), $barrier, $transaction, $publications );
		$this->confirmation               = $confirmation ?? new Post_Link_Confirmation();
		$this->type_validation_checkpoint = null === $type_validation_checkpoint ? null : Closure::fromCallable( $type_validation_checkpoint );
	}

	public function register_hooks(): void {
		add_action( 'deleted_post', array( $this, 'delete_post' ), 10, 2 );
	}

	public function accepts_language( string $language ): bool {
		try {
			$record = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		} catch ( DomainException ) {
			return false;
		}
		return null !== $record && $record->active && $this->availability->accepts_content_writes( $language );
	}

	public function attach( int $post_id, string $language, ?int $source_post_id = null ): Translation_Map {
		return $this->with_barrier(
			fn(): Translation_Map => $this->attach_object(
				$post_id,
				$language,
				$source_post_id,
				fn(): Repository_Mutation => null === $source_post_id ? $this->repository->insert_member_with_outcome( $post_id, $language, null ) : $this->repository->insert_member_from_source_with_outcome( $post_id, $language, $source_post_id )
			)
		);
	}

	public function replace( int $source_post_id, int $post_id, string $language, bool $confirmed = false, ?callable $authorize = null ): Translation_Map {
		try {
			return $this->replace_atomic( $source_post_id, $post_id, $language, $confirmed, $authorize, null );
		} catch ( Post_Link_Confirmation_Required ) {
			throw new Translation_Conflict( 'The translation change requires confirmation.', true );
		}
	}

	/** @param callable(): mixed $prepare Runs the safe direct-language mutation. */
	public function coordinated_replace( int $source_post_id, int $post_id, string $language, bool|string $confirmed, ?callable $authorize, callable $prepare ): Translation_Map {
		return $this->replace_atomic( $source_post_id, $post_id, $language, $confirmed, $authorize, $prepare );
	}

	public function unlink( int $post_id, ?callable $authorize = null ): Translation_Map {
		return $this->with_barrier(
			function () use ( $post_id, $authorize ): Translation_Map {
				$this->authorize_members( array( $post_id ), $authorize );
				return $this->unlink_object( $post_id );
			}
		);
	}

	public function change_language( int $post_id, string $language ): Translation_Map {
		return $this->change_language_with_outcome( $post_id, $language )->map;
	}

	public function change_language_with_outcome( int $post_id, string $language, ?callable $before_commit = null, ?callable $authorize = null ): Translation_Language_Change {
		return $this->with_barrier(
			function () use ( $post_id, $language, $before_commit, $authorize ): Translation_Language_Change {
				$this->authorize_members( array( $post_id ), $authorize );
				return $this->execute_language_change(
					$post_id,
					$language,
					fn(): Repository_Mutation => $this->repository->change_language(
						$post_id,
						$language,
						null === $before_commit ? null : static function ( array $c ) use ( $before_commit ): void {
							$before_commit( $c['old_language'] ?? '', $c['new_language'] );
						}
					)
				);
			}
		);
	}

	public function delete_post( mixed $post_id, mixed $post = null ): void {
		unset( $post );
		$this->handle_object_deleted( $post_id );
	}

	private function replace_atomic( int $source_post_id, int $post_id, string $language, bool|string $confirmed, ?callable $authorize, ?callable $prepare ): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier( fn(): Translation_Map => $this->replace_atomic( $source_post_id, $post_id, $language, $confirmed, $authorize, $prepare ) );
		}
		$this->authorize_members( array( $source_post_id, $post_id ), $authorize );
		$this->assert_language( $language );
		if ( ! $this->transaction->is_active() && 1 !== (int) $this->wpdb->get_var( 'SELECT @@session.autocommit' ) && ! $this->transaction->start() ) {
			throw new Translation_Conflict( 'The post translation transaction could not be started.' );
		}
		return $this->run_atomic(
			function () use ( $source_post_id, $post_id, $language, $confirmed, $authorize, $prepare ): Translation_Map {
				if ( null === $this->repository->find_by_object( $source_post_id ) ) {
					$src_lang = (string) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $source_post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
					$this->assert_language( $src_lang );
					$this->run_mutation( fn(): Repository_Mutation => $this->repository->insert_member_with_outcome( $source_post_id, $src_lang, null ), 'The source post translation group changed concurrently; retry.' );
				}
				if ( null !== $prepare ) {
					$prepared = $prepare();
					if ( $prepared instanceof WP_Error ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal error for the REST boundary.
						throw new Translation_Operation_Failed( $prepared );
					}
				}
				$state = $this->authoritative_compatible_state( $source_post_id, $post_id );
				$this->authorize_members( $state['members'], $authorize, false );
				return $this->replace_validated( $source_post_id, $post_id, $language, $confirmed, $state );
			}
		);
	}

	/** @param callable(): Translation_Map $operation */
	private function run_atomic( callable $operation ): Translation_Map {
		if ( ! $this->transaction->supports_transactions() || ! $this->transaction->is_active() ) {
			return $this->transaction->run( $operation );
		}
		$savepoint  = 'pwmlang_post_replace_' . ( ++self::$savepoint_sequence );
		$checkpoint = $this->publications->checkpoint();
		if ( ! $this->transaction->create_savepoint( $savepoint ) ) {
			throw new Translation_Conflict( 'The post translation savepoint could not be created.' );
		}
		try {
			$result = $this->transaction->run( $operation );
			if ( ! $this->transaction->release_savepoint( $savepoint ) ) {
				throw new Translation_Conflict( 'The post translation savepoint could not be released.' );
			}
			return $result;
		} catch ( Throwable $error ) {
			$rolled_back = $this->transaction->rollback_to_savepoint( $savepoint );
			$released    = $this->transaction->release_savepoint( $savepoint );
			try {
				$this->publications->rollback_to_checkpoint( $checkpoint );
			} catch ( Throwable ) {
				throw new Translation_Conflict( 'The post translation rollback cleanup could not be confirmed.' );
			}
			if ( ! $rolled_back || ! $released ) {
				throw new Translation_Conflict( 'The post translation rollback could not be confirmed.' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing original domain failure after confirmed rollback.
			throw $error;
		}
	}

	/** @return array{group:array<string,int>,source_group_id:string,target_group_id:?string,target_rows:array<int,array<string,mixed>>,members:array<int,int>} */
	private function authoritative_compatible_state( int $source_post_id, int $post_id ): array {
		try {
			$source_membership = $this->repository->find_by_object_for_update( $source_post_id );
			if ( null === $source_membership ) {
				throw new Translation_Conflict( 'The source post does not belong to a translation group.' );
			}
			$source_group_id = (string) $source_membership['group_id'];
			$rows            = $this->repository->find_group_for_update( $source_group_id );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The post translation group changed concurrently; retry.' );
		}
		if ( null !== $this->type_validation_checkpoint ) {
			( $this->type_validation_checkpoint )();
		}
		$group = array();
		foreach ( $rows as $row ) {
			$group[ (string) $row['language'] ] = (int) $row['post_id'];
		}
		try {
			$target_membership = $this->repository->find_by_object_for_update( $post_id );
			$target_group_id   = null === $target_membership ? null : (string) $target_membership['group_id'];
			$target_rows       = null !== $target_group_id && $target_group_id !== $source_group_id ? $this->repository->find_group_for_update( $target_group_id ) : array();
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The target post translation membership changed concurrently; retry.' );
		}
		$post_ids     = array_values( array_unique( array_merge( array( $source_post_id, $post_id ), array_values( $group ) ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Integer placeholder count constructed above and prepared inline.
		$posts = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID IN ({$placeholders}) ORDER BY ID FOR UPDATE", array_merge( array( $this->wpdb->posts ), $post_ids ) ), ARRAY_A );
		$types = is_array( $posts ) ? array_column( $posts, 'post_type', 'ID' ) : array();
		$type  = $types[ $source_post_id ] ?? null;
		if ( count( $types ) !== count( $post_ids ) || null === $type || 'revision' === $type || 1 !== count( array_unique( $types ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal error for the REST boundary.
			throw new Translation_Operation_Failed( new WP_Error( 'pwmlang_invalid_assignment', __( 'Translations must use the same content type.', 'presswow-multilanguage' ), array( 'status' => 400 ) ) );
		}
		return array(
			'group'           => $group,
			'source_group_id' => $source_group_id,
			'target_group_id' => $target_group_id,
			'target_rows'     => $target_rows,
			'members'         => array_values( array_unique( array_merge( $post_ids, array_map( 'intval', array_column( $target_rows, 'post_id' ) ) ) ) ),
		);
	}

	/** @param array{group:array<string,int>,source_group_id:string,target_group_id:?string,target_rows:array<int,array<string,mixed>>,members:array<int,int>} $state */
	private function replace_validated( int $source_post_id, int $post_id, string $language, bool|string $confirmed, array $state ): Translation_Map {
		$occupied = $state['group'][ $language ] ?? null;
		$effects  = array();
		if ( null !== $state['target_group_id'] && $state['target_group_id'] !== $state['source_group_id'] ) {
			$effects[] = 'leave_other_group';
		}
		if ( null !== $occupied && $post_id !== $occupied ) {
			$effects[] = 'replace_occupied_language';
		}
		if ( array() !== $effects && true !== $confirmed ) {
			$source_group_id = $state['source_group_id'];
			$source_group    = $state['group'];
			$target_group_id = $state['target_group_id'];
			$target_group    = array_map(
				static fn( array $r ): array => array(
					'group_id' => (string) $r['group_id'],
					'post_id'  => (int) $r['post_id'],
					'language' => (string) $r['language'],
				),
				$state['target_rows']
			);
			$fingerprint     = hash( 'sha256', (string) wp_json_encode( compact( 'source_group_id', 'source_group', 'target_group_id', 'target_group', 'occupied' ) ) );
			if ( ! is_string( $confirmed ) || ! $this->confirmation->verifies( $confirmed, $source_post_id, $post_id, $language, $effects, $fingerprint ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal state for the REST boundary.
				throw new Post_Link_Confirmation_Required( $effects, $fingerprint );
			}
		}
		$this->run_mutation(
			fn(): Repository_Mutation => null === $state['target_group_id'] && null === $occupied ? $this->repository->insert_member_from_source_with_outcome( $post_id, $language, $source_post_id ) : $this->repository->replace_member_from_source( $source_post_id, $post_id, $language, array() !== $effects ),
			'The post could not replace the requested translation membership.',
			true
		);
		return $this->get_map( $post_id );
	}

	/**
	 * @param array<int, int>                     $seed
	 * @param callable(array<int, int>):bool|null $authorize
	 */
	private function authorize_members( array $seed, ?callable $authorize, bool $expand = true ): void {
		if ( null === $authorize ) {
			return;
		}
		$members = array_values( array_unique( array_filter( array_map( 'intval', $seed ) ) ) );
		if ( $expand ) {
			$visited = array();
			foreach ( $members as $post_id ) {
				$group_id = (string) ( $this->repository->find_by_object( $post_id )['group_id'] ?? '' );
				if ( '' !== $group_id && ! isset( $visited[ $group_id ] ) ) {
					$visited[ $group_id ] = true;
					foreach ( $this->repository->find_group( $group_id ) as $row ) {
						$members[] = (int) $row['post_id'];
					}
				}
			}
			$members = array_values( array_unique( array_filter( $members ) ) );
		}
		sort( $members, SORT_NUMERIC );
		if ( ! $authorize( $members ) ) {
			throw new Translation_Authorization( 'The current user cannot edit every affected post.' );
		}
	}
}
