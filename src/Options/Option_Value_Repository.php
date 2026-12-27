<?php
/**
 * Concurrent-safe translated option value storage.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use RuntimeException;
use wpdb;

/**
 * Stores non-default option values through bounded conditional SQL updates.
 */
final class Option_Value_Repository {

	public const OPTION = 'pwmlang_option_values';

	private const CAS_ATTEMPTS = 5;

	/** @var \WeakMap<self, wpdb>|null Request-local repository instances. */
	private static ?\WeakMap $instances = null;

	private wpdb $wpdb;

	private ?Closure $before_compare_and_swap;

	private ?Closure $query_executor;

	private Language_Mutation_Barrier $barrier;

	/** @var array<string, mixed>|null Request-level cached option values. */
	private ?array $memoized_values = null;

	/** Monotonic connection-local revision of values returned by cached reads. */
	private int $read_generation = 0;

	public function __construct(
		wpdb $database,
		Language_Mutation_Barrier $barrier,
		private Language_Availability $languages,
		?Closure $before_compare_and_swap = null,
		?Closure $query_executor = null
	) {
		$this->wpdb                    = $database;
		$this->before_compare_and_swap = $before_compare_and_swap;
		$this->query_executor          = $query_executor;
		$this->barrier                 = $barrier;
		self::$instances             ??= new \WeakMap();
		self::$instances[ $this ]      = $database;
		$this->register_cache_hooks();
	}

	/**
	 * Return a stored value without conflating null with a missing entry.
	 *
	 * @return array{bool, mixed}
	 */
	public function read( string $language, string $option, string $path ): array {
		$values = $this->cached_values();
		$codes  = $this->languages->storage_codes( $language );
		foreach ( $codes as $code ) {
			if (
				array_key_exists( $code, $values )
				&& is_array( $values[ $code ] )
				&& array_key_exists( $option, $values[ $code ] )
				&& is_array( $values[ $code ][ $option ] )
				&& array_key_exists( $path, $values[ $code ][ $option ] )
			) {
				return array( true, $values[ $code ][ $option ][ $path ] );
			}
		}

		return array( false, null );
	}

	/** Identify connection-local cached read changes without another option lookup. */
	public function read_generation(): int {
		return $this->read_generation;
	}

	/**
	 * Read an exact uncached database snapshot.
	 *
	 * @return array<string, mixed>
	 */
	public function read_fresh(): array {
		return $this->snapshot()['values'];
	}

	/** Invalidate request state after a WordPress-owned option write. */
	public function handle_option_change( mixed $option ): void {
		if ( self::OPTION !== $option ) {
			return;
		}

		$this->invalidate_local_cache();
	}

	/**
	 * Verify one language bucket from authoritative option storage.
	 */
	public function has_language( string $language ): bool {
		return array_key_exists( $language, $this->snapshot()['values'] );
	}

	/**
	 * Set one explicit value while preserving concurrent unrelated entries.
	 */
	public function write( string $language, string $option, string $path, mixed $value ): bool {
		return $this->write_many( $language, $option, array( $path => $value ) );
	}

	/**
	 * Atomically set explicit paths while preserving concurrent unrelated entries.
	 *
	 * @param array<string, mixed> $updates Path-value map.
	 */
	public function write_many( string $language, string $option, array $updates ): bool {
		if ( null !== $this->before_compare_and_swap ) {
			return $this->persist_many( $language, $option, $updates, false );
		}
		return $this->barrier->run(
			fn(): bool => $this->persist_canonical_many( $language, $option, $updates, false )
		);
	}

	/**
	 * Add explicit paths only when none already exists for this language.
	 *
	 * @param array<string, mixed> $updates Path-value map.
	 */
	public function add_many( string $language, string $option, array $updates ): bool {
		if ( null !== $this->before_compare_and_swap ) {
			return $this->persist_many( $language, $option, $updates, true );
		}
		return $this->barrier->run(
			fn(): bool => $this->persist_canonical_many( $language, $option, $updates, true )
		);
	}

