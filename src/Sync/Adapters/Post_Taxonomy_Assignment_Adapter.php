<?php
/**
 * One registered post-taxonomy assignment field.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use Closure;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use RuntimeException;
use Throwable;
use WP_Error;
use wpdb;

/** Keeps one consumer taxonomy isolated and atomically recoverable across nested WordPress writes. */
final class Post_Taxonomy_Assignment_Adapter {

	private static int $savepoint_sequence = 0;

	private ?Closure $batch_mapper;

	/**
	 * @var array<string, array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>}>
	 */
	private array $snapshots = array();

	/** @var array<int, string> */
	private array $held_locks = array();

	private ?Transaction $transaction;

	/** @var array<int, string> */
	private array $tables;

	private Term_Assignment_Lock $assignment_lock;

	private bool $reservation_active = false;

	/** @var array<int, string> */
	private array $reserved_keys = array();

	/** @var array<int, int> */
	private array $planned_term_ids = array();

	/** @param callable(array<string, array<int, int>>, string): array<string, array<int, int>>|null $batch_mapper */
	public function __construct(
		private wpdb $wpdb,
		private string $taxonomy,
		private bool $map_translations,
		?callable $batch_mapper = null,
		?Transaction $transaction = null,
		?Term_Assignment_Lock $assignment_lock = null
	) {
		$this->batch_mapper    = null === $batch_mapper ? null : Closure::fromCallable( $batch_mapper );
		$properties            = get_object_vars( $wpdb );
		$prefix_value          = $properties['prefix'] ?? null;
		$prefix                = is_string( $prefix_value ) ? $prefix_value : 'wp_';
		$term_relationships    = $properties['term_relationships'] ?? null;
		$term_taxonomy         = $properties['term_taxonomy'] ?? null;
		$this->tables          = array(
			is_string( $term_relationships ) ? $term_relationships : $prefix . 'term_relationships',
			is_string( $term_taxonomy ) ? $term_taxonomy : $prefix . 'term_taxonomy',
		);
		$this->transaction     = null === $transaction ? null : $transaction->with_tables( $this->tables );
		$this->assignment_lock = $assignment_lock ?? new Term_Assignment_Lock( $wpdb );
	}

	/** @return array<int, int> */
	public function read( int $object_id ): array {
		$query = $this->wpdb->prepare(
			'SELECT tt.term_id FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s
			ORDER BY tt.term_id',
			$this->wpdb->term_relationships,
			$this->wpdb->term_taxonomy,
			$object_id,
			$this->taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$term_ids = $this->wpdb->get_col( $query );
		if ( '' !== $this->wpdb->last_error ) {
			throw new RuntimeException( 'The registered taxonomy assignment could not be read.' );
		}

		return array_map( 'intval', $term_ids );
	}

	public function write( int $object_id, mixed $value ): void {
		if ( ! is_array( $value ) ) {
			throw new RuntimeException( 'The registered taxonomy assignment is invalid.' );
		}
		$term_ids           = array_map( 'intval', $value );
		$taxonomy           = $this->taxonomy;
		$previous_snapshots = $this->snapshots;
		if ( ! $this->reservation_active ) {
			$this->held_locks = array();
		}
		$this->snapshots = array();
		$this->acquire(
			array_merge(
				array( Term_Assignment_Lock::post_key( $object_id, $taxonomy ) ),
				array_map( static fn( int $term_id ): string => Term_Assignment_Lock::term_key( $term_id ), $term_ids )
			)
		);
		$this->capture( $object_id, $taxonomy );
		$this->acquire_snapshot_terms( $this->snapshots[ $this->key( $object_id, $taxonomy ) ] );

		$capture_add    = function ( mixed $nested_object_id, mixed $term_taxonomy_id = 0, mixed $nested_taxonomy = '' ): void {
			if ( is_numeric( $nested_object_id ) && is_numeric( $term_taxonomy_id ) && is_string( $nested_taxonomy ) ) {
				$this->capture( (int) $nested_object_id, $nested_taxonomy );
				$this->acquire_relationship_scope( (int) $nested_object_id, $nested_taxonomy, array( (int) $term_taxonomy_id ) );
			}
		};
		$capture_delete = function ( mixed $nested_object_id, mixed $term_taxonomy_ids = array(), mixed $nested_taxonomy = '' ): void {
			if ( is_numeric( $nested_object_id ) && is_array( $term_taxonomy_ids ) && is_string( $nested_taxonomy ) ) {
				$this->capture( (int) $nested_object_id, $nested_taxonomy );
				$this->acquire_relationship_scope( (int) $nested_object_id, $nested_taxonomy, array_map( 'intval', $term_taxonomy_ids ) );
			}
		};

		add_action( 'add_term_relationship', $capture_add, PHP_INT_MIN, 3 );
		add_action( 'delete_term_relationships', $capture_delete, PHP_INT_MIN, 3 );
		try {
			$this->run_mutation(
				static function () use ( $object_id, $term_ids, $taxonomy ): void {
					$result = wp_set_object_terms( $object_id, $term_ids, $taxonomy, false );
					if ( $result instanceof WP_Error ) {
						throw new RuntimeException( 'The registered taxonomy assignment could not be written.' );
					}
				}
			);
		} finally {
			remove_action( 'add_term_relationship', $capture_add, PHP_INT_MIN );
			remove_action( 'delete_term_relationships', $capture_delete, PHP_INT_MIN );
			$this->snapshots = $previous_snapshots;
			if ( ! $this->reservation_active ) {
				$this->assignment_lock->release( $this->held_locks );
				$this->held_locks = array();
			}
		}
	}

	/** @return array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>} */
	public function snapshot( int $object_id ): array {
		return $this->read_snapshot( $object_id, $this->taxonomy );
	}

	/**
	 * Discover an optimistic snapshot and its complete planned logical lock scope.
	 *
	 * @return array{
	 *   snapshot: array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>},
	 *   keys: array<int, string>
	 * }
	 */
	public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
		if ( ! is_array( $planned_value ) ) {
			throw new RuntimeException( 'The planned registered taxonomy assignment is invalid.' );
		}
		if ( $this->reservation_active ) {
			throw new RuntimeException( 'The registered taxonomy assignment already has an active target reservation.' );
		}

		$this->planned_term_ids = array_values( array_unique( array_map( 'intval', $planned_value ) ) );
		$snapshot               = $this->read_snapshot( $object_id, $this->taxonomy );
		$keys                   = array_merge(
			array( Term_Assignment_Lock::post_key( $object_id, $this->taxonomy ) ),
			array_map( static fn( int $term_id ): string => Term_Assignment_Lock::term_key( $term_id ), $this->planned_term_ids ),
			array_map(
				static fn( int $term_id ): string => Term_Assignment_Lock::term_key( $term_id ),
				$this->term_ids( array_column( $snapshot['rows'], 'term_taxonomy_id' ), $this->taxonomy )
			)
		);

		return array(
			'snapshot' => $snapshot,
			'keys'     => array_values( array_unique( array_filter( $keys ) ) ),
		);
	}

