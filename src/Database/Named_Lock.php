<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Throwable;
use wpdb;

final class Named_Lock {

	/** @var array<string, int> */
	private array $held               = array();
	private bool $shutdown_registered = false;

	public function __construct( private wpdb $wpdb, private int $timeout_seconds = 2 ) {}

	public static function hash_name( string $prefix, string $seed ): string {
		return $prefix . substr( hash( 'sha256', $seed ), 0, 64 - strlen( $prefix ) );
	}

	public function acquire( string $name, ?int $timeout_seconds = null ): bool {
		if ( isset( $this->held[ $name ] ) ) {
			++$this->held[ $name ];
			return true;
		}
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout_seconds ?? $this->timeout_seconds );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			return false;
		}
		$this->held[ $name ] = 1;
		if ( ! $this->shutdown_registered ) {
			$this->shutdown_registered = true;
			register_shutdown_function( array( $this, 'release_all' ) );
		}
		return true;
	}

	public function release( string $name ): int {
		if ( ! isset( $this->held[ $name ] ) ) {
			return 0;
		}
		if ( 0 < --$this->held[ $name ] ) {
			return 1;
		}
		unset( $this->held[ $name ] );
		return $this->release_raw( $name );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @param callable(): T $on_failure
	 * @return T
	 */
	public function run( string $name, callable $operation, callable $on_failure, ?int $timeout_seconds = null ): mixed {
		if ( ! $this->acquire( $name, $timeout_seconds ) ) {
			return $on_failure();
		}
		try {
			return $operation();
		} finally {
			$this->release( $name );
		}
	}

	public function release_all(): void {
		foreach ( array_keys( $this->held ) as $name ) {
			unset( $this->held[ $name ] );
			try {
				$this->release_raw( $name );
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	public function is_held( string $name ): bool {
		return isset( $this->held[ $name ] );
	}

	private function release_raw( string $name ): int {
		$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}
}
