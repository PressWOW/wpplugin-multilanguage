<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Abstract_Translation_Repository;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use WeakMap;
use wpdb;

/** Owns shared map caching, mutation barriers, deletion cleanup, and lifecycle publication. */
abstract class Abstract_Translation_Service implements Hookable {

	private const CACHE_GROUP              = 'pwmlang_database';
	private static int $lifecycle_sequence = 0;

	/** @var WeakMap<self, true>|null */
	private static ?WeakMap $instances = null;

	/** @var array<int, Translation_Map> */
	protected array $maps          = array();
	private int $cache_version     = -1;
	protected bool $barrier_active = false;
	protected Language_Mutation_Barrier $barrier;
	protected Transaction $transaction;
	protected After_Commit_Publications $publications;

	/** @param array<int, string> $tables Optional fixed transactional tables. */
	public function __construct(
		private Abstract_Translation_Repository $base_repository,
		protected Language_Catalog $languages,
		protected Language_Availability $availability,
		protected Cache_Versions $cache_versions,
		protected wpdb $wpdb,
		private string $object_kind,
		array $tables = array(),
		?Language_Mutation_Barrier $barrier = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$base_transaction         = $transaction ?? new Transaction( $wpdb );
		$this->publications       = $publications ?? new After_Commit_Publications( $wpdb, $base_transaction );
		$this->transaction        = array() !== $tables ? $base_transaction->with_tables( $tables, null, $this->publications ) : $base_transaction;
		$this->barrier            = $barrier ?? new Language_Mutation_Barrier( $wpdb );
		self::$instances        ??= new WeakMap();
		self::$instances[ $this ] = true;
	}

	public function availability(): Language_Availability {
		return $this->availability;
	}

	public function get_translation( int $object_id, string $language ): ?int {
		$this->assert_language( $language, false );
		return $this->get_map( $object_id )->get( $this->availability->canonical_code( $language ) );
	}

	public function get_map( int $object_id ): Translation_Map {
		$key     = "version_{$this->object_kind}s";
		$found   = null;
		$has_get = function_exists( 'wp_cache_get' );
		$raw     = $has_get ? wp_cache_get( $key, self::CACHE_GROUP, false, $found ) : false;
		$version = false === $raw ? 0 : (int) $raw;
		if ( $version !== $this->cache_version || ( $has_get && true !== $found ) ) {
			$this->maps          = array();
			$this->cache_version = $version;
			if ( $has_get && true !== $found && function_exists( 'wp_cache_add' ) ) {
				wp_cache_add( $key, $version, self::CACHE_GROUP );
			}
		}
		if ( isset( $this->maps[ $object_id ] ) ) {
			return $this->maps[ $object_id ];
		}
		$is_term    = 'term' === $this->object_kind;
		$membership = $this->base_repository->find_by_object( $object_id );
		if ( null === $membership ) {
			$raw_tax                  = $is_term ? $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT taxonomy FROM %i WHERE term_taxonomy_id = %d', $this->wpdb->term_taxonomy, $object_id ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with a core table identifier.
			$this->maps[ $object_id ] = Translation_Map::empty( $this->object_kind, is_string( $raw_tax ) && '' !== trim( $raw_tax ) ? $raw_tax : null );
			return $this->maps[ $object_id ];
		}
		$taxonomy     = $is_term ? (string) $membership['taxonomy'] : null;
		$translations = array();
		foreach ( $this->base_repository->find_group( (string) $membership['group_id'] ) as $row ) {
			if ( $is_term && $taxonomy !== $row['taxonomy'] ) {
				throw new Translation_Conflict( 'A term translation group crossed its taxonomy boundary.' );
			}
			$translations[ (string) $row['language'] ] = (int) $row[ $is_term ? 'term_taxonomy_id' : 'post_id' ];
		}
		$map = new Translation_Map( $this->object_kind, (string) $membership['group_id'], $this->availability->canonicalize_map( $translations ), $taxonomy );
		foreach ( $map->translations() as $member_id ) {
			$this->maps[ $member_id ] = $map;
		}
		return $map;
	}

	protected function assert_language( string $language, bool $for_write = true ): void {
		try {
			$registered = $for_write ? $this->languages->get( $language ) : $this->languages->get_for_internal_read( $language );
		} catch ( DomainException ) {
			throw new Translation_Conflict( 'The language code is not registered.' );
		}
		if ( null === $registered || ( $for_write && ( ! $registered->active || ! $this->availability->accepts_content_writes( $language ) ) ) ) {
			$mode = $for_write ? 'writes' : 'reads';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal mode string.
			throw new Translation_Conflict( "The language is unavailable for translation-group {$mode}." );
		}
	}