	/**
	 * Activate one definition inside the target boundary's already-held global union.
	 *
	 * @param array<int, string> $reserved_keys Complete target union.
	 */
	public function activate_snapshot_reservation( int $object_id, array $reserved_keys ): void {
		if ( $this->reservation_active ) {
			throw new RuntimeException( 'The registered taxonomy assignment already has an active target reservation.' );
		}
		$post_key = Term_Assignment_Lock::post_key( $object_id, $this->taxonomy );
		if ( ! in_array( $post_key, $reserved_keys, true ) ) {
			throw new RuntimeException( 'The registered taxonomy assignment is outside the target reservation.' );
		}
		$this->held_locks         = array();
		$this->reserved_keys      = array_values( array_unique( array_map( 'strval', $reserved_keys ) ) );
		$this->reservation_active = true;
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return is_array( $snapshot ) && $snapshot === $this->snapshot( $object_id );
	}

	public function restore( int $object_id, mixed $snapshot ): void {
		if (
			! is_array( $snapshot )
			|| (int) ( $snapshot['object_id'] ?? 0 ) !== $object_id
			|| (string) ( $snapshot['taxonomy'] ?? '' ) !== $this->taxonomy
			|| ! is_array( $snapshot['rows'] ?? null )
		) {
			throw new RuntimeException( 'The registered taxonomy assignment snapshot is invalid.' );
		}
		$previous_snapshots = $this->snapshots;
		$this->snapshots    = array( $this->key( $object_id, $this->taxonomy ) => $snapshot );
		if ( ! $this->reservation_active ) {
			$this->held_locks = array();
		}
		$this->acquire( array( Term_Assignment_Lock::post_key( $object_id, $this->taxonomy ) ) );
		$current = $this->read_snapshot( $object_id, $this->taxonomy );
		$this->acquire_snapshot_terms( $current );
		$this->acquire_snapshot_terms( $snapshot );
		try {
			$this->restore_snapshots();
			$this->clean_snapshot_caches();
		} finally {
			$this->snapshots = $previous_snapshots;
			if ( ! $this->reservation_active ) {
				$this->assignment_lock->release( $this->held_locks );
				$this->held_locks = array();
			}
		}
	}

