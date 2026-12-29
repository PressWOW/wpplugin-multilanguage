<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Options\Option_CAS_Store;
use RuntimeException;
use wpdb;

final class Option_Lease {

	private bool $released = false;

	private function __construct( private string $name, private string $owner, private string $serialized, private wpdb $wpdb ) {}

	public static function acquire( string $name, int $ttl, wpdb $wpdb ): ?self {
		self::validate( $name, $ttl );
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$owner      = wp_generate_uuid4();
			$serialized = self::encode( $owner, time() );
			if ( self::exec_cas( $wpdb, $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $serialized, 'off' ), $name, 'The background lease could not be acquired.' ) ) {
				return new self( $name, $owner, $serialized, $wpdb );
			}
			$current = self::snapshot( $wpdb, $name );
			if ( null === $current ) {
				continue;
			}
			if ( ! self::is_stale( $current, $ttl ) ) {
				return null;
			}
			if ( self::exec_cas( $wpdb, $wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $wpdb->options, $serialized, 'off', $name, $current ), $name, 'The stale background lease could not be replaced.' ) ) {
				return new self( $name, $owner, $serialized, $wpdb );
			}
		}
		return null;
	}

	public function release(): void {
		if ( ! $this->released ) {
			self::compare_and_delete( $this->wpdb, $this->name, $this->serialized, 'The background lease could not be released.' );
			$this->released = true;
		}
	}

	/** @phpstan-impure */
	public function is_owner(): bool {
		return ! $this->released && self::snapshot( $this->wpdb, $this->name ) === $this->serialized;
	}

	public function owner(): string {
		return $this->owner;
	}

	/** @phpstan-impure Reads and changes cross-request coordination state. */
	public function renew( int $ttl ): bool {
		self::validate( $this->name, $ttl );
		if ( $this->released ) {
			return false;
		}
		$current     = maybe_unserialize( $this->serialized );
		$acquired_at = is_array( $current ) ? (int) ( $current['acquired_at'] ?? 0 ) : 0;
		$serialized  = self::encode( $this->owner, max( time(), $acquired_at + 1 ) );
		if ( ! self::exec_cas( $this->wpdb, $this->wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $this->wpdb->options, $serialized, 'off', $this->name, $this->serialized ), $this->name, 'The background lease could not be renewed.' ) ) {
			return false;
		}
		$this->serialized = $serialized;
		return true;
	}

	public static function cleanup_exact( string $name, int $ttl, wpdb $wpdb ): void {
		self::validate( $name, $ttl );
		$current = self::snapshot( $wpdb, $name );
		if ( null !== $current && self::is_stale( $current, $ttl ) ) {
			self::compare_and_delete( $wpdb, $name, $current );
		}
	}

	public static function cleanup_prefix( string $prefix, int $ttl, wpdb $wpdb ): void {
		self::validate( $prefix . 'x', $ttl );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A );
		foreach ( $rows as $row ) {
			$current = (string) $row['option_value'];
			if ( self::is_stale( $current, $ttl ) ) {
				self::compare_and_delete( $wpdb, (string) $row['option_name'], $current );
			}
		}
	}

	private static function exec_cas( wpdb $wpdb, string $prepared, string $name, string $error ): bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller with fixed statements.
		$affected = $wpdb->query( $prepared );
		if ( false === $affected ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error message.
			throw new RuntimeException( $error );
		}
		if ( 1 === $affected ) {
			Option_CAS_Store::delete_option_cache( $name );
			return true;
		}
		return false;
	}

	private static function compare_and_delete( wpdb $wpdb, string $name, string $serialized, string $error = 'The stale background lease could not be cleaned up.' ): void {
		self::exec_cas( $wpdb, $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = BINARY %s', $wpdb->options, $name, $serialized ), $name, $error );
	}

	private static function snapshot( wpdb $wpdb, string $name ): ?string {
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ) );
		return null === $value ? null : (string) $value;
	}

	private static function encode( string $owner, int $acquired_at ): string {
		return maybe_serialize(
			array(
				'owner'       => $owner,
				'acquired_at' => $acquired_at,
			)
		);
	}

	private static function is_stale( string $serialized, int $ttl ): bool {
		$value = maybe_unserialize( $serialized );
		return ! is_array( $value ) || ! is_int( $value['acquired_at'] ?? null ) || $value['acquired_at'] <= time() - $ttl;
	}

	private static function validate( string $name, int $ttl ): void {
		if ( '' === $name || 191 < strlen( $name ) || 1 > $ttl ) {
			throw new DomainException( 'The background lease definition is invalid.' );
		}
	}
}