	protected function assert_source_group( int $source_id, string $language, ?string $taxonomy = null, bool $reject_occupied = true ): Translation_Map {
		$source_map = $this->get_map( $source_id );
		if ( null === $source_map->group_id() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal object kind.
			throw new Translation_Conflict( "The source {$this->object_kind} does not belong to a translation group." );
		}
		if ( null !== $taxonomy && $taxonomy !== $source_map->taxonomy() ) {
			throw new Translation_Conflict( 'Term translation groups cannot cross taxonomies.' );
		}
		if ( $reject_occupied && null !== $source_map->get( $language ) ) {
			throw new Translation_Conflict( 'The translation group already contains that language.', true );
		}
		return $source_map;
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	protected function with_barrier( callable $operation ): mixed {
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

	/**
	 * @param callable(): Repository_Mutation    $insert
	 * @param (callable(): Translation_Map)|null $on_singleton_existing
	 */
	protected function attach_object( int $object_id, string $language, ?int $source_id, callable $insert, ?string $taxonomy = null, ?callable $on_singleton_existing = null ): Translation_Map {
		$this->assert_language( $language );
		$existing = $this->base_repository->find_by_object( $object_id );
		if ( null !== $existing ) {
			if ( $this->availability->codes_match( (string) $existing['language'], $language ) && ( null === $taxonomy || $taxonomy === $existing['taxonomy'] ) && ( null === $source_id || $this->get_map( $source_id )->group_id() === $existing['group_id'] ) ) {
				return $this->get_map( $object_id );
			}
			if ( null !== $source_id && null !== $on_singleton_existing ) {
				$current = $this->get_map( $object_id );
				if ( 1 === count( $current->translations() ) && $object_id === $current->get( (string) $existing['language'] ) ) {
					return $on_singleton_existing();
				}
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal object kind.
			throw new Translation_Conflict( "The {$this->object_kind} already belongs to a translation group." );
		}
		if ( null !== $source_id ) {
			$this->assert_source_group( $source_id, $language, $taxonomy );
		}
		$this->run_mutation( $insert, "The {$this->object_kind} could not be attached because its translation membership conflicts." );
		return $this->get_map( $object_id );
	}

	/** @param callable(): Repository_Mutation $mutation */
	protected function run_mutation( callable $mutation, string $conflict_message, bool $check_occupied = false ): Repository_Mutation {
		try {
			$outcome = $mutation();
		} catch ( Repository_Conflict $error ) {
			if ( $check_occupied && $error->is_occupied_language() ) {
				throw new Translation_Conflict( 'The translation group already contains that language.', true );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal conflict message.
			throw new Translation_Conflict( $conflict_message );
		} finally {
			if ( $this->transaction->is_active() ) {
				$this->publications->defer_cache( $this->object_kind . '-service-cache:' . spl_object_id( $this ), null, fn(): null => $this->clear_map_cache() );
			}
			$this->clear_map_cache();
		}
		$id_key = 'post' === $this->object_kind ? 'object_id' : 'public_id';
		foreach ( $outcome->unlinked as $row ) {
			$this->publications->publish_action( 'pwmlang_translation_unlinked', array( $this->object_kind, $row['group_id'], $row[ $id_key ], $row['language'], $row['taxonomy'] ), 'lifecycle:' . ( ++self::$lifecycle_sequence ) );
		}
		if ( null !== $outcome->linked ) {
			$this->publications->publish_action( 'pwmlang_translation_linked', array( $this->object_kind, $outcome->linked['group_id'], $outcome->linked[ $id_key ], $outcome->linked['language'], $outcome->linked['taxonomy'] ), 'lifecycle:' . ( ++self::$lifecycle_sequence ) );
		}
		if ( null !== $outcome->language_change ) {
			$this->publications->publish_action( 'pwmlang_language_changed', array( $this->object_kind, $outcome->language_change[ $id_key ], $outcome->language_change['old_language'] ?? '', $outcome->language_change['new_language'], $outcome->language_change['taxonomy'] ), 'lifecycle:' . ( ++self::$lifecycle_sequence ) );
		}
		return $outcome;
	}

	/** @param callable(): Repository_Mutation $mutation */
	protected function execute_language_change( int $object_id, string $language, callable $mutation ): Translation_Language_Change {
		$this->assert_language( $language );
		$occupied = $this->get_map( $object_id )->get( $language );
		if ( null !== $occupied && $object_id !== $occupied ) {
			throw new Translation_Conflict( 'The translation group already contains that language.' );
		}
		$change = $this->run_mutation( $mutation, "The {$this->object_kind} language conflicts with its translation group." )->language_change;
		return new Translation_Language_Change( $this->get_map( $object_id ), null !== $change ? ( $change['old_language'] ?? '' ) : $language, $language, null !== $change );
	}

	protected function unlink_object( int $object_id ): Translation_Map {
		$old_map = $this->get_map( $object_id );
		$this->run_mutation( fn(): Repository_Mutation => $this->base_repository->remove_member_with_outcome( $object_id ), "The {$this->object_kind} translation membership could not be removed." );
		$remaining = array_diff( $old_map->translations(), array( $object_id ) );
		return array() !== $remaining ? $this->get_map( (int) reset( $remaining ) ) : Translation_Map::empty( $this->object_kind, $old_map->taxonomy() );
	}

	protected function handle_object_deleted( mixed $object_id ): void {
		if ( is_numeric( $object_id ) && 0 < (int) $object_id ) {
			$id = (int) $object_id;
			if ( null === $this->base_repository->find_by_object( $id ) ) {
				$this->clear_map_cache();
			} else {
				$this->with_barrier( fn(): Translation_Map => $this->unlink_object( $id ) );
			}
		}
	}

	protected function clear_map_cache( bool $include_peers = true ): null {
		$domain              = "{$this->object_kind}s";
		$this->maps          = array();
		$this->cache_version = $this->cache_versions->get( $domain );
		if ( function_exists( 'wp_cache_add' ) ) {
			wp_cache_add( "version_{$domain}", $this->cache_version, self::CACHE_GROUP );
		}
		if ( $include_peers && null !== self::$instances ) {
			foreach ( self::$instances as $peer => $tracked ) {
				if ( $peer !== $this && $peer->wpdb === $this->wpdb && $peer->object_kind === $this->object_kind ) {
					$peer->clear_map_cache( false );
				}
			}
		}
		return null;
	}
}
