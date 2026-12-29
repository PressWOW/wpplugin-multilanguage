<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use RuntimeException;
use WeakMap;
use wpdb;

final class Option_CAS_Store {

	/** @var WeakMap<self, true>|null */
	private static ?WeakMap $instances = null;
	/** @var array<string, mixed>|null */
	private ?array $memoized = null;
	/** @var array<string, mixed>|null */
	private ?array $unpublished  = null;
	private int $read_generation = 0;

	/** @param array<int, array{0: string, 1: string}> $default_extra_cache_keys */
	public function __construct( private wpdb $wpdb, private string $option, private ?Closure $query_executor = null, private array $default_extra_cache_keys = array() ) {
		self::$instances        ??= new WeakMap();
		self::$instances[ $this ] = true;
		$this->register_cache_hooks();
	}

	public function option_name(): string {
		return $this->option;
	}

	public function read_generation(): int {
		return $this->read_generation;
	}

	/** @return array<string, mixed> */
	public function read_cached(): array {
		if ( null !== $this->unpublished ) {
			return $this->unpublished;
		}
		if ( ! function_exists( 'get_option' ) || ( $GLOBALS['wpdb'] ?? null ) !== $this->wpdb ) {
			return $this->snapshot()['value'];
		}
		$this->register_cache_hooks();
		if ( null !== $this->memoized ) {
			$found = null;
			if ( ! function_exists( 'wp_cache_get' ) || false !== wp_cache_get( $this->option, 'options', false, $found ) || true === $found || self::in_cache_bucket( 'notoptions', $this->option ) || self::in_cache_bucket( 'alloptions', $this->option ) ) {
				return $this->memoized;
			}
			++$this->read_generation;
		}
		$value          = get_option( $this->option, array() );
		$this->memoized = is_array( $value ) ? $value : array();
		return $this->memoized;
	}

	/** @return array{exists: bool, raw: string, autoload: string, value: array<string, mixed>} */
	public function snapshot( bool $for_update = false, string $read_error = 'The plugin option could not be read.' ): array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Constant SQL fragment with core table identifier.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT option_value, autoload FROM %i WHERE option_name = %s LIMIT 1' . ( $for_update ? ' FOR UPDATE' : '' ), $this->wpdb->options, $this->option ), ARRAY_A );
		if ( ! is_array( $row ) && '' !== $this->wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error message.
			throw new RuntimeException( $read_error );
		}
		$raw   = is_array( $row ) ? (string) $row['option_value'] : '';
		$value = is_array( $row ) ? maybe_unserialize( $raw ) : null;
		return array(
			'exists'   => is_array( $row ),
			'raw'      => $raw,
			'autoload' => is_array( $row ) ? (string) $row['autoload'] : '',
			'value'    => is_array( $value ) ? $value : array(),
		);
	}

	/** @param array{exists: bool, raw: string, autoload: string, value: array<string, mixed>} $snapshot */
	public function is_unchanged( array $snapshot, string $serialized ): bool {
		return $snapshot['exists'] && $serialized === $snapshot['raw'] && $this->is_nonautoload_value( $snapshot['autoload'] );
	}

	/** @param array{exists: bool, raw: string, autoload: string, value: array<string, mixed>} $snapshot */
	public function write_snapshot( array $snapshot, string $serialized, ?string $write_error = null ): ?bool {
		$query    = ! $snapshot['exists']
		? $this->wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $this->wpdb->options, $this->option, $serialized, 'off' )
		: $this->wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $this->wpdb->options, $serialized, 'off', $this->option, $snapshot['raw'] );
		$previous = $this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = null !== $this->query_executor ? ( $this->query_executor )( $query ) : $this->wpdb->query( $query );
		$error  = (string) $this->wpdb->last_error;
		$this->wpdb->suppress_errors( $previous );
		if ( false === $result ) {
			if ( str_contains( $error, 'Record has changed since last read' ) || str_contains( $error, 'Deadlock found when trying to get lock' ) || str_contains( $error, 'Lock wait timeout exceeded' ) ) {
				return false;
			}
			if ( null !== $write_error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error message.
				throw new RuntimeException( $write_error );
			}
			return null;
		}
		return 1 === $result;
	}

	public function is_nonautoload_value( string $autoload ): bool {
		return in_array( $autoload, array( 'off', 'auto-off' ), true );
	}

	/** @param array<int, array{0: string, 1: string}> $extra_cache_keys */
	public function invalidate_cache( array $extra_cache_keys = array() ): void {
		$this->reset_state( null, true );
		self::delete_option_cache( $this->option );
		foreach ( array_merge( $this->default_extra_cache_keys, $extra_cache_keys ) as list( $key, $group ) ) {
			wp_cache_delete( $key, $group );
		}
	}

	public static function delete_option_cache( string $option ): void {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( self::in_cache_bucket( 'alloptions', $option ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/** @param array<string, mixed>|null $value */
	public function set_unpublished( ?array $value ): void {
		$this->reset_state( $value, true );
	}

	/** @param array<string, mixed> $value */
	public function remember_committed( array $value ): void {
		$this->unpublished = null;
		$this->memoized    = $value;
		function_exists( 'wp_cache_set' ) && wp_cache_set( $this->option, $value, 'options' );
	}

	public function handle_option_change( mixed $option ): void {
		if ( $this->option === $option ) {
			$this->reset_state();
		}
	}

	/** @param array<string, mixed>|null $unpublished */
	private function reset_state( ?array $unpublished = null, bool $sync_peers = false ): void {
		$this->unpublished = $unpublished;
		$this->memoized    = null;
		++$this->read_generation;
		if ( ! $sync_peers || null === self::$instances ) {
			return;
		}
		foreach ( self::$instances as $store => $unused ) {
			if ( $store !== $this && $store->wpdb === $this->wpdb && $store->option === $this->option ) {
				$store->reset_state( $unpublished );
			}
		}
	}

	private static function in_cache_bucket( string $bucket_key, string $option ): bool {
		$bucket = wp_cache_get( $bucket_key, 'options' );
		return is_array( $bucket ) && array_key_exists( $option, $bucket );
	}

	private function register_cache_hooks(): void {
		$callback = array( $this, 'handle_option_change' );
		if ( ! function_exists( 'has_action' ) || ! function_exists( 'add_action' ) || false !== has_action( 'updated_option', $callback ) ) {
			return;
		}
		if ( null !== $this->memoized ) {
			$this->reset_state();
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, $callback );
		}
	}
}
