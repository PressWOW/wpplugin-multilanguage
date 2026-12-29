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
use PressWOW\MultiLanguage\Content\Reference\{Reference_Candidate, Reference_Failure_Mode, Reference_Kind, Reference_Outcome, Reference_Resolution_Policy};
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\{After_Commit_Publications, Named_Lock, Term_Identity_Reader, Term_Language_Reader, Transaction};
use PressWOW\MultiLanguage\Languages\{Language_Availability, Language_Catalog, Language_Mutation_Barrier};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Taxonomy;
use wpdb;

final class Term_Language_Hooks implements Hookable {

	private const CORE_WRITE_HOOKS = array( 'pre_insert_term', 'wp_update_term_parent', 'wp_insert_term_duplicate_term_check', 'wp_unique_term_slug', 'created_term', 'edited_term' );

	private After_Commit_Publications $publications;
	private Reference_Resolution_Policy $references;
	private Named_Lock $collision_locks;
	private Term_Identity_Reader $term_identities;
	private Term_Language_Reader $term_languages;
	private ?int $implicit_scope_index = null;
	private ?int $parent               = null;
	private int $barrier_depth         = 0;
	/** @var array<int, string> */
	private array $languages_stack = array();
	/** @var array<int, array<int, callable(): void>> */
	private array $explicit_cleanup_frames = array();
	/** @var array<int, array{0: string, 1: int, 2: string}> */
	private array $insert_reservations = array();
	/** @var array<int, array{0: string, 1: int, 2: string, 3: array<int, string>, 4: array<string, scalar>}> */
	private array $update_sessions = array();
	/** @var array<int, array<string, scalar>|null> */
	private array $managed_snapshots = array();

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private Language_Mutation_Barrier $barrier, private Term_Translations $translations, private Transaction $transaction, private Term_Assignment_Lock $assignment_lock, private Term_Assignment_Coordinator $assignments, private wpdb $wpdb, ?After_Commit_Publications $publications = null, ?Reference_Resolution_Policy $references = null, private ?Closure $before_created_initialization = null ) {
		$this->publications    = $publications ?? new After_Commit_Publications( $wpdb, $transaction );
		$this->references      = $references ?? new Reference_Resolution_Policy( array( $this->availability, 'canonical_code' ), array( $this->availability, 'is_registered_storage_readable' ) );
		$this->collision_locks = new Named_Lock( $wpdb, 5 );
		$this->term_identities = new Term_Identity_Reader( $wpdb );
		$this->term_languages  = new Term_Language_Reader( $wpdb );
	}

	public function register_hooks(): void {
		add_filter( 'pre_insert_term', array( $this, 'begin_request_insert' ), PHP_INT_MIN, 3 );
		add_filter( 'wp_update_term_parent', array( $this, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		add_action( 'created_term', array( $this, 'term_created' ), 1, 4 );
		add_action( 'edited_term', array( $this, 'term_edited' ), 1, 4 );
		add_action( 'created_term', array( $this, 'finish_request_write' ), PHP_INT_MAX, 3 );
		add_action( 'edited_term', array( $this, 'finish_request_write' ), PHP_INT_MAX, 3 );
		add_action( 'shutdown', array( $this, 'finish_request_write' ), PHP_INT_MAX, 0 );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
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
		if ( ! $this->accepts_write( $language ) ) {
			throw new DomainException( 'The requested term language is unavailable.' );
		}
		$this->languages_stack[]         = $language;
		$this->explicit_cleanup_frames[] = array();
		try {
			return $operation();
		} finally {
			try {
				array_map( static fn( callable $cb ) => $cb(), array_reverse( array_pop( $this->explicit_cleanup_frames ) ) );
			} finally {
				array_pop( $this->languages_stack );
			}
		}
	}

	public function cleanup_after_explicit_write( callable $cleanup ): void {
		$index = array_key_last( $this->explicit_cleanup_frames );
		if ( null !== $index ) {
			$this->explicit_cleanup_frames[ $index ][] = $cleanup;
		}
	}

	public function current_language(): ?string {
		return $this->active_write_scope()[0] ?? null;
	}

	public function current_parent(): ?int {
		$this->active_write_scope();
		return $this->parent;
	}

	/** @return array{0: string, 1: int|null}|null */
	public function active_write_scope(): ?array {
		$last = array_key_last( $this->languages_stack );
		if ( null === $last ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Scope validity follows active core write frame after exceptions unwind.
		if ( $last === $this->implicit_scope_index && ! array_any( self::CORE_WRITE_HOOKS, static fn( string $hook ): bool => doing_filter( $hook ) ) && ! array_any( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 ), static fn( array $frame ): bool => in_array( $frame['function'], array( 'wp_insert_term', 'wp_update_term' ), true ) ) ) {
			$this->clear_implicit_scope();
			return null;
		}
		return array( $this->languages_stack[ $last ], $this->parent );
	}

	public function clear_implicit_scope(): void {
		$this->parent = null;
		if ( null !== $this->implicit_scope_index ) {
			array_splice( $this->languages_stack, $this->implicit_scope_index, 1 );
			$this->implicit_scope_index = null;
		}
	}

	public function accepts_write( string $language ): bool {
		try {
			return 1 === preg_match( '/^[a-z]{2}$/D', $language ) && null !== $this->languages->get( $language ) && $this->availability->accepts_content_writes( $language );
		} catch ( DomainException ) {
			return false;
		}
	}

	public function codes_match( string $first, string $second ): bool {
		return $this->availability->codes_match( $first, $second );
	}

	public function term_matches_language( int $term_id, string $language ): bool {
		$existing = $this->term_languages->language( $term_id );
		return '' !== $existing && $this->availability->codes_match( $language, $existing );
	}

	public function language( int $term_id ): string {
		return $this->term_languages->language( $term_id );
	}

	public function canonical_language( int $term_id ): string {
		$language = $this->term_languages->language( $term_id );
		return '' === $language ? '' : $this->availability->canonical_code( $language );
	}

	public function taxonomy_id( int $term_id, string $taxonomy ): int {
		return $this->term_identities->taxonomy_id( $term_id, $taxonomy );
	}

	/** @return array{0: int, 1: string}|null */
	public function taxonomy_record( int $term_taxonomy_id ): ?array {
		return $this->taxonomy_records( array( $term_taxonomy_id ) )[ $term_taxonomy_id ] ?? null;
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids
	 * @return array<int, array{0: int, 1: string}>
	 */
	public function taxonomy_records( array $term_taxonomy_ids ): array {
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $term_taxonomy_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		$records = array();
		if ( array() !== $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded integer ID placeholders.
			foreach ( $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->wpdb->term_taxonomy, ...$ids ), ARRAY_A ) as $row ) {
				$records[ (int) $row['term_taxonomy_id'] ] = array( (int) $row['term_id'], (string) $row['taxonomy'] );
			}
		}
		return $records;
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids
	 * @return true|WP_Error
	 */
	public function authorize_term_edits( array $term_taxonomy_ids ): true|WP_Error {
		$ids     = array_values( array_unique( array_map( 'intval', $term_taxonomy_ids ) ) );
		$records = $this->taxonomy_records( $ids );
		foreach ( $ids as $tt_id ) {
			$row = $records[ $tt_id ] ?? null;
			$tax = null === $row ? false : get_taxonomy( $row[1] );
			if ( null === $row || ! $tax instanceof WP_Taxonomy || ! current_user_can( $tax->cap->edit_terms, $row[0] ) ) {
				return $this->error( 'pwmlang_cannot_edit_affected_term', __( 'You are not allowed to edit every affected term.', 'presswow-multilanguage' ), 403 );
			}
		}
		return true;
	}

	/** @param array<int, mixed> $args */
	public function publish_action( string $hook, array $args, ?string $defer_key = null ): void {
		$this->publications->publish_action( $hook, $args, $defer_key );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, int|string>|WP_Error
	 */
	public function update_term( int $term_id, string $taxonomy, array $args, string $language ): array|WP_Error {
		$pre = 0 === $this->term_identities->taxonomy_id( $term_id, $taxonomy )
		? $this->error( 'pwmlang_term_taxonomy_mismatch', __( 'The term does not belong to the requested taxonomy.', 'presswow-multilanguage' ), 400 )
		: ( array_key_exists( 'parent', $args ) ? $this->validate_parent( (int) $args['parent'], $taxonomy, $language ) : true );
		if ( $pre instanceof WP_Error ) {
			return $pre;
		}
		$session_depth             = count( $this->update_sessions );
		$this->managed_snapshots[] = null;
		try {
			return $this->transaction->run( fn(): array|WP_Error => $this->with_language( $language, static fn(): array|WP_Error => wp_update_term( $term_id, $taxonomy, array_merge( $args, array( 'pwmlang_language' => $language ) ) ) ) );
		} catch ( Throwable $exception ) {
			$snap = end( $this->managed_snapshots );
			if ( is_array( $snap ) ) {
				try {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
					$ok = false !== $this->wpdb->query( $this->wpdb->prepare( 'UPDATE %i SET name = %s, slug = %s, term_group = %d, language = %s WHERE term_id = %d', $this->wpdb->terms, (string) $snap['name'], (string) $snap['slug'], (int) $snap['term_group'], (string) $snap['language'], (int) $snap['term_id'] ) )
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
					&& false !== $this->wpdb->query( $this->wpdb->prepare( 'UPDATE %i SET taxonomy = %s, description = %s, parent = %d WHERE term_taxonomy_id = %d', $this->wpdb->term_taxonomy, (string) $snap['taxonomy'], (string) $snap['description'], (int) $snap['parent'], (int) $snap['term_taxonomy_id'] ) );
				} catch ( Throwable ) {
					$ok = false;
				}
				if ( ! $ok ) {
					return $this->error( 'pwmlang_term_snapshot_restore_failed', __( 'The translated term update failed and its previous state could not be restored.', 'presswow-multilanguage' ), 500 );
				}
				clean_term_cache( (int) $snap['term_id'], (string) $snap['taxonomy'] );
			}
			return $exception instanceof Term_Update_Exception ? $exception->error() : $this->error( 'pwmlang_term_update_failed', __( 'The translated term could not be updated.', 'presswow-multilanguage' ), 409 );
		} finally {
			array_pop( $this->managed_snapshots );
			for ( $i = count( $this->update_sessions ); $i > $session_depth; --$i ) {
				$this->release_session();
			}
		}
	}

	public function begin_request_insert( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		$this->clear_implicit_scope();
		if ( ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $term;
		}
		$args         = is_array( $args ) ? $args : array();
		$this->parent = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$language     = $this->current_language() ?? $this->language_from_input( $args ) ?? $this->default_language( $taxonomy, $args );
		if ( null === $language ) {
			return $term;
		}
		$this->begin_implicit_scope( $language );
		$valid = $this->validate_parent( $this->parent, $taxonomy, $language );
		if ( $valid instanceof WP_Error ) {
			$this->clear_implicit_scope();
			return $valid;
		}
		return $term;
	}

	public function prepare_term_update( mixed $parent_id, mixed $term_id = 0, mixed $taxonomy = '', mixed $parsed_args = array(), mixed $args = array() ): mixed {
		unset( $parsed_args );
		if ( ! is_numeric( $parent_id ) || ! is_numeric( $term_id ) || ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $parent_id;
		}
		$parent_id = (int) $parent_id;
		$term_id   = (int) $term_id;
		$args      = is_array( $args ) ? $args : array();
		$mismatch  = $this->error( 'pwmlang_term_taxonomy_mismatch', __( 'The term does not belong to the requested taxonomy.', 'presswow-multilanguage' ), 400 );
		$snapshot  = $this->snapshot( $term_id, $taxonomy ) ?? $this->reject_update( $mismatch, false );
		$language  = $this->language_from_input( $args ) ?? ( $this->accepts_write( (string) $snapshot['language'] ) ? (string) $snapshot['language'] : null ) ?? $this->current_language();
		if ( null === $language ) {
			return $parent_id;
		}
		if ( $this->validate_parent( $parent_id, $taxonomy, $language ) instanceof WP_Error ) {
			$parent_id = $this->validate_parent( (int) $snapshot['parent'], $taxonomy, $language ) instanceof WP_Error ? 0 : (int) $snapshot['parent'];
		}
		$this->begin_implicit_scope( $language );
		$this->parent = $parent_id;
		$keys         = $this->assignment_lock->acquire( array( Term_Assignment_Lock::term_key( $term_id ) ) );
		if ( $keys instanceof WP_Error ) {
			$this->reject_update( $keys, false );
		}
		$collision = $this->acquire_collision_lock( $taxonomy, $parent_id, $language );
		if ( $collision instanceof WP_Error ) {
			$this->assignment_lock->release( $keys );
			$this->reject_update( $collision, false );
		}
		$snapshot                = $this->snapshot( $term_id, $taxonomy );
		$this->update_sessions[] = array( $taxonomy, $parent_id, $language, $keys, $snapshot ?? array() );
		$snapshot                = $snapshot ?? $this->reject_update( $mismatch );
		if ( array() !== $this->managed_snapshots && null === $this->managed_snapshots[ array_key_last( $this->managed_snapshots ) ] ) {
			$this->managed_snapshots[ array_key_last( $this->managed_snapshots ) ] = $snapshot;
		}
		$tt_id   = (int) $snapshot['term_taxonomy_id'];
		$members = $this->translations->get_map( $tt_id )->translations();
		$error   = $this->authorize_term_edits( array() === $members ? array( $tt_id ) : array_values( $members ) );
		$error   = ! $error instanceof WP_Error && (string) $snapshot['language'] !== $language ? $this->assignments->can_change_term_language( $tt_id, $language ) : $error;
		$error   = ! $error instanceof WP_Error && 0 < $this->collision_term_id( $term_id, $taxonomy, $parent_id, $language, sanitize_title( isset( $args['slug'] ) && is_scalar( $args['slug'] ) ? (string) $args['slug'] : (string) $snapshot['slug'] ), trim( wp_unslash( isset( $args['name'] ) && is_scalar( $args['name'] ) ? (string) $args['name'] : (string) $snapshot['name'] ) ) )
		? $this->error( 'term_exists', __( 'A term with that name or slug already exists in this language.', 'presswow-multilanguage' ), 409 )
		: $error;
		return $error instanceof WP_Error ? $this->reject_update( $error ) : $parent_id;
	}

	public function term_created( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '', mixed $args = array() ): void {
		if ( ! is_numeric( $term_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) ) {
			return;
		}
		$term_id              = (int) $term_id;
		$tt_id                = (int) $term_taxonomy_id;
		$args                 = is_array( $args ) ? $args : array();
		$parent               = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$reservation_language = $this->current_language() ?? $this->language_from_input( $args );
		try {
			if ( null !== $this->before_created_initialization ) {
				( $this->before_created_initialization )();
			}
			$language = $this->types->is_linked_taxonomy( $taxonomy ) ? ( $this->current_language() ?? $this->language_from_input( $args ) ?? $this->default_language( $taxonomy, $args ) ) : null;
			if ( null === $language ) {
				return;
			}
			if ( array( $term_id, $taxonomy ) !== $this->taxonomy_record( $tt_id ) ) {
				throw new RuntimeException( 'The created term taxonomy identity does not match the lifecycle event.' );
			}
			try {
				$this->with_language(
					$language,
					function () use ( $term_id, $language ): void {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
						if ( false === $this->wpdb->query( $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE term_id = %d', $this->wpdb->terms, $language, $term_id ) ) ) {
							throw new RuntimeException( 'The term language could not be persisted.' );
						}
						clean_term_cache( $term_id );
					}
				);
				if ( $this->translations->get_map( $tt_id )->is_empty() ) {
					$this->translations->attach( $tt_id, $term_id, $taxonomy, $language );
				}
			} catch ( Throwable $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
				throw new RuntimeException( $this->remove_incomplete( $term_id, $tt_id, $taxonomy ) ? 'The term initialization failed; the incomplete term was removed and may be retried.' : 'The term initialization failed and the incomplete term could not be removed.', 0, $exception );
			}
		} finally {
			$this->release_insert_reservation( $taxonomy, $parent, $reservation_language );
			if ( array() === $this->update_sessions ) {
				$this->clear_implicit_scope();
			}
		}
	}

	public function term_edited( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '', mixed $args = array() ): void {
		if ( ! is_numeric( $term_id ) || ! is_numeric( $term_taxonomy_id ) || ! is_string( $taxonomy ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return;
		}
		$term_id  = (int) $term_id;
		$tt_id    = (int) $term_taxonomy_id;
		$session  = array() === $this->update_sessions ? null : $this->update_sessions[ array_key_last( $this->update_sessions ) ];
		$language = $this->language_from_input( is_array( $args ) ? $args : array() ) ?? ( null !== $session && $taxonomy === $session[0] && (int) ( $session[4]['term_id'] ?? 0 ) === $term_id ? $session[2] : null ) ?? $this->current_language();
		if ( null === $language ) {
			return;
		}
		if ( array( $term_id, $taxonomy ) !== $this->taxonomy_record( $tt_id ) ) {
			throw new RuntimeException( 'The edited term taxonomy identity does not match the lifecycle event.' );
		}
		if ( $this->term_languages->language( $term_id ) !== $language ) {
			$this->translations->change_language( $tt_id, $language );
		}
	}

	public function finish_request_write( mixed $term_id = 0, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		unset( $term_taxonomy_id );
		if ( is_string( $taxonomy ) && '' !== $taxonomy ) {
			if ( ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
				return;
			}
			if ( array() === $this->managed_snapshots && 'edited_term' === current_action() ) {
				$session = array() === $this->update_sessions ? null : $this->update_sessions[ array_key_last( $this->update_sessions ) ];
				if ( is_array( $session ) && $session[0] === $taxonomy && ( ! is_numeric( $term_id ) || 0 === (int) $term_id || (int) ( $session[4]['term_id'] ?? 0 ) === (int) $term_id ) ) {
					$this->release_session();
				}
			}
			if ( array() === $this->update_sessions ) {
				$this->clear_implicit_scope();
			}
			return;
		}
		if ( array() === $this->managed_snapshots ) {
			while ( array() !== $this->update_sessions ) {
				$this->release_session();
			}
		}
		$this->clear_implicit_scope();
	}

	public static function collision_lock_name( string $taxonomy, int $parent_id, string $language ): string {
		return 'pwmlang-term-' . substr( hash( 'sha256', strtolower( $taxonomy . '|' . $parent_id . '|' . $language ) ), 0, 50 );
	}

	/** @return true|WP_Error */
	public function reserve_insert( string $taxonomy, int $parent_id, string $language ): true|WP_Error {
		$locked = $this->acquire_collision_lock( $taxonomy, $parent_id, $language );
		if ( ! $locked instanceof WP_Error ) {
			$this->insert_reservations[] = array( $taxonomy, $parent_id, $language );
		}
		return $locked;
	}

	public function release_insert_reservation( string $taxonomy, int $parent_id, ?string $language ): void {
		for ( $i = null === $language ? -1 : count( $this->insert_reservations ) - 1; 0 <= $i; --$i ) {
			if ( array( $taxonomy, $parent_id, $language ) === $this->insert_reservations[ $i ] ) {
				array_splice( $this->insert_reservations, $i, 1 );
				$this->collision_locks->release( self::collision_lock_name( $taxonomy, $parent_id, $language ) );
				return;
			}
		}
	}

	public function release_all_collision_locks(): void {
		$this->collision_locks->release_all();
		$this->insert_reservations = array();
	}

	public function collision_term_id( int $term_id, string $taxonomy, int $parent_id, string $language, string $slug, ?string $name = null ): int {
		$codes = $this->availability->storage_codes( $language );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded storage-code placeholders and fixed match predicate.
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND tt.parent = %d AND t.language IN (' . implode( ', ', array_fill( 0, count( $codes ), '%s' ) ) . ') AND t.term_id <> %d AND ' . ( null === $name ? 't.slug = %s' : '(LOWER(t.name) = LOWER(%s) OR t.slug = %s)' ) . ' LIMIT 1', $this->wpdb->terms, $this->wpdb->term_taxonomy, $taxonomy, $parent_id, ...array_merge( $codes, null === $name ? array( $term_id, $slug ) : array( $term_id, $name, $slug ) ) ) );
	}

	public function language_predicate( string $language ): string {
		$codes = $this->availability->storage_codes( $language );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Bounded storage-code placeholders.
		return (string) $this->wpdb->prepare( 't.language IN (' . implode( ', ', array_fill( 0, count( $codes ), '%s' ) ) . ')', ...$codes );
	}

	private function begin_implicit_scope( string $language ): void {
		if ( null === $this->current_language() ) {
			$this->accepts_write( $language ) || throw new DomainException( 'The requested term language is unavailable.' );
			$this->implicit_scope_index = count( $this->languages_stack );
			$this->languages_stack[]    = $language;
		}
	}

	/** @param array<string, mixed> $args */
	private function language_from_input( array $args ): ?string {
		return is_string( $args['pwmlang_language'] ?? null ) && $this->accepts_write( $args['pwmlang_language'] ) ? $args['pwmlang_language'] : null;
	}

	private function validate_parent( int $parent_id, string $taxonomy, string $language ): true|WP_Error {
		if ( 1 > $parent_id || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return true;
		}
		$exists = 0 < $this->term_identities->taxonomy_id( $parent_id, $taxonomy );
		return Reference_Outcome::ACCEPTED === $this->references->resolve( Reference_Kind::TERM_PARENT, $language, new Reference_Candidate( $parent_id, $exists ? $this->term_languages->language( $parent_id ) : '', $exists ), null, Reference_Failure_Mode::REJECT )->outcome() ? true : $this->error( 'pwmlang_term_parent_language_mismatch', __( 'The parent term must use the same language as the child term.', 'presswow-multilanguage' ), 400 );
	}

	private function acquire_collision_lock( string $taxonomy, int $parent_id, string $language ): true|WP_Error {
		return $this->collision_locks->acquire( self::collision_lock_name( $taxonomy, $parent_id, $language ) ) ? true : $this->error( 'pwmlang_term_collision_busy', __( 'Another term in this language scope is being changed. Please retry.', 'presswow-multilanguage' ), 409 );
	}

	/** @return array<string, scalar>|null */
	private function snapshot( int $term_id, string $taxonomy ): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT t.term_id, t.name, t.slug, t.term_group, t.language, tt.term_taxonomy_id, tt.taxonomy, tt.description, tt.parent FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE t.term_id = %d AND tt.taxonomy = %s', $this->wpdb->terms, $this->wpdb->term_taxonomy, $term_id, $taxonomy ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	private function remove_incomplete( int $term_id, int $tt_id, string $taxonomy ): bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		$failed = array( $term_id, $taxonomy ) !== $this->taxonomy_record( $tt_id ) || array_any( array( $this->wpdb->prefix . 'pwmlang_term_translations', $this->wpdb->term_relationships, $this->wpdb->term_taxonomy ), fn( string $t ): bool => false === $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE term_taxonomy_id = %d', $t, $tt_id ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		if ( $failed || ( 0 === (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $this->wpdb->term_taxonomy, $term_id ) ) && false === $this->wpdb->delete( $this->wpdb->terms, array( 'term_id' => $term_id ), array( '%d' ) ) ) ) {
			return false;
		}
		clean_term_cache( $term_id, $taxonomy );
		return true;
	}

	/** @param array<string, mixed> $args */
	private function default_language( string $taxonomy, array $args ): ?string {
		$default  = $this->languages->default()?->code;
		$language = null === $default ? null : (string) apply_filters( 'pwmlang_new_term_language', $default, $taxonomy, $args );
		return null !== $language && $this->accepts_write( $language ) ? $language : $default;
	}

	private function reject_update( WP_Error $error, bool $release_session = true ): never {
		if ( $release_session ) {
			$this->release_session();
		}
		$this->clear_implicit_scope();
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception transport.
		throw new Term_Update_Exception( $error );
	}

	private function release_session(): void {
		$session = array_pop( $this->update_sessions );
		if ( is_array( $session ) ) {
			$this->collision_locks->release( self::collision_lock_name( $session[0], $session[1], $session[2] ) );
			$this->assignment_lock->release( $session[3] );
		}
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
