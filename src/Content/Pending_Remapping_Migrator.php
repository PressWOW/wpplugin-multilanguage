<?php
/**
 * Pending post-language remapping storage and bounded migration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use Closure;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use RuntimeException;
use wpdb;

/**
 * Owns durable pending-remapping state, compare-and-swap mutations, and bounded migrations.
 */
final class Pending_Remapping_Migrator {

	public const META_KEY = '_pwmlang_language_remapping';

	private wpdb $wpdb;

	private ?Closure $persister;

	private ?Closure $deleter;

	public function __construct(
		wpdb $database,
		?callable $persister = null,
		?callable $deleter = null
	) {
		$this->wpdb      = $database;
		$this->persister = null === $persister ? null : Closure::fromCallable( $persister );
		$this->deleter   = null === $deleter ? null : Closure::fromCallable( $deleter );
	}

	/**
	 * Read pending intent without relying on a possibly stale object cache.
	 *
	 * @return array<string, scalar>|null
	 */
	public function read( int $post_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1',
			$this->wpdb->postmeta,
			$post_id,
			self::META_KEY
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return $this->decode( $this->wpdb->get_var( $query ) );
	}

	/**
	 * Persist and verify new pending intent.
	 *
	 * @param array<string, scalar> $state Pending operation.
	 */
	public function create( int $post_id, array $state ): void {
		wp_cache_delete( $post_id, 'post_meta' );
		if ( null === $this->persister ) {
			$persisted = false !== update_post_meta( $post_id, self::META_KEY, $state );
		} else {
			$persisted = false !== ( $this->persister )( $post_id, $state );
		}
		if ( ! $persisted ) {
			throw new RuntimeException( 'Post-language remapping state could not be persisted.' );
		}
		if ( $state !== $this->read( $post_id ) ) {
			throw new RuntimeException( 'Post-language remapping state could not be verified.' );
		}
	}

