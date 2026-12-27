<?php
/**
 * Term translation groups.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use Throwable;
use WeakMap;
use WP_Term;
use wpdb;

/**
 * Provides capability-neutral, taxonomy-bound term translation-group operations and lifecycle publication.
 */
final class Term_Translations implements Hookable {

	private const SENTINEL_KEY = 'map_sentinel_terms';

	private const CACHE_GROUP = 'pwmlang_database';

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

	public function __construct(
		private Term_Translation_Repository $repository,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Cache_Versions $cache_versions,
		private wpdb $wpdb,
		?Language_Mutation_Barrier $barrier = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->transaction        = $transaction ?? new Transaction( $wpdb );
		$this->publications       = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
		$this->barrier            = $barrier ?? new Language_Mutation_Barrier( $wpdb );
		self::$instances        ??= new WeakMap();
		self::$instances[ $this ] = $wpdb;
	}

	/**
	 * Register permanent-deletion cleanup with the deleted term snapshot.
	 */
	public function register_hooks(): void {
		add_action( 'delete_term', array( $this, 'delete_term' ), 10, 4 );
	}

	/**
	 * Return a complete taxonomy-bound map from any member.
	 */
	public function get_map( int $term_taxonomy_id ): Translation_Map {
		$this->refresh_epoch();
		if ( isset( $this->maps[ $term_taxonomy_id ] ) ) {
			return $this->maps[ $term_taxonomy_id ];
		}

		$membership = $this->repository->find_by_object( $term_taxonomy_id );
		if ( null === $membership ) {
			$this->maps[ $term_taxonomy_id ] = Translation_Map::empty( 'term', $this->resolve_term_taxonomy( $term_taxonomy_id ) );

			return $this->maps[ $term_taxonomy_id ];
		}

		$rows         = $this->repository->find_group( (string) $membership['group_id'] );
		$translations = array();
		$taxonomy     = (string) $membership['taxonomy'];
		foreach ( $rows as $row ) {
			if ( $taxonomy !== $row['taxonomy'] ) {
				throw new Translation_Conflict( 'A term translation group crossed its taxonomy boundary.' );
			}
			$translations[ (string) $row['language'] ] = (int) $row['term_taxonomy_id'];
		}
		$translations = $this->availability->canonicalize_map( $translations );
		$map          = new Translation_Map(
			'term',
			(string) $membership['group_id'],
			$translations,
			$taxonomy
		);
		foreach ( $translations as $member_id ) {
			$this->maps[ $member_id ] = $map;
		}

		return $map;
	}

	/**
	 * Resolve one language from a prefetched group.
	 */
	public function get_translation( int $term_taxonomy_id, string $language ): ?int {
		$this->assert_readable( $language );

		return $this->get_map( $term_taxonomy_id )->get( $this->availability->canonical_code( $language ) );
	}