	/** @param array<string, mixed> $updates Path-value map. */
	private function persist_canonical_many( string $language, string $option, array $updates, bool $add_only ): bool {
		$canonical = $this->languages->canonical_code( $language );
		if ( $canonical !== $language || ! $this->languages->accepts_content_writes( $language ) ) {
			throw new RuntimeException( 'The language-aware option target is unavailable.' );
		}

		return $this->persist_many( $language, $option, $updates, $add_only );
	}

	/**
	 * Move or remove one complete language bucket with bounded CAS retries.
	 */
	public function migrate_language( string $old_code, ?string $new_code ): bool {
		return $this->barrier->run(
			fn(): bool => $this->migrate_language_unlocked( $old_code, $new_code )
		);
	}

	/**
	 * Move or remove a bucket while the caller owns the shared barrier.
	 */
	private function migrate_language_unlocked( string $old_code, ?string $new_code ): bool {
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$snapshot = $this->snapshot();
			$values   = $snapshot['values'];
			if ( ! array_key_exists( $old_code, $values ) ) {
				return false;
			}
			if ( null !== $new_code ) {
				$existing            = isset( $values[ $new_code ] ) && is_array( $values[ $new_code ] ) ? $values[ $new_code ] : array();
				$source              = is_array( $values[ $old_code ] ) ? $values[ $old_code ] : array();
				$values[ $new_code ] = array_replace_recursive( $source, $existing );
			}
			unset( $values[ $old_code ] );
			$serialized = maybe_serialize( $values );
			$query      = $this->wpdb->prepare(
				'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
				$this->wpdb->options,
				$serialized,
				'no',
				self::OPTION,
				$snapshot['raw']
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$updated = $this->execute( $query );
			if ( false === $updated ) {
				throw new RuntimeException( 'The language-aware option could not be migrated.' );
			}
			if ( 1 === $updated ) {
				$this->invalidate_caches();
				return true;
			}
		}

		throw new RuntimeException( 'The language-aware option changed concurrently. Try again.' );
	}

