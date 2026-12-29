<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use Closure;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use RuntimeException;
use Throwable;
use WP_Error;
use wpdb;

/** @phpstan-type Snapshot array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>} */
final class Post_Taxonomy_Assignment_Adapter implements Reservable_Adapter {

	private static int $savepoint_sequence = 0;
	private ?Closure $batch_mapper;
	/** @var array<string, Snapshot> */
	private array $snapshots = array();
	/** @var array<int, string> */
	private array $held_locks = array();
	private ?Transaction $transaction;
	/** @var array<int, string> */
	private array $tables;
	private Term_Assignment_Lock $assignment_lock;
	private Term_Identity_Reader $identities;
	/** @var array<int, string>|null */
	private ?array $reserved_keys = null;
	/** @var array<int, int> */
	private array $planned_term_ids = array();
	/** @param callable(array<string, array<int, int>>, string): array<string, array<int, int>>|null $batch_mapper */
	public function __construct( private wpdb $wpdb, private string $taxonomy, private bool $map_translations, ?callable $batch_mapper = null, ?Transaction $transaction = null, ?Term_Assignment_Lock $assignment_lock = null, ?Term_Identity_Reader $term_identities = null ) {
		$this->batch_mapper    = null === $batch_mapper ? null : $batch_mapper( ... );
		$p                     = get_object_vars( $wpdb );
		$this->tables          = array( is_string( $p['term_relationships'] ?? null ) ? $p['term_relationships'] : ( is_string( $p['prefix'] ?? null ) ? $p['prefix'] : 'wp_' ) . 'term_relationships', is_string( $p['term_taxonomy'] ?? null ) ? $p['term_taxonomy'] : ( is_string( $p['prefix'] ?? null ) ? $p['prefix'] : 'wp_' ) . 'term_taxonomy' );
		$this->transaction     = null === $transaction ? null : $transaction->with_tables( $this->tables );
		$this->assignment_lock = $assignment_lock ?? new Term_Assignment_Lock( $wpdb );
		$this->identities      = $term_identities ?? new Term_Identity_Reader( $wpdb );
	}
	/** @return array<int, int> */
	public function read( int $object_id ): array {
		$query = $this->wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $object_id, $this->taxonomy );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$term_ids = $this->wpdb->get_col( $query );
		return '' !== $this->wpdb->last_error ? throw new RuntimeException( 'The registered taxonomy assignment could not be read.' ) : array_map( 'intval', $term_ids );
	}
	public function write( int $object_id, mixed $value ): void {
		$term_ids         = is_array( $value ) ? array_map( 'intval', $value ) : throw new RuntimeException( 'The registered taxonomy assignment is invalid.' );
		$previous         = $this->snapshots;
		$this->snapshots  = array();
		$this->held_locks = null === $this->reserved_keys ? array() : $this->held_locks;
		$observe          = function ( mixed $id, mixed $tt_ids = array(), mixed $tax = '' ): void {
			if ( is_numeric( $id ) && is_string( $tax ) && ( is_numeric( $tt_ids ) || is_array( $tt_ids ) ) ) {
				$this->snapshots[ (int) $id . ':' . strtolower( $tax ) ] ??= $this->read_snapshot( (int) $id, $tax );
				$this->acquire( $this->lock_keys( (int) $id, $tax, tt_ids: is_array( $tt_ids ) ? array_map( 'intval', $tt_ids ) : array( (int) $tt_ids ) ) );
			}
		};
		try {
			$key = $object_id . ':' . strtolower( $this->taxonomy );
			$this->acquire( $this->lock_keys( $object_id, $this->taxonomy, $term_ids ) );
			$this->snapshots[ $key ] = $this->read_snapshot( $object_id, $this->taxonomy );
			$this->acquire( $this->lock_keys( $object_id, $this->taxonomy, tt_ids: array_column( $this->snapshots[ $key ]['rows'], 'term_taxonomy_id' ) ) );
			add_action( 'add_term_relationship', $observe, PHP_INT_MIN, 3 );
			add_action( 'delete_term_relationships', $observe, PHP_INT_MIN, 3 );
			$mutation = fn(): null => wp_set_object_terms( $object_id, $term_ids, $this->taxonomy, false ) instanceof WP_Error ? throw new RuntimeException( 'The registered taxonomy assignment could not be written.' ) : null;
			if ( null !== $this->reserved_keys ) {
				$mutation();
			} else {
				( $this->transaction ?? new Transaction( $this->wpdb, $this->tables ) )->run_with_savepoint( 'pwmlang_sync_terms_' . ( ++self::$savepoint_sequence ), $mutation, fn(): null => $this->clean_caches( $this->snapshots ), fn(): null => $this->restore_snapshots( true ) );
			}
		} finally {
			remove_action( 'add_term_relationship', $observe, PHP_INT_MIN );
			remove_action( 'delete_term_relationships', $observe, PHP_INT_MIN );
			$this->end_scope( $previous );
		}
	}
	/** @return Snapshot */
	public function snapshot( int $object_id ): array {
		return $this->read_snapshot( $object_id, $this->taxonomy );
	}
	/** @return array{snapshot: Snapshot, keys: array<int, string>} */
	public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
		if ( ! is_array( $planned_value ) || null !== $this->reserved_keys ) {
			throw new RuntimeException( ! is_array( $planned_value ) ? 'The planned registered taxonomy assignment is invalid.' : 'The registered taxonomy assignment already has an active target reservation.' );
		}
		$this->planned_term_ids = array_values( array_unique( array_map( 'intval', $planned_value ) ) );
		$snapshot               = $this->read_snapshot( $object_id, $this->taxonomy );
		$keys                   = $this->lock_keys( $object_id, $this->taxonomy, $this->planned_term_ids, array_column( $snapshot['rows'], 'term_taxonomy_id' ) );
		return compact( 'snapshot', 'keys' );
	}
	/** @param array<int, string> $reserved_keys */
	public function activate_snapshot_reservation( int $object_id, array $reserved_keys ): void {
		if ( null !== $this->reserved_keys || ! in_array( Term_Assignment_Lock::post_key( $object_id, $this->taxonomy ), $reserved_keys, true ) ) {
			throw new RuntimeException( null !== $this->reserved_keys ? 'The registered taxonomy assignment already has an active target reservation.' : 'The registered taxonomy assignment is outside the target reservation.' );
		}
		$this->held_locks    = array();
		$this->reserved_keys = array_values( array_unique( array_map( 'strval', $reserved_keys ) ) );
	}
	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return is_array( $snapshot ) && $snapshot === $this->snapshot( $object_id );
	}
	public function restore( int $object_id, mixed $snapshot ): void {
		$validated        = $this->assert_snapshot( $object_id, $snapshot );
		$previous         = $this->snapshots;
		$this->snapshots  = array( $object_id . ':' . strtolower( $this->taxonomy ) => $validated );
		$this->held_locks = null === $this->reserved_keys ? array() : $this->held_locks;
		try {
			$this->acquire( array( Term_Assignment_Lock::post_key( $object_id, $this->taxonomy ) ) );
			$this->acquire( $this->lock_keys( $object_id, $this->taxonomy, tt_ids: array_merge( array_column( $this->read_snapshot( $object_id, $this->taxonomy )['rows'], 'term_taxonomy_id' ), array_column( $validated['rows'], 'term_taxonomy_id' ) ) ) );
			$this->restore_snapshots( false );
		} finally {
			$this->end_scope( $previous );
		}
	}
	public function release_snapshot( int $object_id, mixed $snapshot ): void {
		unset( $object_id, $snapshot );
		$this->held_locks       = array();
		$this->reserved_keys    = null;
		$this->planned_term_ids = array();
	}
	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		$this->clean_caches( array( $this->assert_snapshot( $object_id, $snapshot ) ), true );
	}
	/** @return array<int, int> */
	public function map( mixed $value, string $target_language ): array {
		$ids = is_array( $value ) ? array_values( array_filter( array_map( 'intval', $value ) ) ) : array();
		if ( array() === $ids || ! $this->map_translations || null === $this->batch_mapper ) {
			return $ids;
		}
		$mapped = ( $this->batch_mapper )( array( $this->taxonomy => $ids ), $target_language );
		return is_array( $mapped ) && is_array( $mapped[ $this->taxonomy ] ?? null ) ? array_values( array_map( 'intval', $mapped[ $this->taxonomy ] ) ) : array();
	}
	/** @param array<string, Snapshot> $previous */
	private function end_scope( array $previous ): void {
		$this->snapshots = $previous;
		if ( null === $this->reserved_keys ) {
			$this->assignment_lock->release( $this->held_locks );
			$this->held_locks = array();
		}
	}
	/** @return Snapshot */
	private function read_snapshot( int $object_id, string $taxonomy ): array {
		$query = $this->wpdb->prepare( 'SELECT tr.term_taxonomy_id, tr.term_order FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tr.term_taxonomy_id', $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $object_id, $taxonomy );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$raw = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $raw ) || '' !== $this->wpdb->last_error ) {
			throw new RuntimeException( 'The registered taxonomy assignment snapshot could not be read.' );
		}
		$rows = array();
		foreach ( $raw as $r ) {
			$term_taxonomy_id = (int) $r['term_taxonomy_id'];
			$term_order       = (int) $r['term_order'];
			$rows[]           = compact( 'term_taxonomy_id', 'term_order' );
		}
		return compact( 'object_id', 'taxonomy', 'rows' );
	}
	/**
	 * @param array<int, int> $term_ids
	 * @param array<int, int> $tt_ids
	 * @return array<int, string>
	 */
	private function lock_keys( int $object_id, string $taxonomy, array $term_ids = array(), array $tt_ids = array() ): array {
		$term_ids = array() !== $tt_ids ? array_merge( $term_ids, array_values( $this->identities->term_ids( $tt_ids, $taxonomy ) ) ) : $term_ids;
		return array_values( array_unique( array_filter( array_merge( array( Term_Assignment_Lock::post_key( $object_id, $taxonomy ) ), array_map( static fn( int $id ): string => Term_Assignment_Lock::term_key( $id ), $term_ids ) ) ) ) );
	}
	/** @param array<int, string> $keys */
	private function acquire( array $keys ): void {
		$keys = array_values( array_diff( $keys, $this->held_locks ) );
		if ( array() !== $keys && null !== $this->reserved_keys ) {
			if ( array() !== array_diff( $keys, $this->reserved_keys ) ) {
				throw new RuntimeException( 'A nested taxonomy assignment attempted to leave the active synchronization scope.' );
			}
		} elseif ( array() !== $keys ) {
			$locked           = $this->assignment_lock->acquire( $keys );
			$this->held_locks = $locked instanceof WP_Error ? throw new RuntimeException( 'The registered taxonomy assignment could not acquire its mutation locks.' ) : array_values( array_unique( array_merge( $this->held_locks, $locked ) ) );
		}
	}
	private function restore_snapshots( bool $wrap_error ): null {
		try {
			foreach ( array_reverse( $this->snapshots ) as $s ) {
				$current = array_column( $this->read_snapshot( $s['object_id'], $s['taxonomy'] )['rows'], 'term_taxonomy_id' );
				$query   = $this->wpdb->prepare( 'DELETE tr FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $s['object_id'], $s['taxonomy'] );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				if ( false === $this->wpdb->query( $query ) || ! array_all( $s['rows'], fn( array $r ): bool => false !== $this->wpdb->insert( $this->wpdb->term_relationships, array( 'object_id' => $s['object_id'] ) + $r, array( '%d', '%d', '%d' ) ) ) ) {
					throw new RuntimeException( 'Previous taxonomy assignments could not be restored.' );
				}
				$affected = array_values( array_unique( array_merge( $current, array_column( $s['rows'], 'term_taxonomy_id' ) ) ) );
				if ( array() !== $affected ) {
					wp_update_term_count_now( $affected, $s['taxonomy'] );
				}
			}
			return $this->clean_caches( $this->snapshots );
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal recovery failure preserved.
			throw $wrap_error ? new RuntimeException( 'The registered taxonomy assignment failed and its previous state could not be restored.', 0, $error ) : $error;
		}
	}
	/** @param array<array-key, Snapshot> $snapshots */
	private function clean_caches( array $snapshots, bool $include_planned = false ): null {
		$extra = $include_planned ? array_filter( array_map( 'absint', $this->planned_term_ids ) ) : array();
		foreach ( $snapshots as $s ) {
			wp_cache_delete( $s['object_id'], $s['taxonomy'] . '_relationships' );
			$term_ids = array_values( array_unique( array_merge( array_values( $this->identities->term_ids( array_column( $s['rows'], 'term_taxonomy_id' ), $s['taxonomy'] ) ), $extra ) ) );
			if ( array() !== $term_ids ) {
				clean_term_cache( $term_ids, $s['taxonomy'] );
			}
		}
		wp_cache_set_terms_last_changed();
		return null;
	}
	/** @return Snapshot */
	private function assert_snapshot( int $object_id, mixed $snapshot ): array {
		return is_array( $snapshot ) && (int) ( $snapshot['object_id'] ?? 0 ) === $object_id && (string) ( $snapshot['taxonomy'] ?? '' ) === $this->taxonomy && is_array( $snapshot['rows'] ?? null ) ? $snapshot : throw new RuntimeException( 'The registered taxonomy assignment snapshot is invalid.' );
	}
}
