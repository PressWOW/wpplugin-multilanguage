<?php
/**
 * Term assignment policy, core/REST lifecycle hooks, and language remapping coordinator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use Closure;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_Term_Query;
use wpdb;

/**
 * Coordinates same-language taxonomy assignment validation, core/REST hooks,
 * serialized relationship locking, and atomic language remapping.
 */
final class Term_Assignment_Coordinator implements Post_Language_Remapper, Hookable {

	private wpdb $wpdb;

	private Transaction $transaction;

	private Reference_Resolution_Policy $references;

	/** Runs only after the source invariant is final and its assignment locks are released. */
	private ?Closure $after_assignment;

	private ?string $coordinator_assignment_language = null;

	private ?string $rest_assignment_language = null;

	/**
	 * The REST language is process-wide because multiple assignment services may
	 * observe the same core relationship write in integration contexts.
	 */
	private static ?string $request_assignment_language = null;

	private static int $internal_write_depth = 0;

	/** @var array<int, string> */
	private array $rest_lock_keys = array();

	/** @var array<int, string> */
	private array $core_lock_keys = array();

	/** @var array<string, true> */
	private array $blocked_relationships = array();

	public function __construct(
		private Content_Mode_Registry $types,
		private Taxonomy_Assignment_Mapper $mapper,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Scoped_Context $context,
		wpdb $database,
		Transaction $transaction,
		private Term_Assignment_Lock $assignment_lock,
		private Authoritative_Relationship_Query_Authorization $relationship_query_authorization,
		?callable $after_assignment = null,
		?Reference_Resolution_Policy $references = null
	) {
		$this->wpdb             = $database;
		$this->transaction      = $transaction;
		$this->after_assignment = null === $after_assignment ? null : Closure::fromCallable( $after_assignment );
		$this->references       = $references ?? new Reference_Resolution_Policy(
			array( $this->availability, 'canonical_code' ),
			array( $this->availability, 'is_registered_storage_readable' )
		);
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
	 * @param array<int,int> $term_ids Term IDs.
	 * @return true|WP_Error
	 */
	public function validate( int $post_id, array $term_ids, string $taxonomy ): true|WP_Error {
		if ( ! $this->applies_to( $post_id, $taxonomy ) ) {
			return true;
		}
		$post_language = $this->post_language( $post_id );
		if ( '' === $post_language ) {
			return new WP_Error(
				'pwmlang_post_language_missing',
				__( 'The post has no language for term assignment.', 'presswow-multilanguage' ),
				array( 'status' => 409 )
			);
		}

		return $this->validate_language( $post_language, $term_ids, $taxonomy );
	}

	public function applies_to( int $post_id, string $taxonomy ): bool {
		$post_type = get_post_type( $post_id );

		return is_string( $post_type )
		&& $this->types->is_linked_post_type( $post_type )
		&& $this->types->is_linked_taxonomy( $taxonomy );
	}

	/** Whether public term queries can filter this taxonomy by language. */
	public function filters_relationship_queries( string $taxonomy ): bool {
		return $this->types->is_linked_taxonomy( $taxonomy );
	}

	/**
	 * @param array<int,int> $term_ids Term IDs.
	 * @return true|WP_Error
	 */
	public function validate_language( string $post_language, array $term_ids, string $taxonomy ): true|WP_Error {
		if ( ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return true;
		}
		$term_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
		if ( array() === $term_ids ) {
			return true;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		$sql          = "SELECT t.term_id, t.language FROM %i AS t
			INNER JOIN %i AS tt ON tt.term_id = t.term_id
			WHERE tt.taxonomy = %s AND t.term_id IN ({$placeholders})";
		$query        = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer placeholder count is constructed immediately above.
			$sql,
			array_merge(
				array( $this->wpdb->terms, $this->wpdb->term_taxonomy, $taxonomy ),
				$term_ids
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || count( $rows ) !== count( $term_ids ) ) {
			return new WP_Error(
				'pwmlang_invalid_term_assignment',
				__( 'One or more assigned terms are unavailable.', 'presswow-multilanguage' ),
				array( 'status' => 400 )
			);
		}
		foreach ( $rows as $row ) {
			$term_language = (string) $row['language'];
			$resolution    = $this->references->resolve(
				Reference_Kind::TAXONOMY_RELATIONSHIP,
				$post_language,
				new Reference_Candidate( (int) $row['term_id'], $term_language, true ),
				null,
				Reference_Failure_Mode::REJECT
			);
			if ( Reference_Outcome::ACCEPTED !== $resolution->outcome() ) {
				return new WP_Error(
					'pwmlang_term_language_mismatch',
					__( 'Assigned terms must use the post language.', 'presswow-multilanguage' ),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/**
	 * Block a term language change while assigned posts use another language.
	 */
	public function can_change_term_language( int $term_taxonomy_id, string $language ): true|WP_Error {
		$taxonomy_query = $this->wpdb->prepare(
			'SELECT taxonomy FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$taxonomy = $this->wpdb->get_var( $taxonomy_query );
		if ( ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return true;
		}
		$post_types = $this->types->linked_post_types();
		if ( array() === $post_types ) {
			return true;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count comes from the configured linked post-type list.
		$sql = "SELECT p.ID FROM %i AS tr
			INNER JOIN %i AS p ON p.ID = tr.object_id
			WHERE tr.term_taxonomy_id = %d
				AND p.post_type IN ({$placeholders})
				AND (p.language IS NULL OR p.language <> %s)
			LIMIT 1";
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic post-type placeholders are supplied in the merged argument array.
		$query = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement contains only fixed SQL and the bounded placeholder list above.
			$sql,
			array_merge(
				array(
					$this->wpdb->term_relationships,
					$this->wpdb->posts,
					$term_taxonomy_id,
				),
				$post_types,
				array( $language )
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( null !== $this->wpdb->get_var( $query ) ) {
			return new WP_Error(
				'pwmlang_term_language_in_use',
				__( 'Remove or translate incompatible post assignments before changing this term language.', 'presswow-multilanguage' ),
				array( 'status' => 409 )
			);
		}

		return true;
	}

	public function post_language( int $post_id ): string {
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->wpdb->get_var( $query );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Validate before invoking WordPress's assignment API.
	 *
	 * @param array<int,int> $term_ids Term IDs.
	 * @return array<int,int>|WP_Error
	 */
	public function assign( int $post_id, array $term_ids, string $taxonomy, bool $append = false ): array|WP_Error {
		if ( ! $this->applies_to( $post_id, $taxonomy ) ) {
			return wp_set_object_terms( $post_id, $term_ids, $taxonomy, $append );
		}
		$locked = $this->assignment_lock->acquire(
			$this->assignment_keys( $post_id, array( $taxonomy => $term_ids ) )
		);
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

			return $this->with_assignment_language(
				$this->post_language( $post_id ),
				static fn(): array|WP_Error => wp_set_object_terms( $post_id, $term_ids, $taxonomy, $append )
			);
		} finally {
			if ( $internal ) {
				--self::$internal_write_depth;
			}
			$this->assignment_lock->release( $locked );
		}
	}

	/**
	 * Replace every enabled assignment with its target-language sibling.
	 */
	public function remap_post( int $post_id, string $old_language, string $new_language ): void {
		$post_keys   = array_map(
			static fn( string $taxonomy ): string => Term_Assignment_Lock::post_key( $post_id, $taxonomy ),
			$this->types->linked_taxonomies()
		);
		$locked_post = $this->assignment_lock->acquire( $post_keys );
		if ( $locked_post instanceof WP_Error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport is not rendered output.
			throw new RuntimeException( $locked_post->get_error_message() );
		}
		$locked_terms = array();
		$internal     = false;
		$assignments  = null;
		try {
			$assignments  = $this->read_assignments( $post_id );
			$mapped       = $this->mapper->map( $assignments, $new_language );
			$locked_terms = $this->lock_stable_remap_terms( $post_id, $new_language, $assignments, $mapped );
			if ( $locked_terms instanceof WP_Error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport is not rendered output.
				throw new RuntimeException( $locked_terms->get_error_message() );
			}
			$assignments = $this->read_assignments( $post_id );
			$mapped      = $this->mapper->map( $assignments, $new_language );
			++self::$internal_write_depth;
			$internal = true;
			$this->transaction->run(
				function () use ( $post_id, $old_language, $new_language, $assignments, $mapped ): void {
					$this->replace_assignments( $post_id, $old_language, $new_language, $assignments, $mapped );
				}
			);
		} catch ( Throwable $error ) {
			if ( ! is_array( $assignments ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throw the original internal failure.
				throw $error;
			}
			try {
				$this->restore_assignments( $post_id, $old_language, $assignments );
			} catch ( Throwable $restore_error ) {
				throw new RuntimeException(
					'Taxonomy assignment remapping failed and its previous state could not be restored.',
					0,
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the recovery failure.
					$restore_error
				);
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throw the original remapping failure.
			throw $error;
		} finally {
			if ( $internal ) {
				--self::$internal_write_depth;
			}
			if ( is_array( $locked_terms ) ) {
				$this->assignment_lock->release( $locked_terms );
			}
			$this->assignment_lock->release( $locked_post );
			$post_type = get_post_type( $post_id );
			clean_object_term_cache( $post_id, is_string( $post_type ) ? $post_type : 'post' );
		}
	}

	/**
	 * Whether a coordinated assignment is already inside the core write.
	 */
	public function is_internal_write(): bool {
		return 0 < self::$internal_write_depth;
	}

	/**
	 * Language scoped by the current coordinated or REST write, when any.
	 */
	public function assignment_language(): ?string {
		return $this->coordinator_assignment_language
		?? $this->rest_assignment_language
		?? self::$request_assignment_language;
	}

	/**
	 * Mark only core's old-relationship discovery as authoritative.
	/** Allow core relationship reads when replacing term assignments. */
	public function expose_authoritative_relationships( mixed $args, mixed $object_ids = array(), mixed $taxonomies = array() ): mixed {
		if ( ! is_array( $args ) || ! is_array( $object_ids ) || ! is_array( $taxonomies ) ) {
			return $args;
		}
		unset( $args['_pwmlang_authoritative_relationships'] );
		$first_taxonomy = $taxonomies[0] ?? '';
		if (
			1 !== count( $object_ids )
			|| 1 !== count( $taxonomies )
			|| ! is_string( $first_taxonomy )
			|| 'tt_ids' !== ( $args['fields'] ?? null )
			|| 'none' !== ( $args['orderby'] ?? null )
			|| false !== ( $args['update_term_meta_cache'] ?? null )
			|| ! $this->filters_relationship_queries( $first_taxonomy )
			|| ! $this->is_core_assignment_relationship_read()
		) {
			return $args;
		}

		return $this->relationship_query_authorization->authorize(
			$args,
			array_map( 'intval', $object_ids ),
			array_map( 'strval', $taxonomies )
		);
	}

	/** Exact integer identity must reach the relationship guard. */
	public function expose_exact_term_identity( mixed $defaults, mixed $term = '' ): mixed {
		if ( is_array( $defaults ) && is_int( $term ) && 0 < $term ) {
			$defaults['_pwmlang_exact_identity'] = true;
		}

		return $defaults;
	}

	/**
	 * Guard direct core relationship insertion at the narrowest boundary.
	 */
	public function guard_core_relationship( mixed $object_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		if ( ! is_numeric( $object_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$object_id        = (int) $object_id;
		$term_taxonomy_id = (int) $term_taxonomy_id;
		$relationship_key = $object_id . ':' . $term_taxonomy_id;
		unset( $this->blocked_relationships[ $relationship_key ] );
		if ( $this->is_internal_write() || ! $this->applies_to( $object_id, $taxonomy ) ) {
			return;
		}
		$term_id       = $this->term_id_for_taxonomy_id( $term_taxonomy_id, $taxonomy );
		$locked        = $this->acquire_core_locks(
			array(
				Term_Assignment_Lock::post_key( $object_id, $taxonomy ),
				0 < $term_id ? Term_Assignment_Lock::term_key( $term_id ) : '',
			)
		);
		$post_language = $this->post_language( $object_id );
		if ( '' === $post_language ) {
			$post_language = $this->assignment_language() ?? '';
		}
		$valid = 0 < $term_id && '' !== $post_language
		? $this->validate_language( $post_language, array( $term_id ), $taxonomy )
		: new WP_Error( 'pwmlang_invalid_term_assignment' );
		if ( ! $locked || $valid instanceof WP_Error ) {
			$this->blocked_relationships[ $relationship_key ] = true;
		}
	}

	/**
	 * Remove a relationship rejected immediately after core inserts it.
	 */
	public function remove_blocked_relationship( mixed $object_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		if ( ! is_numeric( $object_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$object_id        = (int) $object_id;
		$term_taxonomy_id = (int) $term_taxonomy_id;
		$key              = $object_id . ':' . $term_taxonomy_id;
		if ( ! isset( $this->blocked_relationships[ $key ] ) ) {
			return;
		}
		unset( $this->blocked_relationships[ $key ] );
		$this->wpdb->delete(
			$this->wpdb->term_relationships,
			array(
				'object_id'        => $object_id,
				'term_taxonomy_id' => $term_taxonomy_id,
			),
			array( '%d', '%d' )
		);
		wp_cache_delete( $object_id, $taxonomy . '_relationships' );
	}

	/**
	 * Serialize a direct core removal with remapping and language changes.
	 */
	public function guard_core_removal( mixed $object_id, mixed $term_taxonomy_ids = array(), mixed $taxonomy = '' ): void {
		if ( ! is_numeric( $object_id ) || ! is_array( $term_taxonomy_ids ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( $this->is_internal_write() || ! $this->applies_to( $object_id, $taxonomy ) ) {
			return;
		}
		$keys = array( Term_Assignment_Lock::post_key( $object_id, $taxonomy ) );
		foreach ( $this->term_ids_for_taxonomy_ids( array_map( 'intval', $term_taxonomy_ids ), $taxonomy ) as $term_id ) {
			$keys[] = Term_Assignment_Lock::term_key( $term_id );
		}
		$this->acquire_core_locks( $keys );
	}

	/**
	 * Reassert the invariant after direct core writes and release reservations.
	 */
	public function finish_core_assignment(
		mixed $object_id,
		mixed $terms = array(),
		mixed $term_taxonomy_ids = array(),
		mixed $taxonomy = '',
		mixed $append = false,
		mixed $old_term_taxonomy_ids = array()
	): void {
		unset( $terms, $term_taxonomy_ids, $append, $old_term_taxonomy_ids );
		if ( ! is_numeric( $object_id ) || ! is_string( $taxonomy ) || $this->is_internal_write() ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( $this->applies_to( $object_id, $taxonomy ) ) {
			try {
				$this->remove_incompatible_relationships( $object_id, $taxonomy );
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

	/**
	 * Validate Gutenberg/REST taxonomy fields before the controller writes them.
	 */
	public function validate_rest_assignments( mixed $prepared_post, mixed $request = null ): mixed {
		if ( ! is_object( $prepared_post ) || $prepared_post instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $prepared_post;
		}
		$post_id   = (int) $request->get_param( 'id' );
		$post_type = isset( $prepared_post->post_type ) && is_string( $prepared_post->post_type )
		? $prepared_post->post_type
		: '';
		if ( '' === $post_type ) {
			return $prepared_post;
		}
		$requested = $this->requested_terms( $post_type, $request );
		if ( 0 < $post_id && array() === $requested ) {
			return $prepared_post;
		}

		if ( 0 < $post_id ) {
			$post_language = $this->post_language( $post_id );
		} else {
			$resolved = $this->new_post_language( $request );
			if ( $resolved instanceof WP_Error ) {
				return $resolved;
			}
			$post_language = $resolved;
		}
		if ( '' === $post_language ) {
			return new WP_Error(
				'pwmlang_post_language_missing',
				__( 'The post has no language for term assignment.', 'presswow-multilanguage' ),
				array( 'status' => 409 )
			);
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

	/**
	 * End the query and lock scope retained across the REST controller write.
	 */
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
		$this->core_lock_keys        = array();
		$this->blocked_relationships = array();
		$this->assignment_lock->release_all();
	}

	/**
	 * Read every enabled taxonomy assignment without language query filtering.
	 *
	 * @return array<string,array<int,int>>
	 */
	private function read_assignments( int $post_id ): array {
		$assignments = array();
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$query = $this->wpdb->prepare(
				'SELECT tt.term_id FROM %i AS tr
				INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s
				ORDER BY tt.term_id',
				$this->wpdb->term_relationships,
				$this->wpdb->term_taxonomy,
				$post_id,
				$taxonomy
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$ids = $this->wpdb->get_col( $query );
			if ( '' !== $this->wpdb->last_error ) {
				throw new RuntimeException( 'Existing taxonomy assignments could not be read.' );
			}
			$assignments[ $taxonomy ] = array_map( 'intval', $ids );
		}

		return $assignments;
	}

	/**
	 * Perform one atomic, retry-safe assignment replacement.
	 *
	 * @param array<string,array<int,int>> $assignments Source assignments.
	 * @param array<string,array<int,int>> $mapped      Target assignments.
	 */
	private function replace_assignments(
		int $post_id,
		string $old_language,
		string $new_language,
		array $assignments,
		array $mapped
	): void {
		foreach ( $mapped as $taxonomy => $term_ids ) {
			$old_term_ids = $assignments[ $taxonomy ] ?? array();
			if ( array() !== $old_term_ids ) {
				$removed = $this->with_assignment_language(
					$old_language,
					static fn(): bool|WP_Error => wp_remove_object_terms( $post_id, $old_term_ids, $taxonomy )
				);
				if ( $removed instanceof WP_Error || false === $removed ) {
					throw new RuntimeException( 'Previous taxonomy assignments could not be removed.' );
				}
			}
			$result = $this->with_assignment_language(
				$new_language,
				static fn(): array|WP_Error => wp_set_object_terms( $post_id, $term_ids, $taxonomy, false )
			);
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( 'Translated taxonomy assignments could not be stored.' );
			}
		}
	}

	/**
	 * Compensate a non-transactional or caller-owned failed replacement exactly.
	 *
	 * @param array<string,array<int,int>> $assignments Source assignments.
	 */
	private function restore_assignments( int $post_id, string $old_language, array $assignments ): void {
		foreach ( $assignments as $taxonomy => $term_ids ) {
			$query = $this->wpdb->prepare(
				'DELETE tr FROM %i AS tr
				INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s',
				$this->wpdb->term_relationships,
				$this->wpdb->term_taxonomy,
				$post_id,
				$taxonomy
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $query ) ) {
				throw new RuntimeException( 'Partial taxonomy assignments could not be removed during recovery.' );
			}
			wp_cache_delete( $post_id, $taxonomy . '_relationships' );
			$result = $this->with_assignment_language(
				$old_language,
				static fn(): array|WP_Error => wp_set_object_terms( $post_id, $term_ids, $taxonomy, false )
			);
			if ( $result instanceof WP_Error ) {
				throw new RuntimeException( 'Previous taxonomy assignments could not be restored.' );
			}
		}
	}

	/**
	 * @param array<string,array<int,int>> $requested Requested terms by taxonomy.
	 * @return array<int,string>
	 */
	private function assignment_keys( int $post_id, array $requested ): array {
		$keys = array();
		foreach ( $requested as $taxonomy => $term_ids ) {
			if ( 0 < $post_id ) {
				$keys[] = Term_Assignment_Lock::post_key( $post_id, $taxonomy );
			}
			foreach ( array_values( array_unique( array_map( 'absint', $term_ids ) ) ) as $term_id ) {
				if ( 0 < $term_id ) {
					$keys[] = Term_Assignment_Lock::term_key( $term_id );
				}
			}
		}

		return $keys;
	}

	/**
	 * Lock source and mapped terms, retrying if a group changes before ownership.
	 *
	 * @param array<string,array<int,int>> $assignments Source assignments.
	 * @param array<string,array<int,int>> $mapped      Mapped assignments.
	 * @return array<int,string>|WP_Error
	 */
	private function lock_stable_remap_terms(
		int $post_id,
		string $new_language,
		array $assignments,
		array $mapped
	): array|WP_Error {
		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			$keys = $this->term_keys_from_assignments( array_merge_recursive( $assignments, $mapped ) );
			$lock = $this->assignment_lock->acquire( $keys );
			if ( $lock instanceof WP_Error ) {
				return $lock;
			}
			$current  = $this->read_assignments( $post_id );
			$remapped = $this->mapper->map( $current, $new_language );
			if ( $assignments === $current && $mapped === $remapped ) {
				return $lock;
			}
			$this->assignment_lock->release( $lock );
			$assignments = $current;
			$mapped      = $remapped;
		}

		return new WP_Error(
			'pwmlang_assignment_changed',
			__( 'Taxonomy assignments changed while their translations were being resolved. Please retry.', 'presswow-multilanguage' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * @param array<string,array<int,int>> $assignments Assignments.
	 * @return array<int,string>
	 */
	private function term_keys_from_assignments( array $assignments ): array {
		$keys = array();
		foreach ( $assignments as $term_ids ) {
			foreach ( $term_ids as $term_id ) {
				$term_id = absint( $term_id );
				if ( 0 < $term_id ) {
					$keys[] = Term_Assignment_Lock::term_key( $term_id );
				}
			}
		}

		return $keys;
	}

	/**
	 * @template T
	 * @param callable(): T $operation Assignment operation.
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

	/**
	 * @param array<int,string> $keys Logical lock keys.
	 */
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
		if ( $borrowed ) {
			return true;
		}
		$this->core_lock_keys = array_values( array_unique( array_merge( $this->core_lock_keys, $locked ) ) );

		return true;
	}

	private function term_id_for_taxonomy_id( int $term_taxonomy_id, string $taxonomy ): int {
		$query = $this->wpdb->prepare(
			'SELECT term_id FROM %i WHERE term_taxonomy_id = %d AND taxonomy = %s',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}

	/**
	 * Confirm wp_set_object_terms() directly owns this wp_get_object_terms() call.
	 */
	private function is_core_assignment_relationship_read(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Core exposes no pre-assignment hook; the direct caller check keeps the bypass query-local.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );

		return $this->has_direct_core_relationship_read( $trace, ABSPATH . 'wp-includes/taxonomy.php' );
	}

	/**
	 * The nearest relationship-read frame owns the filter invocation. Never
	 * borrow a trusted outer frame when a nested caller is untrusted.
	 *
	 * @param array<int,array<string,mixed>> $trace         Backtrace frames.
	 * @param string                         $taxonomy_file Expected core taxonomy file path.
	 */
	private function has_direct_core_relationship_read( array $trace, string $taxonomy_file ): bool {
		foreach ( $trace as $index => $frame ) {
			if ( 'wp_get_object_terms' !== $frame['function'] ) {
				continue;
			}

			return $this->is_global_core_taxonomy_frame( $frame, 'wp_get_object_terms', $taxonomy_file )
			&& isset( $trace[ $index + 1 ] )
			&& $this->is_global_function_frame( $trace[ $index + 1 ], 'wp_set_object_terms' );
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $frame Backtrace frame.
	 */
	private function is_global_core_taxonomy_frame( array $frame, string $expected_function, string $taxonomy_file ): bool {
		return $this->is_global_function_frame( $frame, $expected_function )
		&& str_replace( '\\', '/', (string) ( $frame['file'] ?? '' ) ) === str_replace( '\\', '/', $taxonomy_file );
	}

	/**
	 * @param array<string,mixed> $frame Backtrace frame.
	 */
	private function is_global_function_frame( array $frame, string $expected_function ): bool {
		return ( $frame['function'] ?? null ) === $expected_function
		&& ! array_key_exists( 'class', $frame )
		&& ! array_key_exists( 'type', $frame );
	}

	/**
	 * @param array<int,int> $term_taxonomy_ids Term-taxonomy IDs.
	 * @return array<int,int>
	 */
	private function term_ids_for_taxonomy_ids( array $term_taxonomy_ids, string $taxonomy ): array {
		$term_taxonomy_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_taxonomy_ids ) ) ) );
		if ( array() === $term_taxonomy_ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) );
		$sql          = "SELECT term_id FROM %i WHERE taxonomy = %s AND term_taxonomy_id IN ({$placeholders})";
		$query        = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer placeholder count is constructed immediately above.
			$sql,
			array_merge( array( $this->wpdb->term_taxonomy, $taxonomy ), $term_taxonomy_ids )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $this->wpdb->get_col( $query ) );
	}

	private function remove_incompatible_relationships( int $post_id, string $taxonomy ): void {
		$language = $this->post_language( $post_id );
		if ( '' === $language ) {
			$language = $this->assignment_language() ?? '';
		}
		$query = $this->wpdb->prepare(
			'SELECT tr.term_taxonomy_id FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			INNER JOIN %i AS t ON t.term_id = tt.term_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s
				AND (%s = %s OR t.language IS NULL OR t.language <> %s)',
			$this->wpdb->term_relationships,
			$this->wpdb->term_taxonomy,
			$this->wpdb->terms,
			$post_id,
			$taxonomy,
			$language,
			'',
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$invalid = array_map( 'intval', $this->wpdb->get_col( $query ) );
		if ( array() === $invalid ) {
			return;
		}
		$ids    = implode( ', ', $invalid );
		$delete = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
			"DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id IN ({$ids})",
			$this->wpdb->term_relationships,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$this->wpdb->query( $delete );
		wp_cache_delete( $post_id, $taxonomy . '_relationships' );
		wp_update_term_count( $invalid, $taxonomy );
	}

	/**
	 * @return array<string,array<int,int>>
	 */
	private function requested_terms( string $post_type, WP_REST_Request $request ): array {
		$requested = array();
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			if (
				! $this->types->is_linked_taxonomy( $taxonomy->name )
				|| ! $taxonomy->show_in_rest
			) {
				continue;
			}
			$base = is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base
			? $taxonomy->rest_base
			: $taxonomy->name;
			if ( ! $request->has_param( $base ) ) {
				continue;
			}
			$requested[ $taxonomy->name ] = array_values(
				array_filter( array_map( 'absint', (array) $request->get_param( $base ) ) )
			);
		}

		return $requested;
	}

	/**
	 * Resolve explicit REST, selected admin, then default language.
	 *
	 * @return string|WP_Error
	 */
	private function new_post_language( WP_REST_Request $request ): string|WP_Error {
		$explicit = $request->get_param( 'pwmlang_language' );
		if ( null !== $explicit ) {
			$code = is_string( $explicit ) ? strtolower( trim( $explicit ) ) : '';
			if ( ! $this->language_is_available( $code ) ) {
				return new WP_Error(
					'pwmlang_invalid_post_language',
					__( 'The requested post language is unavailable.', 'presswow-multilanguage' ),
					array( 'status' => 400 )
				);
			}

			return $code;
		}
		$context = $this->context->current();
		if ( null !== $context->code && $this->language_is_available( $context->code ) ) {
			return $context->code;
		}
		$default = $this->languages->default();

		return null !== $default && $this->language_is_available( $default->code ) ? $default->code : '';
	}

	private function language_is_available( string $code ): bool {
		$language = 1 === preg_match( '/^[a-z]{2}$/D', $code ) ? $this->languages->get( $code ) : null;

		return null !== $language && $this->availability->accepts_content_writes( $code );
	}

	private function finish_rest_request(): void {
		$this->rest_assignment_language    = null;
		self::$request_assignment_language = null;
		$this->assignment_lock->release( $this->rest_lock_keys );
		$this->rest_lock_keys = array();
	}
}