	/**
	 * Create a group or attach a taxonomy row to any existing member's group.
	 */
	public function attach(
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		?int $source_term_taxonomy_id = null
	): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier(
				fn(): Translation_Map => $this->attach( $term_taxonomy_id, $term_id, $taxonomy, $language, $source_term_taxonomy_id )
			);
		}
		$this->assert_writable( $language );
		$existing = $this->repository->find_by_object( $term_taxonomy_id );
		if ( null !== $existing ) {
			if (
				$this->availability->codes_match( (string) $existing['language'], $language )
				&& $taxonomy === $existing['taxonomy']
				&& (
					null === $source_term_taxonomy_id
					|| $this->get_map( $source_term_taxonomy_id )->group_id() === $existing['group_id']
				)
			) {
				return $this->get_map( $term_taxonomy_id );
			}
			if ( null !== $source_term_taxonomy_id ) {
				$current_map = $this->get_map( $term_taxonomy_id );
				if (
					1 === count( $current_map->translations() )
					&& $term_taxonomy_id === $current_map->get( (string) $existing['language'] )
				) {
					return $this->replace(
						$source_term_taxonomy_id,
						$term_taxonomy_id,
						$term_id,
						$taxonomy,
						$language
					);
				}
			}

			throw new Translation_Conflict( 'The term already belongs to a translation group.' );
		}

		if ( null !== $source_term_taxonomy_id ) {
			$source_map = $this->get_map( $source_term_taxonomy_id );
			if ( null === $source_map->group_id() ) {
				throw new Translation_Conflict( 'The source term does not belong to a translation group.' );
			}
			if ( $taxonomy !== $source_map->taxonomy() ) {
				throw new Translation_Conflict( 'Term translation groups cannot cross taxonomies.' );
			}
			if ( null !== $source_map->get( $language ) ) {
				throw new Translation_Conflict( 'The translation group already contains that language.', true );
			}
		}

		try {
			if ( null === $source_term_taxonomy_id ) {
				$outcome = $this->repository->insert_member_with_outcome(
					$term_taxonomy_id,
					$term_id,
					$taxonomy,
					$language,
					null
				);
			} else {
				$outcome = $this->repository->insert_member_from_source_with_outcome(
					$term_taxonomy_id,
					$term_id,
					$taxonomy,
					$language,
					$source_term_taxonomy_id
				);
			}
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The term could not be attached because its translation membership conflicts.' );
		} finally {
			$this->reset_map_cache();
		}

		$this->publish_membership( $outcome );

		return $this->get_map( $term_taxonomy_id );
	}

	/**
	 * Move a taxonomy row into a group, with explicit occupied-slot consent.
	 */
	public function replace(
		int $source_term_taxonomy_id,
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		bool $confirmed = false
	): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier(
				fn(): Translation_Map => $this->replace( $source_term_taxonomy_id, $term_taxonomy_id, $term_id, $taxonomy, $language, $confirmed )
			);
		}
		$this->assert_writable( $language );
		$source_map = $this->get_map( $source_term_taxonomy_id );
		if ( null === $source_map->group_id() ) {
			throw new Translation_Conflict( 'The source term does not belong to a translation group.' );
		}
		if ( $taxonomy !== $source_map->taxonomy() ) {
			throw new Translation_Conflict( 'Term translation groups cannot cross taxonomies.' );
		}

		$occupied = $source_map->get( $language );
		if ( null !== $occupied && $term_taxonomy_id !== $occupied && ! $confirmed ) {
			throw new Translation_Conflict( 'The translation group already contains that language.', true );
		}

		try {
			$outcome = $this->repository->replace_member_from_source(
				$source_term_taxonomy_id,
				$term_taxonomy_id,
				$term_id,
				$taxonomy,
				$language,
				$confirmed
			);
		} catch ( Repository_Conflict $error ) {
			if ( $error->is_occupied_language() ) {
				throw new Translation_Conflict(
					'The translation group already contains that language.',
					true
				);
			}

			throw new Translation_Conflict(
				'The term could not replace the requested translation membership.'
			);
		} finally {
			$this->reset_map_cache();
		}

		$this->publish_membership( $outcome );

		return $this->get_map( $term_taxonomy_id );
	}

	/**
	 * Remove one membership without deleting its term.
	 */
	public function unlink( int $term_taxonomy_id ): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier( fn(): Translation_Map => $this->unlink( $term_taxonomy_id ) );
		}
		$old_map = $this->get_map( $term_taxonomy_id );
		try {
			$outcome = $this->repository->remove_member_with_outcome( $term_taxonomy_id );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The term translation membership could not be removed.' );
		} finally {
			$this->reset_map_cache();
		}

		$this->publish_membership( $outcome );

		foreach ( $old_map->translations() as $member_id ) {
			if ( $term_taxonomy_id !== $member_id ) {
				return $this->get_map( $member_id );
			}
		}

		return Translation_Map::empty( 'term', $old_map->taxonomy() );
	}

	/**
	 * Change one grouped or ungrouped term's direct language.
	 */
	public function change_language( int $term_taxonomy_id, string $language ): Translation_Map {
		if ( ! $this->barrier_active ) {
			return $this->with_barrier(
				fn(): Translation_Map => $this->change_language( $term_taxonomy_id, $language )
			);
		}
		$this->assert_writable( $language );
		$map      = $this->get_map( $term_taxonomy_id );
		$occupied = $map->get( $language );
		if ( null !== $occupied && $term_taxonomy_id !== $occupied ) {
			throw new Translation_Conflict( 'The translation group already contains that language.' );
		}

		try {
			$outcome = $this->repository->change_language( $term_taxonomy_id, $language );
		} catch ( Repository_Conflict ) {
			throw new Translation_Conflict( 'The term language conflicts with its translation group.' );
		} finally {
			$this->reset_map_cache();
		}

		if ( null !== $outcome->language_change ) {
			$this->publish_language_changed( $outcome->language_change );
		}

		return $this->get_map( $term_taxonomy_id );
	}

	/**
	 * Clean normalized state after permanent core deletion.
	 */
	public function delete_term(
		mixed $term_id,
		mixed $term_taxonomy_id = 0,
		mixed $taxonomy = '',
		mixed $term = null
	): void {
		unset( $term_id, $taxonomy, $term );
		if ( ! is_numeric( $term_taxonomy_id ) || 1 > (int) $term_taxonomy_id ) {
			return;
		}
		$term_taxonomy_id = (int) $term_taxonomy_id;

		if (
			! $this->membership_exists(
				fn(): mixed => $this->repository->find_by_object( $term_taxonomy_id ),
				'The term deletion membership check could not restore transaction state.'
			)
		) {
			$this->clear_map_cache();
			$this->invalidate_peer_map_caches();
			return;
		}

		$this->unlink( $term_taxonomy_id );
	}

	private function resolve_term_taxonomy( int $term_taxonomy_id ): ?string {
		$query = $this->wpdb->prepare(
			'SELECT taxonomy FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$taxonomy = $this->wpdb->get_var( $query );

		return is_string( $taxonomy ) && '' !== trim( $taxonomy ) ? $taxonomy : null;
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

	private function reset_map_cache(): void {
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_cache(
				'term-service-cache:' . spl_object_id( $this ),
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
		$this->cache_version = $this->cache_versions->get( 'terms' );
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
		$version = $this->cache_versions->get( 'terms' );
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
				'term',
				$membership['group_id'],
				$membership['public_id'],
				$membership['language'],
				$membership['taxonomy']
			);
		}

		if ( null !== $outcome->linked ) {
			$this->publish_lifecycle_event(
				'pwmlang_translation_linked',
				'term',
				$outcome->linked['group_id'],
				$outcome->linked['public_id'],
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
					'term',
					$change['public_id'],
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
}
