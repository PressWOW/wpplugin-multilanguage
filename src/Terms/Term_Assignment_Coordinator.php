<?php
/**
 * Term assignment policy, core/REST lifecycle hooks, and language remapping coordinator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use Closure;
use PressWOW\MultiLanguage\Content\Reference\{Reference_Candidate, Reference_Failure_Mode, Reference_Kind, Reference_Outcome, Reference_Resolution_Policy};
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\{Hookable, Post_Language_Remapper};
use PressWOW\MultiLanguage\Database\{Post_Language_Reader, Term_Identity_Reader, Transaction};
use PressWOW\MultiLanguage\Languages\{Language_Availability, Language_Catalog};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_Term_Query;
use wpdb;

final class Term_Assignment_Coordinator implements Post_Language_Remapper, Hookable {

	private Post_Language_Reader $post_languages;
	private Term_Identity_Reader $term_identities;
	private Reference_Resolution_Policy $references;
	private ?Closure $after_assignment;
	private ?string $coordinator_assignment_language    = null;
	private ?string $rest_assignment_language           = null;
	private static ?string $request_assignment_language = null;
	private static int $internal_write_depth            = 0;
	/** @var array<int, string> */
	private array $rest_lock_keys = array();
	/** @var array<int, string> */
	private array $core_lock_keys = array();
	/** @var array<string, true> */
	private array $blocked_relationships = array();
	/** @var array<string, true> */
	private array $validated_relationships = array();
	/** @var array<string, true> */
	private array $dirty_assignments = array();

	public function __construct( private Content_Mode_Registry $types, private Taxonomy_Assignment_Mapper $mapper, private Language_Catalog $languages, private Language_Availability $availability, private Scoped_Context $context, private wpdb $database, private Transaction $transaction, private Term_Assignment_Lock $assignment_lock, private Authoritative_Relationship_Query_Authorization $relationship_query_authorization, ?callable $after_assignment = null, ?Reference_Resolution_Policy $references = null ) {
		$this->post_languages   = new Post_Language_Reader( $database );
		$this->term_identities  = new Term_Identity_Reader( $database );
		$this->after_assignment = null === $after_assignment ? null : Closure::fromCallable( $after_assignment );
		$this->references       = $references ?? new Reference_Resolution_Policy( array( $this->availability, 'canonical_code' ), array( $this->availability, 'is_registered_storage_readable' ) );
	}

	public function register_hooks(): void {
		add_filter( 'wp_get_object_terms_args', array( $this, 'expose_authoritative_relationships' ), PHP_INT_MIN, 3 );
		add_action( 'pre_get_terms', array( $this, 'scope_assignment_query' ), 0 );
		add_action( 'rest_api_init', array( $this, 'register_rest_validation' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'finish_rest_assignment' ), PHP_INT_MAX, 3 );
		add_filter( 'pwmlang_new_post_language', array( $this, 'filter_new_post_language' ), PHP_INT_MIN );
		add_action( 'add_term_relationship', array( $this, 'guard_core_relationship' ), PHP_INT_MIN, 3 );
		add_action( 'added_term_relationship', array( $this, 'remove_blocked_relationship' ), PHP_INT_MAX, 3 );
		add_action( 'delete_term_relationships', array( $this, 'guard_core_removal' ), PHP_INT_MIN, 3 );
		add_action( 'set_object_terms', array( $this, 'finish_core_assignment' ), PHP_INT_MAX, 6 );
		add_filter( 'term_exists_default_query_args', array( $this, 'expose_exact_term_identity' ), 0, 2 );
		add_action( 'shutdown', array( $this, 'release_all_locks' ), PHP_INT_MAX );
	}

	/**
	 * @param array<int, int> $term_ids
	 * @return true|WP_Error
	 */
	public function validate( int $post_id, array $term_ids, string $taxonomy ): true|WP_Error {
		if ( ! $this->applies_to( $post_id, $taxonomy ) ) {
			return true;
		}
		$post_language = $this->post_language( $post_id );
		return '' === $post_language ? $this->error( 'pwmlang_post_language_missing', __( 'The post has no language for term assignment.', 'presswow-multilanguage' ), 409 ) : $this->validate_language( $post_language, $term_ids, $taxonomy );
	}

	public function applies_to( int $post_id, string $taxonomy ): bool {
		$post_type = get_post_type( $post_id );
		return is_string( $post_type ) && $this->types->is_linked_post_type( $post_type ) && $this->types->is_linked_taxonomy( $taxonomy );
	}

	public function filters_relationship_queries( string $taxonomy ): bool {
		return $this->types->is_linked_taxonomy( $taxonomy );
	}

	/**
	 * @param array<int, int> $term_ids
	 * @return true|WP_Error
	 */
	public function validate_language( string $post_language, array $term_ids, string $taxonomy ): true|WP_Error {
		$term_ids = $this->types->is_linked_taxonomy( $taxonomy ) ? array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) ) : array();
		if ( array() === $term_ids ) {
			return true;
		}
		$ph = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded integer placeholder count.
		$rows = $this->database->get_results( $this->database->prepare( "SELECT t.term_id, t.language FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id IN ({$ph})", $this->database->terms, $this->database->term_taxonomy, $taxonomy, ...$term_ids ), ARRAY_A );
		if ( ! is_array( $rows ) || count( $rows ) !== count( $term_ids ) ) {
			return $this->error( 'pwmlang_invalid_term_assignment', __( 'One or more assigned terms are unavailable.', 'presswow-multilanguage' ), 400 );
		}
		foreach ( $rows as $row ) {
			if ( Reference_Outcome::ACCEPTED !== $this->references->resolve( Reference_Kind::TAXONOMY_RELATIONSHIP, $post_language, new Reference_Candidate( (int) $row['term_id'], (string) $row['language'], true ), null, Reference_Failure_Mode::REJECT )->outcome() ) {
				return $this->error( 'pwmlang_term_language_mismatch', __( 'Assigned terms must use the post language.', 'presswow-multilanguage' ), 400 );
			}
		}
		return true;
	}

	public function can_change_term_language( int $term_taxonomy_id, string $language ): true|WP_Error {
		$taxonomies = $this->types->linked_taxonomies();
		$post_types = $this->types->linked_post_types();
		if ( array() === $taxonomies || array() === $post_types ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded linked taxonomy and post-type placeholders.
		$conflict = $this->database->get_var( $this->database->prepare( 'SELECT p.ID FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = %d AND tt.taxonomy IN (' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') AND p.post_type IN (' . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . ') AND (p.language IS NULL OR p.language <> %s) LIMIT 1', $this->database->term_relationships, $this->database->term_taxonomy, $this->database->posts, $term_taxonomy_id, ...array_merge( $taxonomies, $post_types, array( $language ) ) ) );
		return null !== $conflict ? $this->error( 'pwmlang_term_language_in_use', __( 'Remove or translate incompatible post assignments before changing this term language.', 'presswow-multilanguage' ), 409 ) : true;
	}

	public function post_language( int $post_id ): string {
		return $this->post_languages->language( $post_id );
	}

	/**
	 * @param array<int, int> $term_ids
	 * @return array<int, int>|WP_Error
	 */
	public function assign( int $post_id, array $term_ids, string $taxonomy, bool $append = false ): array|WP_Error {
		if ( ! $this->applies_to( $post_id, $taxonomy ) ) {
			return wp_set_object_terms( $post_id, $term_ids, $taxonomy, $append );
		}
		$locked = $this->assignment_lock->acquire( $this->assignment_keys( $post_id, array( $taxonomy => $term_ids ) ) );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$internal = false;
		try {
			$valid = $this->validate( $post_id, $term_ids, $taxonomy );
			if ( $valid instanceof WP_Error ) {
				return $valid;
			}
			++self::$internal_write_depth;
			$internal = true;
			return $this->with_assignment_language( $this->post_language( $post_id ), static fn(): array|WP_Error => wp_set_object_terms( $post_id, $term_ids, $taxonomy, $append ) );
		} finally {
			if ( $internal ) {
				--self::$internal_write_depth;
			}
			$this->assignment_lock->release( $locked );
		}
	}

	public function remap_post( int $post_id, string $old_language, string $new_language ): void {
		$locked_post = $this->assignment_lock->acquire( array_map( static fn( string $taxonomy ): string => Term_Assignment_Lock::post_key( $post_id, $taxonomy ), $this->types->linked_taxonomies() ) );
		if ( $locked_post instanceof WP_Error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
			throw new RuntimeException( $locked_post->get_error_message() );
		}
		$locked_terms = array();
		$assignments  = null;
		$internal     = false;
		try {
			$stable = $this->lock_stable_remap_terms( $post_id, $new_language );
			if ( $stable instanceof WP_Error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
				throw new RuntimeException( $stable->get_error_message() );
			}
			list( $locked_terms, $assignments, $mapped ) = $stable;
			++self::$internal_write_depth;
			$internal = true;
			$this->transaction->run( fn() => $this->apply_assignments( $post_id, $new_language, $mapped, $assignments, $old_language ) );
		} catch ( Throwable $error ) {
			if ( is_array( $assignments ) ) {
				try {
					$this->apply_assignments( $post_id, $old_language, $assignments );
				} catch ( Throwable $restore_error ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve recovery failure.
					throw new RuntimeException( 'Taxonomy assignment remapping failed and its previous state could not be restored.', 0, $restore_error );
				}
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throw original failure.
			throw $error;
		} finally {
			if ( $internal ) {
				--self::$internal_write_depth;
			}
			$this->assignment_lock->release( $locked_terms );
			$this->assignment_lock->release( $locked_post );
			$post_type = get_post_type( $post_id );
			clean_object_term_cache( $post_id, is_string( $post_type ) ? $post_type : 'post' );
		}
	}

	public function is_internal_write(): bool {
		return 0 < self::$internal_write_depth;
	}

	public function assignment_language(): ?string {
		return $this->coordinator_assignment_language ?? $this->rest_assignment_language ?? self::$request_assignment_language;
	}

	public function expose_authoritative_relationships( mixed $args, mixed $object_ids = array(), mixed $taxonomies = array() ): mixed {
		if ( ! is_array( $args ) || ! is_array( $object_ids ) || ! is_array( $taxonomies ) ) {
			return $args;
		}
		unset( $args['_pwmlang_authoritative_relationships'] );
		$first = $taxonomies[0] ?? '';
		return 1 === count( $object_ids ) && 1 === count( $taxonomies ) && is_string( $first ) && 'tt_ids' === ( $args['fields'] ?? null ) && 'none' === ( $args['orderby'] ?? null ) && false === ( $args['update_term_meta_cache'] ?? null ) && $this->filters_relationship_queries( $first )
		? $this->relationship_query_authorization->authorize_core_read( $args, array_map( 'intval', $object_ids ), array_map( 'strval', $taxonomies ) )
		: $args;
	}

	public function expose_exact_term_identity( mixed $defaults, mixed $term = '' ): mixed {
		if ( is_array( $defaults ) && is_int( $term ) && 0 < $term ) {
			$defaults['_pwmlang_exact_identity'] = true;
		}
		return $defaults;
	}

	public function guard_core_relationship( mixed $object_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		if ( ! is_numeric( $object_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$object_id = (int) $object_id;
		$tt_id     = (int) $term_taxonomy_id;
		$key       = $object_id . ':' . $tt_id;
		unset( $this->blocked_relationships[ $key ], $this->validated_relationships[ $key ] );
		if ( $this->is_internal_write() || ! $this->applies_to( $object_id, $taxonomy ) ) {
			return;
		}
		$term_id       = $this->term_identities->term_id( $tt_id, $taxonomy );
		$locked        = $this->acquire_core_locks( array( Term_Assignment_Lock::post_key( $object_id, $taxonomy ), 0 < $term_id ? Term_Assignment_Lock::term_key( $term_id ) : '' ) );
		$post_language = $this->effective_post_language( $object_id );
		if ( ! $locked || 1 > $term_id || '' === $post_language || $this->validate_language( $post_language, array( $term_id ), $taxonomy ) instanceof WP_Error ) {
			$this->blocked_relationships[ $key ]                     = true;
			$this->dirty_assignments[ $object_id . ':' . $taxonomy ] = true;
			return;
		}
		$this->validated_relationships[ $key ] = true;
	}

	public function remove_blocked_relationship( mixed $object_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		$key = is_numeric( $object_id ) && is_numeric( $term_taxonomy_id ) && is_string( $taxonomy ) ? (int) $object_id . ':' . (int) $term_taxonomy_id : '';
		if ( isset( $this->blocked_relationships[ $key ] ) ) {
			unset( $this->blocked_relationships[ $key ] );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
			$this->database->query( $this->database->prepare( 'DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id = %d', $this->database->term_relationships, (int) $object_id, (int) $term_taxonomy_id ) );
			wp_cache_delete( (int) $object_id, $taxonomy . '_relationships' );
		}
	}

	public function guard_core_removal( mixed $object_id, mixed $term_taxonomy_ids = array(), mixed $taxonomy = '' ): void {
		if ( is_numeric( $object_id ) && is_array( $term_taxonomy_ids ) && is_string( $taxonomy ) && ! $this->is_internal_write() && $this->applies_to( (int) $object_id, $taxonomy ) ) {
			$term_keys = array_map( array( Term_Assignment_Lock::class, 'term_key' ), $this->term_identities->term_ids( array_map( 'intval', $term_taxonomy_ids ), $taxonomy ) );
			$this->acquire_core_locks( array_merge( array( Term_Assignment_Lock::post_key( (int) $object_id, $taxonomy ) ), $term_keys ) );
		}
	}

	public function finish_core_assignment( mixed $object_id, mixed $terms = array(), mixed $term_taxonomy_ids = array(), mixed $taxonomy = '', mixed $append = false, mixed $old_term_taxonomy_ids = array() ): void {
		unset( $terms, $append );
		if ( ! is_numeric( $object_id ) || ! is_string( $taxonomy ) || $this->is_internal_write() ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( $this->applies_to( $object_id, $taxonomy ) ) {
			$scope_key = $object_id . ':' . $taxonomy;
			$tt_ids    = is_array( $term_taxonomy_ids ) ? array_map( 'intval', $term_taxonomy_ids ) : array();
			$old_set   = is_array( $old_term_taxonomy_ids ) ? array_flip( array_map( 'intval', $old_term_taxonomy_ids ) ) : array();
			$cleanup   = isset( $this->dirty_assignments[ $scope_key ] );
			unset( $this->dirty_assignments[ $scope_key ] );
			foreach ( $tt_ids as $tt_id ) {
				$key     = $object_id . ':' . $tt_id;
				$cleanup = $cleanup || ( ! isset( $old_set[ $tt_id ] ) && ! isset( $this->validated_relationships[ $key ] ) );
				unset( $this->validated_relationships[ $key ] );
			}
			try {
				if ( $cleanup ) {
					$this->remove_incompatible_relationships( $object_id, $taxonomy );
				}
			} finally {
				$this->assignment_lock->release( $this->core_lock_keys );
				$this->core_lock_keys = array();
			}
		}
		if ( null !== $this->after_assignment ) {
			( $this->after_assignment )( $object_id, $taxonomy );
		}
	}

	public function register_rest_validation(): void {
		foreach ( $this->types->linked_post_types() as $post_type ) {
			add_filter( 'rest_pre_insert_' . $post_type, array( $this, 'validate_rest_assignments' ), 10, 2 );
		}
	}

	public function validate_rest_assignments( mixed $prepared_post, mixed $request = null ): mixed {
		$post_type = is_object( $prepared_post ) && ! $prepared_post instanceof WP_Error && $request instanceof WP_REST_Request && isset( $prepared_post->post_type ) && is_string( $prepared_post->post_type ) ? $prepared_post->post_type : '';
		if ( '' === $post_type ) {
			return $prepared_post;
		}
		$post_id   = (int) $request->get_param( 'id' );
		$requested = array();
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			$base = is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name;
			if ( $this->types->is_linked_taxonomy( $taxonomy->name ) && $taxonomy->show_in_rest && $request->has_param( $base ) ) {
				$requested[ $taxonomy->name ] = array_values( array_filter( array_map( 'absint', (array) $request->get_param( $base ) ) ) );
			}
		}
		if ( 0 < $post_id && array() === $requested ) {
			return $prepared_post;
		}
		$post_language = 0 < $post_id ? $this->post_language( $post_id ) : $this->new_post_language( $request );
		if ( $post_language instanceof WP_Error || '' === $post_language ) {
			return $post_language instanceof WP_Error ? $post_language : $this->error( 'pwmlang_post_language_missing', __( 'The post has no language for term assignment.', 'presswow-multilanguage' ), 409 );
		}
		$lock = $this->assignment_lock->acquire( $this->assignment_keys( $post_id, $requested ) );
		if ( $lock instanceof WP_Error ) {
			return $lock;
		}
		$this->rest_lock_keys = $lock;
		foreach ( $requested as $taxonomy => $term_ids ) {
			$result = $this->validate_language( $post_language, $term_ids, $taxonomy );
			if ( $result instanceof WP_Error ) {
				$this->finish_rest_request();
				return $result;
			}
		}
		$this->rest_assignment_language    = $post_language;
		self::$request_assignment_language = $post_language;
		return $prepared_post;
	}

	public function finish_rest_assignment( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		unset( $handler, $request );
		$this->finish_rest_request();
		return $response;
	}

	public function filter_new_post_language( mixed $language ): mixed {
		return $this->rest_assignment_language ?? $language;
	}

	public function scope_assignment_query( mixed $query ): void {
		if ( $query instanceof WP_Term_Query && null !== $this->rest_assignment_language ) {
			$query->query_vars['language'] = $this->rest_assignment_language;
		}
	}

	public function release_all_locks(): void {
		$this->finish_rest_request();
		$this->core_lock_keys          = array();
		$this->blocked_relationships   = array();
		$this->validated_relationships = array();
		$this->dirty_assignments       = array();
		$this->assignment_lock->release_all();
	}

	/** @return array<string, array<int, int>> */
	private function read_assignments( int $post_id ): array {
		$taxonomies  = $this->types->linked_taxonomies();
		$assignments = array_fill_keys( $taxonomies, array() );
		if ( array() !== $taxonomies ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded linked taxonomy placeholders.
			$rows = $this->database->get_results( $this->database->prepare( 'SELECT tt.taxonomy, tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy IN (' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') ORDER BY tt.term_id', $this->database->term_relationships, $this->database->term_taxonomy, $post_id, ...$taxonomies ), ARRAY_A );
			if ( '' !== $this->database->last_error ) {
				throw new RuntimeException( 'Existing taxonomy assignments could not be read.' );
			}
			foreach ( $rows as $row ) {
				$assignments[ (string) $row['taxonomy'] ][] = (int) $row['term_id'];
			}
		}
		return $assignments;
	}

	/**
	 * @param array<string, array<int, int>>      $target_map
	 * @param array<string, array<int, int>>|null $remove_map
	 */
	private function apply_assignments( int $post_id, string $target_language, array $target_map, ?array $remove_map = null, string $remove_language = '' ): void {
		foreach ( $target_map as $taxonomy => $term_ids ) {
			if ( null === $remove_map ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
				if ( false === $this->database->query( $this->database->prepare( 'DELETE tr FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $this->database->term_relationships, $this->database->term_taxonomy, $post_id, $taxonomy ) ) ) {
					throw new RuntimeException( 'Partial taxonomy assignments could not be removed during recovery.' );
				}
				wp_cache_delete( $post_id, $taxonomy . '_relationships' );
			} elseif ( array() !== ( $remove_map[ $taxonomy ] ?? array() ) ) {
				$removed = $this->with_assignment_language( $remove_language, static fn(): bool|WP_Error => wp_remove_object_terms( $post_id, $remove_map[ $taxonomy ], $taxonomy ) );
				if ( $removed instanceof WP_Error || false === $removed ) {
					throw new RuntimeException( 'Previous taxonomy assignments could not be removed.' );
				}
			}
			if ( $this->with_assignment_language( $target_language, static fn(): array|WP_Error => wp_set_object_terms( $post_id, $term_ids, $taxonomy, false ) ) instanceof WP_Error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
				throw new RuntimeException( null === $remove_map ? 'Previous taxonomy assignments could not be restored.' : 'Translated taxonomy assignments could not be stored.' );
			}
		}
	}

	/**
	 * @param array<string, array<int, int>> $requested
	 * @return array<int, string>
	 */
	private function assignment_keys( int $post_id, array $requested ): array {
		$keys = array();
		foreach ( $requested as $taxonomy => $term_ids ) {
			if ( 0 < $post_id ) {
				$keys[] = Term_Assignment_Lock::post_key( $post_id, $taxonomy );
			}
			foreach ( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) as $term_id ) {
				$keys[] = Term_Assignment_Lock::term_key( $term_id );
			}
		}
		return $keys;
	}

	/** @return array{0: array<int, string>, 1: array<string, array<int, int>>, 2: array<string, array<int, int>>}|WP_Error */
	private function lock_stable_remap_terms( int $post_id, string $new_language ): array|WP_Error {
		$assignments = $this->read_assignments( $post_id );
		$mapped      = $this->mapper->map( $assignments, $new_language );
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$lock = $this->assignment_lock->acquire( $this->assignment_keys( 0, array_merge_recursive( $assignments, $mapped ) ) );
			if ( $lock instanceof WP_Error ) {
				return $lock;
			}
			$current  = $this->read_assignments( $post_id );
			$remapped = $this->mapper->map( $current, $new_language );
			if ( $assignments === $current && $mapped === $remapped ) {
				return array( $lock, $current, $remapped );
			}
			$this->assignment_lock->release( $lock );
			$assignments = $current;
			$mapped      = $remapped;
		}
		return $this->error( 'pwmlang_assignment_changed', __( 'Taxonomy assignments changed while their translations were being resolved. Please retry.', 'presswow-multilanguage' ), 409 );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function with_assignment_language( string $language, callable $operation ): mixed {
		$previous                              = $this->coordinator_assignment_language;
		$this->coordinator_assignment_language = $language;
		try {
			return $operation();
		} finally {
			$this->coordinator_assignment_language = $previous;
		}
	}

	/** @param array<int, string> $keys */
	private function acquire_core_locks( array $keys ): bool {
		$keys = array_values( array_diff( array_filter( array_unique( $keys ) ), $this->core_lock_keys ) );
		if ( array() === $keys ) {
			return true;
		}
		$borrowed = $this->assignment_lock->borrows_closed_scope();
		$locked   = $this->assignment_lock->acquire( $keys );
		if ( $locked instanceof WP_Error ) {
			return false;
		}
		$this->core_lock_keys = $borrowed ? $this->core_lock_keys : array_values( array_unique( array_merge( $this->core_lock_keys, $locked ) ) );
		return true;
	}

	private function remove_incompatible_relationships( int $post_id, string $taxonomy ): void {
		$language = $this->effective_post_language( $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		$invalid = array_map( 'intval', $this->database->get_col( $this->database->prepare( 'SELECT tr.term_taxonomy_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s AND (%s = %s OR t.language IS NULL OR t.language <> %s)', $this->database->term_relationships, $this->database->term_taxonomy, $this->database->terms, $post_id, $taxonomy, $language, '', $language ) ) );
		if ( array() !== $invalid ) {
			$ids = implode( ', ', $invalid );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs.
			$this->database->query( $this->database->prepare( "DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id IN ({$ids})", $this->database->term_relationships, $post_id ) );
			wp_cache_delete( $post_id, $taxonomy . '_relationships' );
			wp_update_term_count( $invalid, $taxonomy );
		}
	}

	private function new_post_language( WP_REST_Request $request ): string|WP_Error {
		$available = fn( string $code ): bool => 1 === preg_match( '/^[a-z]{2}$/D', $code ) && null !== $this->languages->get( $code ) && $this->availability->accepts_content_writes( $code );
		$explicit  = $request->get_param( 'pwmlang_language' );
		if ( null !== $explicit ) {
			$code = is_string( $explicit ) ? strtolower( trim( $explicit ) ) : '';
			return $available( $code ) ? $code : $this->error( 'pwmlang_invalid_post_language', __( 'The requested post language is unavailable.', 'presswow-multilanguage' ), 400 );
		}
		foreach ( array( $this->context->current()->code, $this->languages->default()?->code ) as $candidate ) {
			if ( null !== $candidate && $available( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	private function finish_rest_request(): void {
		$this->rest_assignment_language    = null;
		self::$request_assignment_language = null;
		if ( array() !== $this->rest_lock_keys ) {
			$this->assignment_lock->release( $this->rest_lock_keys );
			$this->rest_lock_keys = array();
		}
	}

	private function effective_post_language( int $post_id ): string {
		$language = $this->post_language( $post_id );
		return '' !== $language ? $language : ( $this->assignment_language() ?? '' );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
