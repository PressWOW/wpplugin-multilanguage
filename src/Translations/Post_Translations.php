<?php
/**
 * Post translation groups.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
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
use WeakMap;
use WP_Error;
use WP_Post;
use wpdb;

/**
 * Provides capability-neutral post translation-group reads, mutations, replacements, and lifecycle publication.
 */
final class Post_Translations implements Hookable {

	private const SENTINEL_KEY = 'map_sentinel_posts';

	private const CACHE_GROUP = 'pwmlang_database';

	private static int $savepoint_sequence = 0;

	private static int $lifecycle_sequence = 0;

	/** @var WeakMap<self, wpdb>|null */
	private static ?WeakMap $instances = null;

	/** @var array<int, Translation_Map> */
	private array $maps = array();

	private int $cache_version = -1;

	private bool $barrier_active = false;

	private Language_Mutation_Barrier $barrier;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	private Post_Link_Confirmation $confirmation;

	private ?Closure $type_validation_checkpoint;

	public function __construct(
		private Post_Translation_Repository $repository,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Cache_Versions $cache_versions,
		private wpdb $wpdb,
		?Language_Mutation_Barrier $barrier = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null,
		?Post_Link_Confirmation $confirmation = null,
		?callable $type_validation_checkpoint = null
	) {
		$tables                           = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->prefix . 'pwmlang_post_translations',
		);
		$base_transaction                 = $transaction ?? new Transaction( $wpdb );
		$this->publications               = $publications ?? new After_Commit_Publications( $wpdb, $base_transaction );
		$this->transaction                = $base_transaction->with_tables( $tables, null, $this->publications );
		$this->barrier                    = $barrier ?? new Language_Mutation_Barrier( $wpdb );
		$this->confirmation               = $confirmation ?? new Post_Link_Confirmation();
		$this->type_validation_checkpoint = null === $type_validation_checkpoint
		? null
		: Closure::fromCallable( $type_validation_checkpoint );
		self::$instances                ??= new WeakMap();
		self::$instances[ $this ]         = $wpdb;
	}

	/**
	 * Register permanent-deletion cleanup.
	 */
	public function register_hooks(): void {
		add_action( 'deleted_post', array( $this, 'delete_post' ), 10, 2 );
	}

	/**
	 * Return a complete map from any member without N+1 queries.
	 */
	public function get_map( int $object_id ): Translation_Map {
		$this->refresh_epoch();
		if ( isset( $this->maps[ $object_id ] ) ) {
			return $this->maps[ $object_id ];
		}

		$membership = $this->repository->find_by_object( $object_id );
		if ( null === $membership ) {
			$this->maps[ $object_id ] = Translation_Map::empty( 'post' );

			return $this->maps[ $object_id ];
		}

		$rows         = $this->repository->find_group( (string) $membership['group_id'] );
		$translations = array();
		foreach ( $rows as $row ) {
			$translations[ (string) $row['language'] ] = (int) $row['post_id'];
		}
		$translations = $this->availability->canonicalize_map( $translations );
		$map          = new Translation_Map(
			'post',
			(string) $membership['group_id'],
			$translations
		);
		foreach ( $translations as $member_id ) {
			$this->maps[ $member_id ] = $map;
		}

		return $map;
	}

	/**
	 * Resolve one language from a prefetched map.
	 */
	public function get_translation( int $object_id, string $language ): ?int {
		$this->assert_readable( $language );

		return $this->get_map( $object_id )->get( $this->availability->canonical_code( $language ) );
	}

	public function accepts_language( string $language ): bool {
		try {
			$record = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		} catch ( DomainException ) {
			return false;
		}

		return null !== $record && $record->active && $this->availability->accepts_content_writes( $language );
	}

	/**
	 * Create a group or attach a post to any existing member's group.
	 */
	public function attach(
		int $post_id,
		string $language,
		?int $source_post_id = null
	): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier( fn(): Translation_Map => $this->attach( $post_id, $language, $source_post_id ) );
		}
		$this->assert_writable( $language );
		$existing = $this->repository->find_by_object( $post_id );

		if ( null !== $existing ) {
			if (
				$this->availability->codes_match( (string) $existing['language'], $language )
				&& (
					null === $source_post_id
					|| $this->get_map( $source_post_id )->group_id() === $existing['group_id']
				)
			) {
				return $this->get_map( $post_id );
			}

			throw new Translation_Conflict( 'The post already belongs to a translation group.' );
		}

		if ( null !== $source_post_id ) {
			$source_map = $this->get_map( $source_post_id );
			if ( null === $source_map->group_id() ) {
				throw new Translation_Conflict( 'The source post does not belong to a translation group.' );
			}
			if ( null !== $source_map->get( $language ) ) {
				throw new Translation_Conflict( 'The translation group already contains that language.', true );
			}
		}

		try {
			if ( null === $source_post_id ) {
				$outcome = $this->repository->insert_member_with_outcome( $post_id, $language, null );
			} else {
				$outcome = $this->repository->insert_member_from_source_with_outcome(
					$post_id,
					$language,
					$source_post_id
				);
			}
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The post could not be attached because its translation membership conflicts.' );
		} finally {
			$this->reset_map_cache();
		}

		$this->publish_membership( $outcome );

		return $this->get_map( $post_id );
	}

	/**
	 * Move a post into a group, optionally replacing its occupied language.
	 */
	public function replace(
		int $source_post_id,
		int $post_id,
		string $language,
		bool $confirmed = false,
		?callable $authorize = null
	): Translation_Map {
		try {
			return $this->replace_atomic( $source_post_id, $post_id, $language, $confirmed, $authorize, null );
		} catch ( Post_Link_Confirmation_Required ) {
			throw new Translation_Conflict( 'The translation change requires confirmation.', true );
		}
	}

	/**
	 * Preflight, prepare, and replace a member as one serialized operation.
	 *
	 * @param callable(): mixed $prepare Runs the safe direct-language mutation.
	 */
	public function coordinated_replace(
		int $source_post_id,
		int $post_id,
		string $language,
		bool|string $confirmed,
		?callable $authorize,
		callable $prepare
	): Translation_Map {
		return $this->replace_atomic(
			$source_post_id,
			$post_id,
			$language,
			$confirmed,
			$authorize,
			$prepare
		);
	}

	/**
	 * Remove one membership without deleting content.
	 */
	public function unlink( int $post_id, ?callable $authorize = null ): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier( fn(): Translation_Map => $this->unlink( $post_id, $authorize ) );
		}
		$this->authorize_members( array( $post_id ), $authorize );
		$old_map = $this->get_map( $post_id );
		try {
			$outcome = $this->repository->remove_member_with_outcome( $post_id );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The post translation membership could not be removed.' );
		} finally {
			$this->reset_map_cache();
		}

		$this->publish_membership( $outcome );

		foreach ( $old_map->translations() as $member_id ) {
			if ( $post_id !== $member_id ) {
				return $this->get_map( $member_id );
			}
		}

		return Translation_Map::empty( 'post' );
	}

	/**
	 * Change one grouped or ungrouped post's direct language.
	 */
	public function change_language( int $post_id, string $language ): Translation_Map {
		return $this->change_language_with_outcome( $post_id, $language )->map;
	}

	/**
	 * Change language and return the values captured while the object was locked.
	 */
	public function change_language_with_outcome(
		int $post_id,
		string $language,
		?callable $before_commit = null,
		?callable $authorize = null
	): Translation_Language_Change {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier(
				fn(): Translation_Language_Change => $this->change_language_with_outcome( $post_id, $language, $before_commit, $authorize )
			);
		}
		$this->authorize_members( array( $post_id ), $authorize );
		$this->assert_writable( $language );
		$map      = $this->get_map( $post_id );
		$occupied = $map->get( $language );
		if ( null !== $occupied && $post_id !== $occupied ) {
			throw new Translation_Conflict( 'The translation group already contains that language.' );
		}

		try {
			$callback = null;
			if ( null !== $before_commit ) {
				$callback = static function ( array $change ) use ( $before_commit ): void {
					$before_commit(
						$change['old_language'] ?? '',
						$change['new_language']
					);
				};
			}
			$outcome = $this->repository->change_language( $post_id, $language, $callback );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The post language conflicts with its translation group.' );
		} finally {
			$this->reset_map_cache();
		}

		$old_language = $language;
		$changed      = null !== $outcome->language_change;
		if ( $changed ) {
			$old_language = $outcome->language_change['old_language'] ?? '';
			$this->publish_language_changed( $outcome->language_change );
		}

		return new Translation_Language_Change(
			$this->get_map( $post_id ),
			$old_language,
			$language,
			$changed
		);
	}

	/**
	 * Clean normalized state before permanent deletion.
	 */
	public function delete_post( mixed $post_id, mixed $post = null ): void {
		unset( $post );
		if ( ! is_numeric( $post_id ) || 1 > (int) $post_id ) {
			return;
		}
		$post_id = (int) $post_id;

		if (
			! $this->membership_exists(
				fn(): mixed => $this->repository->find_by_object( $post_id ),
				'The post deletion membership check could not restore transaction state.'
			)
		) {
			$this->clear_map_cache();
			$this->invalidate_peer_map_caches();
			return;
		}

		$this->unlink( $post_id );
	}

	private function replace_atomic(
		int $source_post_id,
		int $post_id,
		string $language,
		bool|string $confirmed,
		?callable $authorize,
		?callable $prepare
	): Translation_Map {
		return $this->with_barrier(
			function () use ( $source_post_id, $post_id, $language, $confirmed, $authorize, $prepare ): Translation_Map {
				$this->authorize_members( array( $source_post_id, $post_id ), $authorize );
				$this->assert_writable( $language );
				$this->begin_disabled_autocommit_transaction( 'The post translation transaction could not be started.' );

				return $this->run_atomic(
					function () use ( $source_post_id, $post_id, $language, $confirmed, $authorize, $prepare ): Translation_Map {
						$this->ensure_source_membership( $source_post_id );
						if ( null !== $prepare ) {
							$prepared = $prepare();
							if ( $prepared instanceof WP_Error ) {
								// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal error for the REST boundary.
								throw new Translation_Operation_Failed( $prepared );
							}
						}
						$state = $this->authoritative_compatible_state( $source_post_id, $post_id );
						$this->authorize_members( $this->affected_members( $state, $source_post_id, $post_id ), $authorize );

						return $this->replace_validated( $source_post_id, $post_id, $language, $confirmed, $state );
					}
				);
			}
		);
	}

	private function run_atomic( callable $operation ): Translation_Map {
		if ( ! $this->transaction->supports_transactions() || ! $this->transaction->is_active() ) {
			return $this->transaction->run( $operation );
		}

		$savepoint  = $this->next_savepoint();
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

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original domain failure after confirmed rollback.
			throw $error;
		}
	}

	private function next_savepoint(): string {
		++self::$savepoint_sequence;

		return 'pwmlang_post_replace_' . self::$savepoint_sequence;
	}

	/**
	 * @return array{group:array<string,int>,source_group_id:string,target_grouped:bool,target_group_id:?string,target_rows:array<int,array<string,mixed>>}
	 */
	private function authoritative_compatible_state( int $source_post_id, int $post_id ): array {
		try {
			$source_membership = $this->repository->find_by_object_for_update( $source_post_id );
			if ( null === $source_membership ) {
				throw new Translation_Conflict( 'The source post does not belong to a translation group.' );
			}
			$rows = $this->repository->find_group_for_update( (string) $source_membership['group_id'] );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The post translation group changed concurrently; retry.' );
		}

		if ( null !== $this->type_validation_checkpoint ) {
			( $this->type_validation_checkpoint )();
		}

		$post_ids        = array( $source_post_id, $post_id );
		$group           = array();
		$source_group_id = (string) $source_membership['group_id'];
		foreach ( $rows as $row ) {
			$member_id                          = (int) $row['post_id'];
			$post_ids[]                         = $member_id;
			$group[ (string) $row['language'] ] = $member_id;
		}
		try {
			$target_membership = $this->repository->find_by_object_for_update( $post_id );
			$target_group_id   = null === $target_membership ? null : (string) $target_membership['group_id'];
			$target_rows       = null !== $target_group_id && $target_group_id !== $source_group_id
			? $this->repository->find_group_for_update( $target_group_id )
			: array();
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The target post translation membership changed concurrently; retry.' );
		}

		$post_ids     = array_values( array_unique( $post_ids ) );
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$sql          = "SELECT ID, post_type FROM %i WHERE ID IN ({$placeholders}) ORDER BY ID FOR UPDATE";
		$query        = $this->wpdb->prepare(
			$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Integer placeholder count is constructed immediately above.
			array_merge( array( $this->wpdb->posts ), $post_ids )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$posts = $this->wpdb->get_results( $query, ARRAY_A );
		$types = is_array( $posts ) ? array_column( $posts, 'post_type', 'ID' ) : array();
		$type  = $types[ $source_post_id ] ?? null;
		if (
			count( $types ) !== count( $post_ids )
			|| null === $type
			|| 'revision' === $type
			|| array_filter(
				$post_ids,
				static fn( int $member_id ): bool => ! isset( $types[ $member_id ] ) || $type !== $types[ $member_id ]
			)
		) {
			$error = new WP_Error(
				'pwmlang_invalid_assignment',
				__( 'Translations must use the same content type.', 'presswow-multilanguage' ),
				array( 'status' => 400 )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal error for the REST boundary.
			throw new Translation_Operation_Failed( $error );
		}

		return array(
			'group'           => $group,
			'source_group_id' => $source_group_id,
			'target_grouped'  => null !== $target_membership,
			'target_group_id' => $target_group_id,
			'target_rows'     => $target_rows,
		);
	}

	/**
	 * @param array{group:array<string,int>,source_group_id:string,target_grouped:bool,target_group_id:?string,target_rows:array<int,array<string,mixed>>} $state
	 */
	private function replace_validated(
		int $source_post_id,
		int $post_id,
		string $language,
		bool|string $confirmed,
		array $state
	): Translation_Map {
		$group    = $state['group'];
		$occupied = $group[ $language ] ?? null;
		$effects  = array();
		if ( $state['target_grouped'] && $state['target_group_id'] !== $state['source_group_id'] ) {
			$effects[] = 'leave_other_group';
		}
		if ( null !== $occupied && $post_id !== $occupied ) {
			$effects[] = 'replace_occupied_language';
		}
		$fingerprint = $this->confirmation_fingerprint( $state, $occupied );
		if (
			array() !== $effects
			&& true !== $confirmed
			&& (
				! is_string( $confirmed )
				|| ! $this->confirmation->verifies( $confirmed, $source_post_id, $post_id, $language, $effects, $fingerprint )
			)
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured internal state for the REST boundary.
			throw new Post_Link_Confirmation_Required( $effects, $fingerprint );
		}
		try {
			$outcome = ! $state['target_grouped'] && null === $occupied
			? $this->repository->insert_member_from_source_with_outcome( $post_id, $language, $source_post_id )
			: $this->repository->replace_member_from_source( $source_post_id, $post_id, $language, array() !== $effects );
		} catch ( Repository_Conflict $error ) {
			if ( $error->is_occupied_language() ) {
				throw new Translation_Conflict( 'The translation group already contains that language.', true );
			}
			throw new Translation_Conflict( 'The post could not replace the requested translation membership.' );
		} finally {
			$this->reset_map_cache();
		}
		$this->publish_membership( $outcome );

		return $this->get_map( $post_id );
	}

	/**
	 * @param array{group:array<string,int>,source_group_id:string,target_grouped:bool,target_group_id:?string,target_rows:array<int,array<string,mixed>>} $state
	 */
	private function confirmation_fingerprint( array $state, ?int $occupied ): string {
		$target_rows = array_map(
			static fn( array $row ): array => array(
				'group_id' => (string) $row['group_id'],
				'post_id'  => (int) $row['post_id'],
				'language' => (string) $row['language'],
			),
			$state['target_rows']
		);

		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'source_group_id' => $state['source_group_id'],
					'source_group'    => $state['group'],
					'target_group_id' => $state['target_group_id'],
					'target_group'    => $target_rows,
					'occupied'        => $occupied,
				)
			)
		);
	}

	/**
	 * @param array{group:array<string,int>,source_group_id:string,target_grouped:bool,target_group_id:?string,target_rows:array<int,array<string,mixed>>} $state
	 * @return array<int,int>
	 */
	private function affected_members( array $state, int $source_post_id, int $post_id ): array {
		$members = array_merge(
			array( $source_post_id, $post_id ),
			array_values( $state['group'] ),
			array_map( static fn( array $row ): int => (int) $row['post_id'], $state['target_rows'] )
		);

		return array_values( array_unique( $members ) );
	}

	private function ensure_source_membership( int $source_post_id ): void {
		if ( null !== $this->repository->find_by_object( $source_post_id ) ) {
			return;
		}
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $source_post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$language = (string) $this->wpdb->get_var( $query );
		$this->assert_writable( $language );
		try {
			$outcome = $this->repository->insert_member_with_outcome( $source_post_id, $language, null );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The source post translation group changed concurrently; retry.' );
		} finally {
			$this->reset_map_cache();
		}
		$this->publish_membership( $outcome );
	}

	private function assert_writable( string $language ): void {
		try {
			$registered = $this->languages->get( $language );
		} catch ( DomainException ) {
			throw new Translation_Conflict( 'The language code is not registered.' );
		}

		if (
			null === $registered
			|| ! $registered->active
			|| ! $this->availability->accepts_content_writes( $language )
		) {
			throw new Translation_Conflict( 'The language is unavailable for translation-group writes.' );
		}
	}

	private function assert_readable( string $language ): void {
		try {
			$registered = $this->languages->get_for_internal_read( $language );
		} catch ( DomainException ) {
			throw new Translation_Conflict( 'The language code is not registered.' );
		}
		if ( null === $registered ) {
			throw new Translation_Conflict( 'The language is unavailable for translation-group reads.' );
		}
	}

	private function with_barrier( callable $operation ): mixed {
		if ( $this->barrier_active ) {
			return $operation();
		}

		return $this->barrier->run(
			function () use ( $operation ): mixed {
				$this->barrier_active = true;
				try {
					return $operation();
				} finally {
					$this->barrier_active = false;
				}
			}
		);
	}

	private function membership_exists( callable $read, string $failure_message ): bool {
		$autocommit    = 1 === (int) $this->wpdb->get_var( 'SELECT @@session.autocommit' );
		$active_before = $this->transaction->is_active();
		$exists        = null !== $read();
		$active_after  = $this->transaction->is_active();

		if ( $autocommit && ! $active_before && $active_after && ! $this->transaction->rollback() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain failure supplied by the caller.
			throw new Translation_Conflict( $failure_message );
		}

		return $exists;
	}

	private function begin_disabled_autocommit_transaction( string $failure_message ): void {
		$autocommit = 1 === (int) $this->wpdb->get_var( 'SELECT @@session.autocommit' );
		if ( $autocommit || $this->transaction->is_active() ) {
			return;
		}
		if ( ! $this->transaction->start() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain failure supplied by the caller.
			throw new Translation_Conflict( $failure_message );
		}
	}

	private function reset_map_cache(): void {
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_cache(
				'post-service-cache:' . spl_object_id( $this ),
				null,
				function (): void {
					$this->clear_map_cache();
					$this->invalidate_peer_map_caches();
				}
			);
		}
		$this->clear_map_cache();
		$this->invalidate_peer_map_caches();
	}

	private function clear_map_cache(): null {
		$this->maps          = array();
		$this->cache_version = $this->cache_versions->get( 'posts' );
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( self::SENTINEL_KEY, 1, self::CACHE_GROUP );
		}

		return null;
	}

	private function invalidate_peer_map_caches(): void {
		if ( null === self::$instances ) {
			return;
		}

		foreach ( self::$instances as $peer => $database ) {
			if ( $peer !== $this && $database === $this->wpdb ) {
				$peer->clear_map_cache();
			}
		}
	}

	private function refresh_epoch(): void {
		$version = $this->cache_versions->get( 'posts' );
		$flushed = false;
		if ( function_exists( 'wp_cache_get' ) ) {
			$found = null;
			wp_cache_get( self::SENTINEL_KEY, self::CACHE_GROUP, false, $found );
			$flushed = true !== $found;
		}
		if ( $version !== $this->cache_version || $flushed ) {
			$this->maps          = array();
			$this->cache_version = $version;
			if ( function_exists( 'wp_cache_set' ) ) {
				wp_cache_set( self::SENTINEL_KEY, 1, self::CACHE_GROUP );
			}
		}
	}

	private function publish_membership( Repository_Mutation $outcome ): void {
		foreach ( $outcome->unlinked as $membership ) {
			$this->publish_lifecycle_event(
				'pwmlang_translation_unlinked',
				'post',
				$membership['group_id'],
				$membership['object_id'],
				$membership['language'],
				$membership['taxonomy']
			);
		}

		if ( null !== $outcome->linked ) {
			$this->publish_lifecycle_event(
				'pwmlang_translation_linked',
				'post',
				$outcome->linked['group_id'],
				$outcome->linked['object_id'],
				$outcome->linked['language'],
				$outcome->linked['taxonomy']
			);
		}
	}

	/**
	 * @param array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string} $change
	 */
	private function publish_language_changed( array $change ): void {
		$old_language = $change['old_language'] ?? '';
		$this->publish_after_commit(
			function () use ( $change, $old_language ): void {
				$this->dispatch_lifecycle(
					'pwmlang_language_changed',
					'post',
					$change['object_id'],
					$old_language,
					$change['new_language'],
					$change['taxonomy']
				);
			}
		);
	}

	private function publish_lifecycle_event(
		string $hook,
		string $object_kind,
		string $group_id,
		int $object_id,
		string $language,
		string $taxonomy = ''
	): void {
		$this->publish_after_commit(
			function () use ( $hook, $object_kind, $group_id, $object_id, $language, $taxonomy ): void {
				$this->dispatch_lifecycle( $hook, $object_kind, $group_id, $object_id, $language, $taxonomy );
			}
		);
	}

	private function publish_after_commit( callable $callback ): void {
		if ( $this->transaction->is_active() ) {
			++self::$lifecycle_sequence;
			$this->publications->defer_semantic(
				'lifecycle:' . self::$lifecycle_sequence,
				$callback
			);
			return;
		}

		$callback();
	}

	private function dispatch_lifecycle( string $hook, mixed ...$arguments ): void {
		try {
			/**
			 * Fires a documented translation lifecycle action.
			 *
			 * Allowed hook names are `pwmlang_translation_linked`,
			 * `pwmlang_translation_unlinked`, and `pwmlang_language_changed`.
			 *
			 * @param mixed ...$arguments Frozen action arguments documented in integration.md.
			 */
			do_action( $hook, ...array_values( $arguments ) );
		} catch ( Throwable $error ) {
			try {
				/**
				 * Fires when a lifecycle observer throws after a durable mutation.
				 *
				 * @param string    $hook  Failed lifecycle hook.
				 * @param Throwable $error Observer failure.
				 */
				do_action( 'pwmlang_lifecycle_observer_failed', $hook, $error );
			} catch ( Throwable ) {
				return;
			}
		}
	}

	/**
	 * Authorize the complete member set while the global mutation barrier is held.
	 *
	 * @param array<int, int>                     $seed      Post IDs whose groups are affected.
	 * @param callable(array<int, int>):bool|null $authorize Authorization callback.
	 */
	private function authorize_members( array $seed, ?callable $authorize ): void {
		if ( null === $authorize ) {
			return;
		}
		$members = array_values( array_unique( array_filter( array_map( 'intval', $seed ) ) ) );
		foreach ( $members as $post_id ) {
			$membership = $this->repository->find_by_object( $post_id );
			if ( null === $membership ) {
				continue;
			}
			foreach ( $this->repository->find_group( (string) $membership['group_id'] ) as $row ) {
				$members[] = (int) $row['post_id'];
			}
		}
		$members = array_values( array_unique( array_filter( array_map( 'intval', $members ) ) ) );
		sort( $members, SORT_NUMERIC );
		if ( ! $authorize( $members ) ) {
			throw new Translation_Authorization( 'The current user cannot edit every affected post.' );
		}
	}
}