	/**
	 * @param array<string, mixed> $updates Path-value map.
	 */
	private function persist_many( string $language, string $option, array $updates, bool $add_only ): bool {
		if ( array() === $updates ) {
			return false;
		}

		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$snapshot = $this->snapshot();
			$values   = $snapshot['values'];

			if ( ! isset( $values[ $language ] ) || ! is_array( $values[ $language ] ) ) {
				$values[ $language ] = array();
			}
			if ( ! isset( $values[ $language ][ $option ] ) || ! is_array( $values[ $language ][ $option ] ) ) {
				$values[ $language ][ $option ] = array();
			}
			if ( $add_only ) {
				foreach ( array_keys( $updates ) as $path ) {
					if ( array_key_exists( $path, $values[ $language ][ $option ] ) ) {
						return false;
					}
				}
			}
			foreach ( $updates as $path => $value ) {
				$values[ $language ][ $option ][ $path ] = $value;
			}
			$serialized = maybe_serialize( $values );
			if ( $snapshot['exists'] && $serialized === $snapshot['raw'] ) {
				$this->invalidate_caches();
				return false;
			}

			if ( null !== $this->before_compare_and_swap ) {
				( $this->before_compare_and_swap )( $attempt, $language, $option, array_key_first( $updates ) );
			}

			if ( ! $snapshot['exists'] ) {
				$query = $this->wpdb->prepare(
					'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
					$this->wpdb->options,
					self::OPTION,
					$serialized,
					'no'
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				$inserted = $this->execute( $query );
				if ( false === $inserted ) {
					if ( $this->is_retryable_conflict() ) {
						continue;
					}
					throw new RuntimeException( 'The language-aware option could not be persisted.' );
				}
				if ( 1 === $inserted ) {
					$this->invalidate_caches();
					return true;
				}
				continue;
			}

			$query = $this->wpdb->prepare(
				'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
				$this->wpdb->options,
				$serialized,
				'no',
				self::OPTION,
				$snapshot['raw']
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$updated = $this->execute( $query );
			if ( false === $updated ) {
				if ( $this->is_retryable_conflict() ) {
					continue;
				}
				throw new RuntimeException( 'The language-aware option could not be persisted.' );
			}
			if ( 1 === $updated ) {
				$this->invalidate_caches();
				return true;
			}
		}

		throw new RuntimeException( 'The language-aware option changed concurrently. Try again.' );
	}

	/**
	 * @return array{exists: bool, raw: string, values: array<string, mixed>}
	 */
	private function snapshot(): array {
		$query = $this->wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s',
			$this->wpdb->options,
			self::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$raw = $this->wpdb->get_var( $query );
		if ( null === $raw ) {
			if ( '' !== $this->wpdb->last_error ) {
				throw new RuntimeException( 'The language-aware option could not be read.' );
			}

			return array(
				'exists' => false,
				'raw'    => '',
				'values' => array(),
			);
		}

		$values = maybe_unserialize( (string) $raw );

		return array(
			'exists' => true,
			'raw'    => (string) $raw,
			'values' => is_array( $values ) ? $values : array(),
		);
	}

	/**
	 * Read request-cached option values with cache-flush detection.
	 *
	 * @return array<string, mixed>
	 */
	private function cached_values(): array {
		if ( ! function_exists( 'get_option' ) || ( $GLOBALS['wpdb'] ?? null ) !== $this->wpdb ) {
			return $this->snapshot()['values'];
		}
		$this->register_cache_hooks();
		if ( null !== $this->memoized_values ) {
			if ( ! $this->option_cache_was_flushed() ) {
				return $this->memoized_values;
			}

			$this->memoized_values = null;
			++$this->read_generation;
		}

		$value                 = get_option( self::OPTION, array() );
		$this->memoized_values = is_array( $value ) ? $value : array();

		return $this->memoized_values;
	}

	private function option_cache_was_flushed(): bool {
		if ( ! function_exists( 'wp_cache_get' ) ) {
			return false;
		}

		$found = null;
		wp_cache_get( self::OPTION, 'options', false, $found );
		if ( true === $found ) {
			return false;
		}

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && array_key_exists( self::OPTION, $alloptions ) ) {
			return false;
		}

		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION ] ) ) {
			return false;
		}

		return true;
	}

	private function register_cache_hooks(): void {
		if ( ! function_exists( 'has_action' ) || ! function_exists( 'add_action' ) ) {
			return;
		}

		$callback = array( $this, 'handle_option_change' );
		if ( false !== has_action( 'updated_option', $callback ) ) {
			return;
		}

		if ( null !== $this->memoized_values ) {
			$this->memoized_values = null;
			++$this->read_generation;
		}
		add_action( 'added_option', $callback );
		add_action( 'updated_option', $callback );
		add_action( 'deleted_option', $callback );
	}

	private function invalidate_local_cache(): void {
		$this->memoized_values = null;
		++$this->read_generation;
	}

	private function invalidate_caches(): void {
		$this->invalidate_local_cache();
		if ( null !== self::$instances ) {
			foreach ( self::$instances as $repository => $database ) {
				if ( $repository !== $this && $database === $this->wpdb ) {
					$repository->invalidate_local_cache();
				}
			}
		}
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private function is_retryable_conflict(): bool {
		$error = (string) $this->wpdb->last_error;

		return str_contains( $error, 'Record has changed since last read' )
		|| str_contains( $error, 'Deadlock found when trying to get lock' )
		|| str_contains( $error, 'Lock wait timeout exceeded' );
	}

	private function execute( string $query ): int|false {
		if ( null !== $this->query_executor ) {
			return ( $this->query_executor )( $query );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller.
		return $this->wpdb->query( $query );
	}
}