	/**
	 * Advance only the exact operation state observed by the caller.
	 *
	 * @param array<string, scalar> $expected Expected operation state.
	 * @param array<string, scalar> $next     Advanced operation state.
	 */
	public function replace( int $post_id, array $expected, array $next ): bool {
		if ( ! $this->same_operation( $expected, $next ) ) {
			return false;
		}

		$query = $this->wpdb->prepare(
			'UPDATE %i SET meta_value = %s
			WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s',
			$this->wpdb->postmeta,
			$this->encode( $next ),
			$post_id,
			self::META_KEY,
			$this->encode( $expected )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		wp_cache_delete( $post_id, 'post_meta' );

		return 1 === $updated && $next === $this->read( $post_id );
	}

	/**
	 * Delete and verify only the exact completed operation.
	 *
	 * @param array<string, scalar> $state Completed operation state.
	 */
	public function delete( int $post_id, array $state ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		if ( null === $this->deleter ) {
			$deleted = delete_post_meta( $post_id, self::META_KEY, $state );
		} else {
			$deleted = false !== ( $this->deleter )( $post_id, $state );
		}
		wp_cache_delete( $post_id, 'post_meta' );

		return $deleted && null === $this->read( $post_id );
	}

	/**
	 * @return array{cursor:int,scanned:int,migrated:int}
	 */
	public function migrate_batch( string $source, string $target, int $cursor, int $limit ): array {
		$rows     = $this->scan_rows( $cursor, $limit );
		$migrated = 0;
		foreach ( $rows as $row ) {
			if ( $this->migrate_row( (int) $row['meta_id'], (int) $row['post_id'], $source, $target ) ) {
				++$migrated;
			}
		}

		return array(
			'cursor'   => array() === $rows ? $cursor : (int) $rows[ count( $rows ) - 1 ]['meta_id'],
			'scanned'  => count( $rows ),
			'migrated' => $migrated,
		);
	}

	/**
	 * Verify exact codes from authoritative serialized rows.
	 */
	public function has_reference( string $code ): bool {
		return $this->has_language_reference( $code );
	}

	/**
	 * Verify exact language references in authoritative serialized rows.
	 */
	public function has_language_reference( string $code ): bool {
		$length = strlen( $code );
		$old    = '%' . $this->wpdb->esc_like( 's:12:"old_language";s:' . $length . ':"' . $code . '";' ) . '%';
		$new    = '%' . $this->wpdb->esc_like( 's:12:"new_language";s:' . $length . ':"' . $code . '";' ) . '%';
		$query  = $this->wpdb->prepare(
			'SELECT 1 FROM %i
			WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s)
			LIMIT 1',
			$this->wpdb->postmeta,
			self::META_KEY,
			$old,
			$new
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return null !== $this->wpdb->get_var( $query );
	}

	/**
	 * Scan raw state identities for bounded migration.
	 *
	 * @return array<int, array{meta_id:int,post_id:int}>
	 */
	public function scan_rows( int $cursor, int $limit ): array {
		$query = $this->wpdb->prepare(
			'SELECT meta_id, post_id FROM %i
			WHERE meta_key = %s AND meta_id > %d
			ORDER BY meta_id ASC LIMIT %d',
			$this->wpdb->postmeta,
			self::META_KEY,
			$cursor,
			$limit
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static fn( array $row ): array => array(
				'meta_id' => (int) $row['meta_id'],
				'post_id' => (int) $row['post_id'],
			),
			$rows
		);
	}

	/**
	 * Read one exact row for a migration that already owns the post lease.
	 *
	 * @return array<string, scalar>|null
	 */
	public function read_row( int $meta_id, int $post_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT meta_value FROM %i WHERE meta_id = %d AND post_id = %d AND meta_key = %s',
			$this->wpdb->postmeta,
			$meta_id,
			$post_id,
			self::META_KEY
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return $this->decode( $this->wpdb->get_var( $query ) );
	}

	/**
	 * Replace one exact row for a migration that already owns the post lease.
	 *
	 * @param array<string, scalar> $expected Expected operation state.
	 * @param array<string, scalar> $next     Replacement operation state.
	 */
	public function replace_row( int $meta_id, int $post_id, array $expected, array $next ): bool {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET meta_value = %s
			WHERE meta_id = %d AND post_id = %d AND meta_key = %s
				AND BINARY meta_value = BINARY %s',
			$this->wpdb->postmeta,
			$this->encode( $next ),
			$meta_id,
			$post_id,
			self::META_KEY,
			$this->encode( $expected )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		if ( false === $updated ) {
			throw new RuntimeException( 'Pending post-language remapping state could not be migrated.' );
		}
		if ( 1 === $updated ) {
			wp_cache_delete( $post_id, 'post_meta' );
			return true;
		}

		return false;
	}

	private function migrate_row( int $meta_id, int $post_id, string $source, string $target ): bool {
		$lease = Option_Lease::acquire(
			Pending_Remapping_Runner::lease_name( $post_id ),
			Pending_Remapping_Runner::LEASE_TTL,
			$this->wpdb
		);
		if ( null === $lease ) {
			return false;
		}

		try {
			$state = $this->read_row( $meta_id, $post_id );
			if ( ! is_array( $state ) ) {
				return false;
			}
			$next = $state;
			foreach ( array( 'old_language', 'new_language' ) as $key ) {
				if ( ( $next[ $key ] ?? null ) === $source ) {
					$next[ $key ] = $target;
				}
			}
			if ( $next === $state ) {
				return false;
			}

			return $this->replace_row( $meta_id, $post_id, $state, $next );
		} finally {
			$lease->release();
		}
	}

	/**
	 * @param array<string, scalar> $expected Expected operation state.
	 * @param array<string, scalar> $next     Replacement operation state.
	 */
	private function same_operation( array $expected, array $next ): bool {
		$operation_id = (string) ( $expected['operation_id'] ?? '' );

		return '' !== $operation_id && (string) ( $next['operation_id'] ?? '' ) === $operation_id;
	}

	/**
	 * @return array<string, scalar>|null
	 */
	private function decode( mixed $stored ): ?array {
		if ( ! is_string( $stored ) ) {
			return null;
		}
		$state = maybe_unserialize( $stored );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * @param array<string, scalar> $state Pending operation.
	 */
	private function encode( array $state ): string {
		return maybe_serialize( $state );
	}
}
