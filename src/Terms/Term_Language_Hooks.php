<?php
/**
 * Term language lifecycle hooks, write context, record store, parent policy, and update coordination.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Taxonomy;
use wpdb;

/**
 * Owns term language hooks, write scopes, collision locking/reservations,
 * parent-language validation, managed term updates, and term record persistence.
 */
final class Term_Language_Hooks implements Hookable {

	private After_Commit_Publications $publications;

	private Reference_Resolution_Policy $references;

	private ?Closure $before_created_initialization;

	/** @var array<int, string> */
	private array $languages_stack = array();

	/** @var array<int, array<int, callable(): void>> */
	private array $explicit_cleanup_frames = array();

	private ?int $implicit_scope_index = null;

	private ?int $parent = null;

	private int $barrier_depth = 0;

	/** @var array<string, int> */
	private array $held_collision_locks = array();

	/** @var array<int, array{taxonomy: string, parent: int, language: string}> */
	private array $insert_reservations = array();

	/**
	 * Active prepared update sessions awaiting unwind in reverse lock order.
	 *
	 * @var array<int, array{taxonomy: string, parent: int, language: string, assignment_keys: array<int, string>, collision_reserved: bool, snapshot: array<string, scalar>}>
	 */
	private array $update_sessions = array();

	private int $managed_depth = 0;