	public function release_snapshot( int $object_id, mixed $snapshot ): void {
		unset( $object_id, $snapshot );
		$this->held_locks         = array();
		$this->reserved_keys      = array();
		$this->reservation_active = false;
		$this->planned_term_ids   = array();
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		if (
			! is_array( $snapshot )
			|| (int) ( $snapshot['object_id'] ?? 0 ) !== $object_id
			|| (string) ( $snapshot['taxonomy'] ?? '' ) !== $this->taxonomy
			|| ! is_array( $snapshot['rows'] ?? null )
		) {
			throw new RuntimeException( 'The registered taxonomy assignment snapshot is invalid.' );
		}
		wp_cache_delete( $object_id, $this->taxonomy . '_relationships' );
		$previous_term_ids = $this->term_ids( array_column( $snapshot['rows'], 'term_taxonomy_id' ), $this->taxonomy );
		$term_ids          = array_values(
			array_unique(
				array_merge( $previous_term_ids, array_filter( array_map( 'absint', $this->planned_term_ids ) ) )
			)
		);
		if ( array() !== $term_ids ) {
			clean_term_cache( $term_ids, $this->taxonomy );
		}
		wp_cache_set_terms_last_changed();
	}

	/** @return array<int, int> */
	public function map( mixed $value, string $target_language ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$value = array_values( array_filter( array_map( 'intval', $value ) ) );
		if ( ! $this->map_translations || null === $this->batch_mapper ) {
			return $value;
		}
		$mapped = ( $this->batch_mapper )( array( $this->taxonomy => $value ), $target_language );

		return is_array( $mapped ) && is_array( $mapped[ $this->taxonomy ] ?? null )
		? array_values( array_map( 'intval', $mapped[ $this->taxonomy ] ) )
		: array();
	}

