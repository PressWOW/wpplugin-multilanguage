<?php
/**
 * Owner-token option lease.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use RuntimeException;
use wpdb;

/**
 * Provides atomic acquisition, stale takeover, and compare-and-delete release.
 */
final class Option_Lease {

	private bool $released = false;

	private function __construct(
		private string $name,
		private string $owner,
		private string $serialized,
		private wpdb $wpdb
	) {}

	/**
	 * Acquire a new lease or atomically replace a proven stale/unowned value.
	 */
	public static function acquire( string $name, int $ttl, wpdb $wpdb ): ?self {
		self::validate( $name, $ttl );

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$owner      = self::uuid();
			$value      = array(
				'owner'       => $owner,
				'acquired_at' => time(),
			);
			$serialized = maybe_serialize( $value );
			$query      = $wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$wpdb->options,
				$name,
				$serialized,
				'off'
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$inserted = $wpdb->query( $query );
			if ( false === $inserted ) {
				throw new RuntimeException( 'The background lease could not be acquired.' );
			}
			if ( 1 === $inserted ) {
				self::invalidate( $name );
				return new self( $name, $owner, $serialized, $wpdb );
			}

			$current = self::snapshot( $wpdb, $name );
			if ( null === $current ) {
				continue;
			}
			if ( ! self::is_stale_or_unowned( $current, $ttl ) ) {
				return null;
			}

			$query = $wpdb->prepare(
				'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
				$wpdb->options,
				$serialized,
				'off',
				$name,
				$current
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$updated = $wpdb->query( $query );
			if ( false === $updated ) {
				throw new RuntimeException( 'The stale background lease could not be replaced.' );
			}
			if ( 1 === $updated ) {
				self::invalidate( $name );
				return new self( $name, $owner, $serialized, $wpdb );
			}
		}

		return null;
	}

	/**
	 * Release only if this exact owner still controls the lease.
	 */
	public function release(): void {
		if ( $this->released ) {
			return;
		}

		$query = $this->wpdb->prepare(
			'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->wpdb->options,
			$this->name,
			$this->serialized
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$deleted = $this->wpdb->query( $query );
		if ( false === $deleted ) {
			throw new RuntimeException( 'The background lease could not be released.' );
		}
		if ( 1 === $deleted ) {
			self::invalidate( $this->name );
		}
		$this->released = true;
	}

	/**
	 * Whether the authoritative option still contains this owner token.
	 *
	 * @phpstan-impure
	 */
	public function is_owner(): bool {
		return ! $this->released
		&& self::snapshot( $this->wpdb, $this->name ) === $this->serialized;
	}

	public function owner(): string {
		return $this->owner;
	}

	/**
	 * Extend this lease only while the same owner token remains authoritative.
	 *
	 * @phpstan-impure Reads and changes cross-request coordination state.
	 */
	public function renew( int $ttl ): bool {
		self::validate( $this->name, $ttl );
		if ( $this->released ) {
			return false;
		}

		$current     = maybe_unserialize( $this->serialized );
		$acquired_at = is_array( $current ) ? (int) ( $current['acquired_at'] ?? 0 ) : 0;
		$serialized  = maybe_serialize(
			array(
				'owner'       => $this->owner,
				'acquired_at' => max( time(), $acquired_at + 1 ),
			)
		);
		$query       = $this->wpdb->prepare(
			'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->wpdb->options,
			$serialized,
			'off',
			$this->name,
			$this->serialized
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		if ( false === $updated ) {
			throw new RuntimeException( 'The background lease could not be renewed.' );
		}
		if ( 1 !== $updated ) {
			return false;
		}

		$this->serialized = $serialized;
		self::invalidate( $this->name );

		return true;
	}

	/**
	 * Remove only proven stale or legacy unowned leases for one exact option.
	 */
	public static function cleanup_exact( string $name, int $ttl, wpdb $wpdb ): void {
		self::validate( $name, $ttl );
		$current = self::snapshot( $wpdb, $name );
		if ( null !== $current && self::is_stale_or_unowned( $current, $ttl ) ) {
			self::compare_and_delete( $wpdb, $name, $current );
		}
	}

	/**
	 * Remove only proven stale or legacy unowned leases under a fixed prefix.
	 */
	public static function cleanup_prefix( string $prefix, int $ttl, wpdb $wpdb ): void {
		self::validate( $prefix . 'x', $ttl );
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		$query   = $wpdb->prepare(
			'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$pattern
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$name    = (string) $row['option_name'];
			$current = (string) $row['option_value'];
			if ( self::is_stale_or_unowned( $current, $ttl ) ) {
				self::compare_and_delete( $wpdb, $name, $current );
			}
		}
	}

	/**
	 * Compare-and-delete one observed lease value.
	 */
	private static function compare_and_delete( wpdb $wpdb, string $name, string $serialized ): void {
		$query = $wpdb->prepare(
			'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$wpdb->options,
			$name,
			$serialized
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$deleted = $wpdb->query( $query );
		if ( false === $deleted ) {
			throw new RuntimeException( 'The stale background lease could not be cleaned up.' );
		}
		if ( 1 === $deleted ) {
			self::invalidate( $name );
		}
	}

	/**
	 * Read the exact serialized database value without an option-cache lookup.
	 */
	private static function snapshot( wpdb $wpdb, string $name ): ?string {
		$query = $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
			$wpdb->options,
			$name
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $wpdb->get_var( $query );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Whether an observed value has no valid owner or exceeded its TTL.
	 */
	private static function is_stale_or_unowned( string $serialized, int $ttl ): bool {
		$value = maybe_unserialize( $serialized );

		return ! is_array( $value )
		|| ! is_string( $value['owner'] ?? null )
		|| 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $value['owner'] )
		|| ! is_int( $value['acquired_at'] ?? null )
		|| $value['acquired_at'] <= time() - $ttl;
	}

	private static function validate( string $name, int $ttl ): void {
		if ( '' === $name || 191 < strlen( $name ) || 1 > $ttl ) {
			throw new DomainException( 'The background lease definition is invalid.' );
		}
	}

	private static function invalidate( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private static function uuid(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}

		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );

		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}