	/** @var array<int, array<string, scalar>|null> */
	private array $managed_snapshots = array();

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Language_Mutation_Barrier $barrier,
		private Term_Translations $translations,
		private Transaction $transaction,
		private Term_Assignment_Lock $assignment_lock,
		private Term_Assignment_Coordinator $assignments,
		private wpdb $wpdb,
		?After_Commit_Publications $publications = null,
		?Reference_Resolution_Policy $references = null,
		?Closure $before_created_initialization = null
	) {
		$this->publications                  = $publications ?? new After_Commit_Publications( $wpdb, $transaction );
		$this->references                    = $references ?? new Reference_Resolution_Policy(
			array( $this, 'canonical_code' ),
			array( $this, 'is_registered_storage_readable' )
		);
		$this->before_created_initialization = $before_created_initialization;
	}

	public function register_hooks(): void {
		add_filter( 'pre_insert_term', array( $this, 'begin_request_insert' ), PHP_INT_MIN, 3 );
		add_filter( 'wp_update_term_parent', array( $this, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		add_action( 'created_term', array( $this, 'term_created' ), 1, 4 );
		add_action( 'edited_term', array( $this, 'term_edited' ), 1, 4 );
		add_action( 'created_term', array( $this, 'finish_request_write' ), PHP_INT_MAX );
		add_action( 'edited_term', array( $this, 'finish_request_write' ), PHP_INT_MAX );
		add_action( 'shutdown', array( $this, 'finish_request_write' ), PHP_INT_MAX );
	}

	/**
	 * Execute one core write with an explicit language.
	 *
	 * @template T
	 * @param callable(): T $operation Core write.
	 * @return T
	 */
	public function with_language( string $language, callable $operation ): mixed {
		if ( 0 === $this->barrier_depth ) {
			return $this->barrier->run(
				function () use ( $language, $operation ): mixed {
					++$this->barrier_depth;
					try {
						return $this->with_language( $language, $operation );
					} finally {
						--$this->barrier_depth;
					}
				}
			);
		}

		$this->assert_language( $language );
		$this->languages_stack[]         = $language;
		$this->explicit_cleanup_frames[] = array();
		try {
			return $operation();
		} finally {
			$callbacks = array_reverse( array_pop( $this->explicit_cleanup_frames ) );
			try {
				foreach ( $callbacks as $callback ) {
					$callback();
				}
			} finally {
				array_pop( $this->languages_stack );
			}
		}
	}

	/**
	 * Register cleanup for the nearest explicit write boundary.
	 */
	public function cleanup_after_explicit_write( callable $cleanup ): void {
		$index = array_key_last( $this->explicit_cleanup_frames );
		if ( null !== $index ) {
			$this->explicit_cleanup_frames[ $index ][] = $cleanup;
		}
	}

	/**
	 * Execute a direct store write inside the same barrier family.
	 *
	 * @template T
	 * @param callable(): T $operation Store write.
	 * @return T
	 */
	public function with_barrier( callable $operation ): mixed {
		if ( 0 < $this->barrier_depth ) {
			return $operation();
		}

		return $this->barrier->run(
			function () use ( $operation ): mixed {
				++$this->barrier_depth;
				try {
					return $operation();
				} finally {
					--$this->barrier_depth;
				}
			}
		);
	}

	public function current_language(): ?string {
		if ( null !== $this->implicit_scope_index && ! $this->core_term_write_is_active() ) {
			$this->clear_implicit_scope();
			return null;
		}
		$language = end( $this->languages_stack );

		return is_string( $language ) ? $language : null;
	}

	public function current_parent(): ?int {
		if ( null !== $this->implicit_scope_index && ! $this->core_term_write_is_active() ) {
			$this->clear_implicit_scope();
		}

		return $this->parent;
	}

	public function set_parent( ?int $parent_id ): void {
		$this->parent = $parent_id;
	}

	public function begin_implicit_scope( string $language ): void {
		if ( null !== $this->current_language() ) {
			return;
		}
		$this->assert_language( $language );
		$this->implicit_scope_index = count( $this->languages_stack );
		$this->languages_stack[]    = $language;
	}

	public function clear_implicit_scope(): void {
		$this->parent = null;
		if ( null !== $this->implicit_scope_index ) {
			array_splice( $this->languages_stack, $this->implicit_scope_index, 1 );
			$this->implicit_scope_index = null;
		}
	}

	/**
	 * @param array<string, mixed> $args Core write arguments.
	 */
	public function language_from_input( array $args ): ?string {
		$value = $args['pwmlang_language'] ?? null;
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-z]{2}$/D', $value ) ) {
			return null;
		}
		try {
			$this->assert_language( $value );
		} catch ( DomainException ) {
			return null;
		}

		return $value;
	}

	/** @return array<int, string> */
	public function storage_codes( string $language ): array {
		return $this->availability->storage_codes( $language );
	}

	public function codes_match( string $first, string $second ): bool {
		return $this->availability->codes_match( $first, $second );
	}

	public function canonical_code( string $language ): string {
		return $this->availability->canonical_code( $language );
	}

	public function is_registered_storage_readable( string $language ): bool {
		return $this->availability->is_registered_storage_readable( $language );
	}

	public function default_code(): ?string {
		$default = $this->languages->default();

		return null === $default ? null : $default->code;
	}

	public function accepts_write( string $language ): bool {
		try {
			$record = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		} catch ( DomainException ) {
			return false;
		}

		return null !== $record && $this->availability->accepts_content_writes( $language );
	}

	public function assert_language( string $language ): void {
		if ( ! $this->accepts_write( $language ) ) {
			throw new DomainException( 'The requested term language is unavailable.' );
		}
	}

	/**
	 * Validate that a linked term parent shares the authoritative language of the child.
	 *
	 * @return true|WP_Error
	 */
	public function validate_parent( int $parent_id, string $taxonomy, string $language ): true|WP_Error {
		if ( 1 > $parent_id || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return true;
		}
		$parent     = $this->taxonomy_row_for_term( $parent_id, $taxonomy );
		$resolution = $this->references->resolve(
			Reference_Kind::TERM_PARENT,
			$language,
			new Reference_Candidate(
				$parent_id,
				null === $parent ? '' : $parent['language'],
				null !== $parent
			),
			null,
			Reference_Failure_Mode::REJECT
		);
		if ( Reference_Outcome::ACCEPTED === $resolution->outcome() ) {
			return true;
		}

		return new WP_Error(
			'pwmlang_term_parent_language_mismatch',
			__( 'The parent term must use the same language as the child term.', 'presswow-multilanguage' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Perform a managed, transactional, snapshot-recoverable core term update.
	 *
	 * @param array<string, mixed> $args Core term update arguments.
	 * @return array<string, int|string>|WP_Error
	 */
	public function update_term( int $term_id, string $taxonomy, array $args, string $language ): array|WP_Error {
		if ( null === $this->taxonomy_row_for_term( $term_id, $taxonomy ) ) {
			return $this->error( 'pwmlang_term_taxonomy_mismatch', __( 'The term does not belong to the requested taxonomy.', 'presswow-multilanguage' ), 400 );
		}
		if ( array_key_exists( 'parent', $args ) ) {
			$valid_parent = $this->validate_parent( (int) $args['parent'], $taxonomy, $language );
			if ( $valid_parent instanceof WP_Error ) {
				return $valid_parent;
			}
		}
		$session_depth             = count( $this->update_sessions );
		$this->managed_snapshots[] = null;
		++$this->managed_depth;
		try {
			return $this->transaction->run(
				fn(): array|WP_Error => $this->with_language(
					$language,
					static fn(): array|WP_Error => wp_update_term(
						$term_id,
						$taxonomy,
						array_merge( $args, array( 'pwmlang_language' => $language ) )
					)
				)
			);
		} catch ( Term_Update_Exception $exception ) {
			$snapshot = $this->managed_snapshot();
			if ( null !== $snapshot && ! $this->restore_or_map_failure( $snapshot ) ) {
				return $this->error( 'pwmlang_term_snapshot_restore_failed', __( 'The translated term update failed and its previous state could not be restored.', 'presswow-multilanguage' ), 500 );
			}
			return $exception->error();
		} catch ( Throwable ) {
			$snapshot = $this->managed_snapshot();
			if ( null !== $snapshot && ! $this->restore_or_map_failure( $snapshot ) ) {
				return $this->error( 'pwmlang_term_snapshot_restore_failed', __( 'The translated term update failed and its previous state could not be restored.', 'presswow-multilanguage' ), 500 );
			}
			return $this->error( 'pwmlang_term_update_failed', __( 'The translated term could not be updated.', 'presswow-multilanguage' ), 409 );
		} finally {
			--$this->managed_depth;
			$this->release_sessions_after( $session_depth );
			array_pop( $this->managed_snapshots );
		}
	}

	/** Validate and prepare implicit language scope before term insertion. */
	public function begin_request_insert( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		$this->clear_implicit_scope();
		if ( ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $term;
		}
		$args   = is_array( $args ) ? $args : array();
		$parent = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$this->set_parent( $parent );
		$language = $this->current_language();
		if ( null === $language ) {
			$language = $this->language_from_input( $args ) ?? $this->default_language( $taxonomy, $args );
			if ( null !== $language ) {
				$this->begin_implicit_scope( $language );
			}
		}
		if ( null !== $language ) {
			$valid_parent = $this->validate_parent( $parent, $taxonomy, $language );
			if ( $valid_parent instanceof WP_Error ) {
				$this->clear_implicit_scope();
				return $valid_parent;
			}
		}

		return $term;
	}

	/** Validate and lock term updates before WordPress updates core tables. */
	public function prepare_term_update( mixed $parent_id, mixed $term_id = 0, mixed $taxonomy = '', mixed $parsed_args = array(), mixed $args = array() ): mixed {
		unset( $parsed_args );
		if ( ! is_numeric( $parent_id ) || ! is_numeric( $term_id ) || ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $parent_id;
		}
		$parent_id = (int) $parent_id;
		$term_id   = (int) $term_id;
		$args      = is_array( $args ) ? $args : array();
		$row       = $this->taxonomy_row_for_term( $term_id, $taxonomy );
		if ( null === $row ) {
			$this->reject_update( $this->error( 'pwmlang_term_taxonomy_mismatch', __( 'The term does not belong to the requested taxonomy.', 'presswow-multilanguage' ), 400 ) );
		}
		$stored   = (string) $row['language'];
		$language = $this->language_from_input( $args );
		if ( null === $language && 1 === preg_match( '/^[a-z]{2}$/D', $stored ) && $this->accepts_write( $stored ) ) {
			$language = $stored;
		}
		$language = $language ?? $this->current_language();
		if ( null === $language ) {
			return $parent_id;
		}
		$valid_parent = $this->validate_parent( $parent_id, $taxonomy, $language );
		if ( $valid_parent instanceof WP_Error ) {
			$snapshot  = $this->snapshot( $term_id, $taxonomy );
			$parent_id = null === $snapshot ? 0 : (int) $snapshot['parent'];
			if ( $this->validate_parent( $parent_id, $taxonomy, $language ) instanceof WP_Error ) {
				$parent_id = 0;
			}
		}
		if ( null === $this->current_language() ) {
			$this->clear_implicit_scope();
			$this->begin_implicit_scope( $language );
		}
		$this->set_parent( $parent_id );

		$assignment_keys = $this->assignment_lock->acquire( array( Term_Assignment_Lock::term_key( $term_id ) ) );
		if ( $assignment_keys instanceof WP_Error ) {
			$this->clear_implicit_scope();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
			throw new Term_Update_Exception( $assignment_keys );
		}
		$collision = $this->acquire_collision_lock( $taxonomy, $parent_id, $language );
		if ( $collision instanceof WP_Error ) {
			$this->assignment_lock->release( $assignment_keys );
			$this->clear_implicit_scope();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
			throw new Term_Update_Exception( $collision );
		}
		$row      = $this->taxonomy_row_for_term( $term_id, $taxonomy );
		$snapshot = $this->snapshot( $term_id, $taxonomy );
		if ( null === $row || null === $snapshot ) {
			$this->release_collision_lock( $taxonomy, $parent_id, $language );
			$this->assignment_lock->release( $assignment_keys );
			$this->clear_implicit_scope();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
			throw new Term_Update_Exception( $this->error( 'pwmlang_term_taxonomy_mismatch', __( 'The term does not belong to the requested taxonomy.', 'presswow-multilanguage' ), 400 ) );
		}
		$this->update_sessions[] = array(
			'taxonomy'           => $taxonomy,
			'parent'             => $parent_id,
			'language'           => $language,
			'assignment_keys'    => $assignment_keys,
			'collision_reserved' => true,
			'snapshot'           => $snapshot,
		);
		if ( 0 < $this->managed_depth ) {
			$this->set_managed_snapshot( $snapshot );
		}

		$error = $this->authorize_group_edit( (int) $row['term_taxonomy_id'] );
		if ( $error instanceof WP_Error ) {
			$this->reject_update( $error );
		}
		$error = $this->assignments->can_change_term_language( (int) $row['term_taxonomy_id'], $language );
		if ( $error instanceof WP_Error ) {
			$this->reject_update( $error );
		}
		$raw_name = isset( $args['name'] ) && is_scalar( $args['name'] ) ? (string) $args['name'] : (string) $row['name'];
		$raw_slug = isset( $args['slug'] ) && is_scalar( $args['slug'] ) ? (string) $args['slug'] : (string) $row['slug'];
		$name     = trim( wp_unslash( $raw_name ) );
		$slug     = sanitize_title( $raw_slug );
		if ( $this->has_collision( $term_id, $taxonomy, $parent_id, $this->storage_codes( $language ), $name, $slug ) ) {
			$this->reject_update( $this->error( 'term_exists', __( 'A term with that name or slug already exists in this language.', 'presswow-multilanguage' ), 409 ) );
		}

		return $parent_id;
	}

	/** Assign language and translation group membership when a linked term is created. */
	public function term_created( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '', mixed $args = array() ): void {
		if ( ! is_numeric( $term_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$term_id              = (int) $term_id;
		$term_taxonomy_id     = (int) $term_taxonomy_id;
		$args                 = is_array( $args ) ? $args : array();
		$parent               = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$reservation_language = $this->current_language() ?? $this->language_from_input( $args );
		try {
			if ( null !== $this->before_created_initialization ) {
				( $this->before_created_initialization )();
			}
			if ( ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
				return;
			}
			$language = $this->current_language() ?? $this->language_from_input( $args ) ?? $this->default_language( $taxonomy, $args );
			if ( null === $language ) {
				return;
			}
			$row = $this->taxonomy_row( $term_taxonomy_id );
			if ( null === $row || $term_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) {
				throw new RuntimeException( 'The created term taxonomy identity does not match the lifecycle event.' );
			}
			$incomplete_term_id = $term_id;
			try {
				$incomplete_term_id = $this->split_shared_term( $term_id, $term_taxonomy_id );
				$this->with_barrier( fn(): mixed => $this->write_guarded_language( $incomplete_term_id, $language ) );
				if ( $this->translations->get_map( $term_taxonomy_id )->is_empty() ) {
					$this->translations->attach( $term_taxonomy_id, $incomplete_term_id, $taxonomy, $language );
				}
			} catch ( Throwable $exception ) {
				if ( ! $this->remove_incomplete( $incomplete_term_id, $term_taxonomy_id, $taxonomy ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
					throw new RuntimeException( 'The term initialization failed and the incomplete term could not be removed.', 0, $exception );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
				throw new RuntimeException( 'The term initialization failed; the incomplete term was removed and may be retried.', 0, $exception );
			}
		} finally {
			$this->release_insert_reservation( $taxonomy, $parent, $reservation_language );
		}
	}

	/** Synchronize stored term language when a linked term is updated. */
	public function term_edited( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '', mixed $args = array() ): void {
		if ( ! is_numeric( $term_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return;
		}
		$term_id          = (int) $term_id;
		$term_taxonomy_id = (int) $term_taxonomy_id;
		$args             = is_array( $args ) ? $args : array();
		$language         = $this->current_language() ?? $this->language_from_input( $args );
		if ( null === $language ) {
			return;
		}
		$row = $this->taxonomy_row( $term_taxonomy_id );
		if ( null === $row || $term_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) {
			throw new RuntimeException( 'The edited term taxonomy identity does not match the lifecycle event.' );
		}
		$this->translations->change_language( $term_taxonomy_id, $language );
	}

	public function finish_request_write(): void {
		if ( 0 === $this->managed_depth ) {
			$this->release_session();
		}
		$this->clear_implicit_scope();
	}

	public static function collision_lock_name( string $taxonomy, int $parent_id, string $language ): string {
		return 'pwmlang-term-' . substr( hash( 'sha256', strtolower( $taxonomy . '|' . $parent_id . '|' . $language ) ), 0, 50 );
	}

	/** @return true|WP_Error */
	public function reserve_insert( string $taxonomy, int $parent_id, string $language ): true|WP_Error {
		$locked = $this->acquire_collision_lock( $taxonomy, $parent_id, $language );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$this->insert_reservations[] = array(
			'taxonomy' => $taxonomy,
			'parent'   => $parent_id,
			'language' => $language,
		);

		return true;
	}

	public function release_insert_reservation( string $taxonomy, int $parent_id, ?string $language ): void {
		if ( null === $language ) {
			return;
		}
		for ( $index = count( $this->insert_reservations ) - 1; 0 <= $index; --$index ) {
			$scope = $this->insert_reservations[ $index ];
			if ( $taxonomy !== $scope['taxonomy'] || $parent_id !== $scope['parent'] || $language !== $scope['language'] ) {
				continue;
			}
			array_splice( $this->insert_reservations, $index, 1 );
			$this->release_collision_lock( $scope['taxonomy'], $scope['parent'], $scope['language'] );
			return;
		}
	}

	public function release_all_collision_locks(): void {
		$this->insert_reservations = array();
		foreach ( $this->held_collision_locks as $name => $count ) {
			$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
			while ( 0 < $count ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				$this->wpdb->get_var( $query );
				--$count;
			}
		}
		$this->held_collision_locks = array();
	}

	/** @return array<string, scalar>|null */
	public function snapshot( int $term_id, string $taxonomy ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT t.term_id, t.name, t.slug, t.term_group, t.language,
				tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent
			FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id
			WHERE t.term_id = %d AND tt.taxonomy = %s',
			$this->wpdb->terms,
			$this->wpdb->term_taxonomy,
			$term_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/** @param array<string, scalar> $snapshot Pre-update state. */
	public function restore( array $snapshot ): void {
		$term_id           = (int) $snapshot['term_id'];
		$term_taxonomy_id  = (int) $snapshot['term_taxonomy_id'];
		$term_restored     = $this->wpdb->update(
			$this->wpdb->terms,
			array(
				'name'       => (string) $snapshot['name'],
				'slug'       => (string) $snapshot['slug'],
				'term_group' => (int) $snapshot['term_group'],
				'language'   => (string) $snapshot['language'],
			),
			array( 'term_id' => $term_id )
		);
		$taxonomy_restored = $this->wpdb->update(
			$this->wpdb->term_taxonomy,
			array(
				'taxonomy'    => (string) $snapshot['taxonomy'],
				'description' => (string) $snapshot['description'],
				'parent'      => (int) $snapshot['parent'],
			),
			array( 'term_taxonomy_id' => $term_taxonomy_id )
		);
		if ( false === $term_restored || false === $taxonomy_restored ) {
			throw new RuntimeException( 'The term snapshot could not be restored.' );
		}
		clean_term_cache( $term_id, (string) $snapshot['taxonomy'] );
	}

	/** @return array{term_taxonomy_id: string|int, term_id: string|int, taxonomy: string}|null */
	public function taxonomy_row( int $term_taxonomy_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/** @return array{term_taxonomy_id: int, term_id: int, taxonomy: string, parent: int}|null */
	public function taxonomy_record( int $term_taxonomy_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT term_taxonomy_id, term_id, taxonomy, parent FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
			'term_id'          => (int) $row['term_id'],
			'taxonomy'         => (string) $row['taxonomy'],
			'parent'           => (int) $row['parent'],
		);
	}

	public function taxonomy_id( int $term_id, string $taxonomy ): int {
		$query = $this->wpdb->prepare(
			'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
			$this->wpdb->term_taxonomy,
			$term_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}

	/** @return array{term_taxonomy_id: string|int, term_id: string|int, taxonomy: string, name: string, slug: string, language: string}|null */
	public function taxonomy_row_for_term( int $term_id, string $taxonomy ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, t.name, t.slug, t.language
			FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id
			WHERE tt.term_id = %d AND tt.taxonomy = %s',
			$this->wpdb->term_taxonomy,
			$this->wpdb->terms,
			$term_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	public function language( int $term_id ): string {
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $this->wpdb->terms, $term_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$language = $this->wpdb->get_var( $query );

		return is_string( $language ) ? $language : '';
	}

	/** @param array<int, string> $codes */
	public function collision_term_id( int $term_id, string $taxonomy, int $parent_id, array $codes, string $name, string $slug ): int {
		$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is constructed above.
		$sql   = "SELECT t.term_id FROM %i AS t
			INNER JOIN %i AS tt ON tt.term_id = t.term_id
			WHERE tt.taxonomy = %s AND tt.parent = %d AND t.language IN ({$placeholders})
				AND t.term_id <> %d AND (LOWER(t.name) = LOWER(%s) OR t.slug = %s)
			LIMIT 1";
		$query = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only a constructed placeholder list.
			$sql,
			$this->wpdb->terms,
			$this->wpdb->term_taxonomy,
			$taxonomy,
			$parent_id,
			...array_merge( $codes, array( $term_id, $name, $slug ) )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}

	/** @param array<int, string> $codes */
	public function has_collision( int $term_id, string $taxonomy, int $parent_id, array $codes, string $name, string $slug ): bool {
		return 0 < $this->collision_term_id( $term_id, $taxonomy, $parent_id, $codes, $name, $slug );
	}

	/** @param array<int, string> $codes */
	public function has_slug_collision( int $term_id, string $taxonomy, int $parent_id, array $codes, string $slug ): bool {
		$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is constructed above.
		$sql   = "SELECT t.term_id FROM %i AS t
			INNER JOIN %i AS tt ON tt.term_id = t.term_id
			WHERE tt.taxonomy = %s AND tt.parent = %d AND t.language IN ({$placeholders})
				AND t.slug = %s AND t.term_id <> %d
			LIMIT 1";
		$query = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only a constructed placeholder list.
			$sql,
			$this->wpdb->terms,
			$this->wpdb->term_taxonomy,
			$taxonomy,
			$parent_id,
			...array_merge( $codes, array( $slug, $term_id ) )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return null !== $this->wpdb->get_var( $query );
	}

	/** @param array<int, string> $codes */
	public function language_predicate( array $codes ): string {
		$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder count matches the code list.
		return (string) $this->wpdb->prepare( "t.language IN ({$placeholders})", ...$codes );
	}

	/**
	 * Defer a semantic term event when the caller owns a transaction.
	 *
	 * @param callable(): void $callback Publication callback.
	 */
	public function publish_after_commit( string $key, callable $callback ): void {
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_semantic( $key, $callback );
			return;
		}
		$callback();
	}

	/** @return true|WP_Error */
	private function acquire_collision_lock( string $taxonomy, int $parent_id, string $language ): true|WP_Error {
		$name  = self::collision_lock_name( $taxonomy, $parent_id, $language );
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( '1' !== (string) $this->wpdb->get_var( $query ) ) {
			return new WP_Error(
				'pwmlang_term_collision_busy',
				__( 'Another term in this language scope is being changed. Please retry.', 'presswow-multilanguage' ),
				array( 'status' => 409 )
			);
		}
		$this->held_collision_locks[ $name ] = ( $this->held_collision_locks[ $name ] ?? 0 ) + 1;

		return true;
	}

	private function release_collision_lock( string $taxonomy, int $parent_id, string $language ): void {
		$name = self::collision_lock_name( $taxonomy, $parent_id, $language );
		if ( ! isset( $this->held_collision_locks[ $name ] ) ) {
			return;
		}
		$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$this->wpdb->get_var( $query );
		--$this->held_collision_locks[ $name ];
		if ( 1 > $this->held_collision_locks[ $name ] ) {
			unset( $this->held_collision_locks[ $name ] );
		}
	}

	private function write_guarded_language( int $term_id, string $language ): null {
		$this->assert_language( $language );
		$query = $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE term_id = %d', $this->wpdb->terms, $language, $term_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( false === $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'The term language could not be persisted.' );
		}
		clean_term_cache( $term_id );

		return null;
	}

	private function split_shared_term( int $term_id, int $term_taxonomy_id ): int {
		$query = $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $this->wpdb->term_taxonomy, $term_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 2 > (int) $this->wpdb->get_var( $query ) ) {
			return $term_id;
		}
		$split = _split_shared_term( $term_id, $term_taxonomy_id );

		return is_int( $split ) && 0 < $split ? $split : $term_id;
	}

	/** Compensate a failed create without invoking lifecycle callbacks. */
	private function remove_incomplete( int $term_id, int $term_taxonomy_id, string $taxonomy ): bool {
		$row = $this->taxonomy_row( $term_taxonomy_id );
		if ( null === $row || $term_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) {
			return false;
		}
		$queries = array(
			$this->wpdb->prepare( 'DELETE FROM %i WHERE term_taxonomy_id = %d', $this->wpdb->prefix . 'pwmlang_term_translations', $term_taxonomy_id ),
			$this->wpdb->prepare( 'DELETE FROM %i WHERE term_taxonomy_id = %d', $this->wpdb->term_relationships, $term_taxonomy_id ),
			$this->wpdb->prepare( 'DELETE FROM %i WHERE term_taxonomy_id = %d', $this->wpdb->term_taxonomy, $term_taxonomy_id ),
		);
		foreach ( $queries as $query ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared in the fixed query list above.
			if ( false === $this->wpdb->query( $query ) ) {
				return false;
			}
		}
		$query = $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $this->wpdb->term_taxonomy, $term_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$remaining = (int) $this->wpdb->get_var( $query );
		if ( 0 === $remaining && false === $this->wpdb->delete( $this->wpdb->terms, array( 'term_id' => $term_id ), array( '%d' ) ) ) {
			return false;
		}
		clean_term_cache( $term_id, $taxonomy );

		return true;
	}

	/** @param array<string, mixed> $args Insert arguments. */
	private function default_language( string $taxonomy, array $args ): ?string {
		$default = $this->default_code();
		if ( null === $default ) {
			return null;
		}
		/**
		 * Filters the language assigned to a newly inserted term.
		 *
		 * @param string               $language Default candidate language.
		 * @param string               $taxonomy Taxonomy name.
		 * @param array<string, mixed> $args     Core term insertion arguments.
		 */
		$language = (string) apply_filters( 'pwmlang_new_term_language', $default, $taxonomy, $args );

		return $this->accepts_write( $language ) ? $language : $default;
	}

	private function reject_update( WP_Error $error ): never {
		$this->release_session();
		$this->clear_implicit_scope();
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
		throw new Term_Update_Exception( $error );
	}

	private function release_session(): void {
		$session = array_pop( $this->update_sessions );
		if ( ! is_array( $session ) ) {
			return;
		}
		if ( $session['collision_reserved'] ) {
			$this->release_collision_lock( $session['taxonomy'], $session['parent'], $session['language'] );
		}
		$this->assignment_lock->release( $session['assignment_keys'] );
	}

	private function release_sessions_after( int $session_depth ): void {
		$active_sessions = count( $this->update_sessions );
		while ( $session_depth < $active_sessions ) {
			$this->release_session();
			--$active_sessions;
		}
	}

	/** @param array<string, scalar> $snapshot */
	private function restore_or_map_failure( array $snapshot ): bool {
		try {
			$this->restore( $snapshot );
			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @param array<string, scalar>|null $snapshot */
	private function set_managed_snapshot( ?array $snapshot ): void {
		$index = array_key_last( $this->managed_snapshots );
		if ( null !== $index ) {
			$this->managed_snapshots[ $index ] = $snapshot;
		}
	}

	/** @return array<string, scalar>|null */
	private function managed_snapshot(): ?array {
		$snapshot = end( $this->managed_snapshots );

		return is_array( $snapshot ) ? $snapshot : null;
	}

	/** @return true|WP_Error */
	private function authorize_group_edit( int $term_taxonomy_id ): true|WP_Error {
		$members = $this->translations->get_map( $term_taxonomy_id )->translations();
		if ( array() === $members ) {
			$members = array( $term_taxonomy_id );
		}
		foreach ( $members as $member_id ) {
			$row      = $this->taxonomy_row( $member_id );
			$taxonomy = null === $row ? false : get_taxonomy( (string) $row['taxonomy'] );
			if ( null === $row || ! $taxonomy instanceof WP_Taxonomy || ! current_user_can( $taxonomy->cap->edit_terms, (int) $row['term_id'] ) ) {
				return $this->error( 'pwmlang_cannot_edit_affected_term', __( 'You are not allowed to edit every affected term.', 'presswow-multilanguage' ), 403 );
			}
		}

		return true;
	}

	private function core_term_write_is_active(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Scope validity follows the active core write frame after exceptions unwind.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 32 ) as $frame ) {
			if ( in_array( $frame['function'], array( 'wp_insert_term', 'wp_update_term' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