	private function run_mutation( Closure $mutation ): void {
		$transaction = $this->transaction ?? new Transaction( $this->wpdb, $this->tables );
		$supported   = $transaction->supports_transactions();
		$inherited   = $supported && $transaction->is_active();
		$owned       = $supported && ! $inherited;
		$savepoint   = '';

		if ( $inherited ) {
			$savepoint = $this->next_savepoint();
			if ( ! $transaction->create_savepoint( $savepoint ) ) {
				throw new RuntimeException( 'The taxonomy-assignment savepoint could not be created.' );
			}
		} elseif ( $owned && ! $transaction->start() ) {
			throw new RuntimeException( 'The taxonomy-assignment transaction could not be started.' );
		}

		try {
			$mutation();
			if ( $inherited && ! $transaction->release_savepoint( $savepoint ) ) {
				throw new RuntimeException( 'The taxonomy-assignment savepoint could not be released.' );
			}
			if ( $owned && ! $transaction->commit() ) {
				throw new RuntimeException( 'The taxonomy-assignment transaction could not be committed.' );
			}
		} catch ( Throwable $error ) {
			$rolled_back = $inherited
			? $this->rollback_savepoint( $transaction, $savepoint )
			: ( $owned && $transaction->rollback() );
			try {
				if ( ! $rolled_back ) {
					$this->restore_snapshots();
				}
				$this->clean_snapshot_caches();
			} catch ( Throwable $restore_error ) {
				throw new RuntimeException(
					'The registered taxonomy assignment failed and its previous state could not be restored.',
					0,
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal recovery failure is preserved as the previous exception.
					$restore_error
				);
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original internal failure.
			throw $error;
		}
	}

	private function rollback_savepoint( Transaction $transaction, string $savepoint ): bool {
		$rolled_back = $transaction->rollback_to_savepoint( $savepoint );
		$released    = $transaction->release_savepoint( $savepoint );

		return $rolled_back && $released;
	}

	private function capture( int $object_id, string $taxonomy ): void {
		$key = $this->key( $object_id, $taxonomy );
		if ( isset( $this->snapshots[ $key ] ) ) {
			return;
		}
		$this->snapshots[ $key ] = $this->read_snapshot( $object_id, $taxonomy );
	}

	/** @return array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>} */
	private function read_snapshot( int $object_id, string $taxonomy ): array {
		$query = $this->wpdb->prepare(
			'SELECT tr.term_taxonomy_id, tr.term_order FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s
			ORDER BY tr.term_taxonomy_id',
			$this->wpdb->term_relationships,
			$this->wpdb->term_taxonomy,
			$object_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
			throw new RuntimeException( 'The registered taxonomy assignment snapshot could not be read.' );
		}

		return array(
			'object_id' => $object_id,
			'taxonomy'  => $taxonomy,
			'rows'      => array_map(
				static fn( array $row ): array => array(
					'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
					'term_order'       => (int) $row['term_order'],
				),
				$rows
			),
		);
	}

	/** @param array{object_id: int, taxonomy: string, rows: array<int, array{term_taxonomy_id: int, term_order: int}>} $snapshot */
	private function acquire_snapshot_terms( array $snapshot ): void {
		$this->acquire_relationship_scope(
			$snapshot['object_id'],
			$snapshot['taxonomy'],
			array_column( $snapshot['rows'], 'term_taxonomy_id' )
		);
	}

	/** @param array<int, int> $term_taxonomy_ids */
	private function acquire_relationship_scope( int $object_id, string $taxonomy, array $term_taxonomy_ids ): void {
		$keys = array( Term_Assignment_Lock::post_key( $object_id, $taxonomy ) );
		foreach ( $this->term_ids( $term_taxonomy_ids, $taxonomy ) as $term_id ) {
			$keys[] = Term_Assignment_Lock::term_key( $term_id );
		}
		$this->acquire( $keys );
	}

	/** @param array<int, string> $keys */
	private function acquire( array $keys ): void {
		$keys = array_values( array_diff( array_unique( array_filter( $keys ) ), $this->held_locks ) );
		if ( array() === $keys ) {
			return;
		}
		if ( $this->reservation_active ) {
			if ( array() !== array_diff( $keys, $this->reserved_keys ) ) {
				throw new RuntimeException( 'A nested taxonomy assignment attempted to leave the active synchronization scope.' );
			}

			return;
		}
		$locked = $this->assignment_lock->acquire( $keys );
		if ( $locked instanceof WP_Error ) {
			throw new RuntimeException( 'The registered taxonomy assignment could not acquire its mutation locks.' );
		}
		$this->held_locks = array_values( array_unique( array_merge( $this->held_locks, $locked ) ) );
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids Term-taxonomy IDs.
	 * @return array<int, int>
	 */
	private function term_ids( array $term_taxonomy_ids, string $taxonomy ): array {
		$term_taxonomy_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_taxonomy_ids ) ) ) );
		if ( array() === $term_taxonomy_ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) );
		$sql          = "SELECT term_id FROM %i WHERE taxonomy = %s AND term_taxonomy_id IN ({$placeholders})";
		$query        = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer placeholder count is constructed above.
			$sql,
			array_merge( array( $this->wpdb->term_taxonomy, $taxonomy ), $term_taxonomy_ids )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $this->wpdb->get_col( $query ) );
	}

	private function restore_snapshots(): void {
		foreach ( array_reverse( $this->snapshots ) as $snapshot ) {
			$current = $this->snapshot_term_taxonomy_ids( $snapshot['object_id'], $snapshot['taxonomy'] );
			$query   = $this->wpdb->prepare(
				'DELETE tr FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s',
				$this->wpdb->term_relationships,
				$this->wpdb->term_taxonomy,
				$snapshot['object_id'],
				$snapshot['taxonomy']
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $query ) ) {
				throw new RuntimeException( 'Partial taxonomy assignments could not be removed during recovery.' );
			}
			foreach ( $snapshot['rows'] as $row ) {
				$inserted = $this->wpdb->insert(
					$this->wpdb->term_relationships,
					array(
						'object_id'        => $snapshot['object_id'],
						'term_taxonomy_id' => $row['term_taxonomy_id'],
						'term_order'       => $row['term_order'],
					),
					array( '%d', '%d', '%d' )
				);
				if ( false === $inserted ) {
					throw new RuntimeException( 'Previous taxonomy assignments could not be restored.' );
				}
			}
			$affected = array_values( array_unique( array_merge( $current, array_column( $snapshot['rows'], 'term_taxonomy_id' ) ) ) );
			if ( array() !== $affected ) {
				wp_update_term_count_now( $affected, $snapshot['taxonomy'] );
			}
		}
	}

	/** @return array<int, int> */
	private function snapshot_term_taxonomy_ids( int $object_id, string $taxonomy ): array {
		$query = $this->wpdb->prepare(
			'SELECT tr.term_taxonomy_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s',
			$this->wpdb->term_relationships,
			$this->wpdb->term_taxonomy,
			$object_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $this->wpdb->get_col( $query ) );
	}

	private function clean_snapshot_caches(): void {
		foreach ( $this->snapshots as $snapshot ) {
			wp_cache_delete( $snapshot['object_id'], $snapshot['taxonomy'] . '_relationships' );
			$term_ids = $this->term_ids( array_column( $snapshot['rows'], 'term_taxonomy_id' ), $snapshot['taxonomy'] );
			if ( array() !== $term_ids ) {
				clean_term_cache( $term_ids, $snapshot['taxonomy'] );
			}
		}
		wp_cache_set_terms_last_changed();
	}

	private function key( int $object_id, string $taxonomy ): string {
		return $object_id . ':' . strtolower( $taxonomy );
	}

	private function next_savepoint(): string {
		++self::$savepoint_sequence;

		return 'pwmlang_sync_terms_' . self::$savepoint_sequence;
	}
}
