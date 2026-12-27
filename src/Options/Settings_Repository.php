<?php
/**
 * Native plugin settings persistence.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use RuntimeException;
use wpdb;

/**
 * Owns reads and compare-and-swap persistence for the shared settings option.
 *
 * Writes deliberately bypass update_option() so a mutation can be reapplied to
 * a fresh database snapshot after a conflict. Only core-compatible post-commit
 * hooks are published, after exact option and language-registry cache eviction.
 */
final class Settings_Repository {

	public const OPTION = 'pwmlang_settings';

	private const CACHE_GROUP = 'pwmlang_languages';

	private const CACHE_KEY = 'registry';

	private const CAS_ATTEMPTS = 5;

	/** @var \WeakMap<self, wpdb>|null Request-local repository instances. */
	private static ?\WeakMap $instances = null;

	private wpdb $wpdb;

	private ?Closure $before_compare_and_swap;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	/**
	 * Latest connection-local value awaiting the caller's transaction outcome.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $unpublished_settings = null;

	/** Monotonic connection-local revision of values returned by read(). */
	private int $read_generation = 0;

	/** @var array<string, mixed>|null Request-level committed settings snapshot. */
	private ?array $memoized_settings = null;

	public function __construct(
		wpdb $database,
		?Closure $before_compare_and_swap = null,
		?Closure $control_query_executor = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->wpdb                    = $database;
		$this->before_compare_and_swap = $before_compare_and_swap;
		$this->transaction             = $transaction ?? new Transaction( $database, query_executor: $control_query_executor );
		$this->publications            = $publications ?? new After_Commit_Publications( $database, $this->transaction );
		self::$instances             ??= new \WeakMap();
		self::$instances[ $this ]      = $database;
		$this->register_cache_hooks();
	}

	/**
	 * Read settings without inventing values.
	 *
	 * WordPress's option cache cannot provide read-your-writes consistency while
	 * a caller-owned transaction has an unpublished settings mutation. Retain
	 * that connection-local value without exposing it through shared caches.
	 *
	 * @return array<string, mixed>
	 */
	public function read(): array {
		$this->register_cache_hooks();
		if ( null !== $this->unpublished_settings ) {
			return $this->unpublished_settings;
		}
		if ( null !== $this->memoized_settings ) {
			if ( ! $this->option_cache_was_flushed() ) {
				return $this->memoized_settings;
			}

			$this->memoized_settings = null;
			++$this->read_generation;
		}
		$value                   = get_option( self::OPTION, array() );
		$this->memoized_settings = is_array( $value ) ? $value : array();

		return $this->memoized_settings;
	}

	public function string( string $key, string $default_value = '' ): string {
		$value = $this->read()[ $key ] ?? $default_value;

		return is_scalar( $value ) ? (string) $value : $default_value;
	}

	public function int( string $key, int $default_value = 0 ): int {
		$value = $this->read()[ $key ] ?? $default_value;

		return is_numeric( $value ) ? (int) $value : $default_value;
	}

	public function bool( string $key, bool $default_value = false ): bool {
		$value = $this->read()[ $key ] ?? $default_value;

		return is_bool( $value ) ? $value : $default_value;
	}

	/**
	 * @param array<mixed> $default_value Default value.
	 * @return array<mixed>
	 */
	public function array( string $key, array $default_value = array() ): array {
		$value = $this->read()[ $key ] ?? $default_value;

		return is_array( $value ) ? $value : $default_value;
	}

	/** Identify connection-local read changes without another option lookup. */
	public function read_generation(): int {
		return $this->read_generation;
	}

	/** Invalidate request state after a WordPress-owned option write. */
	public function handle_option_change( mixed $option ): void {
		if ( self::OPTION !== $option ) {
			return;
		}

		$this->invalidate_cache();
	}

	/**
	 * Read an exact database snapshot for concurrency-sensitive coordination.
	 *
	 * @return array<string, mixed>
	 */
	public function read_fresh(): array {
		return $this->snapshot()['settings'];
	}

	/**
	 * Apply a mutation to the latest database snapshot with bounded CAS retries.
	 *
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation Mutation.
	 * @param callable(array<string, mixed>): void|null                                        $validator Candidate validator.
	 * @param bool                                                                            $require_existing Reject an absent option.
	 * @return T
	 */
	public function mutate( callable $operation, ?callable $validator = null, bool $require_existing = false ): mixed {
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$snapshot = $this->snapshot();
			if ( $require_existing && ! $snapshot['exists'] ) {
				throw new RuntimeException( 'Plugin settings must exist before they can be changed.' );
			}
			$mutation = $operation( $snapshot['settings'] );
			$settings = $mutation['settings'];
			if ( null !== $validator ) {
				$validator( $settings );
			}
			$serialized = maybe_serialize( $settings );

			if (
				$snapshot['exists']
				&& $serialized === $snapshot['serialized']
				&& $this->is_nonautoload_value( $snapshot['autoload'] )
			) {
				return $mutation['result'];
			}

			$this->before_compare_and_swap( $attempt, $snapshot['settings'] );
			$written = $this->compare_and_swap( $snapshot, $serialized );
			if ( null === $written ) {
				throw new RuntimeException( 'The plugin settings could not be persisted.' );
			}
			if ( ! $written ) {
				continue;
			}

			$this->publish( $snapshot, $settings );

			return $mutation['result'];
		}

		throw new RuntimeException( 'The plugin settings changed concurrently too many times.' );
	}

	/**
	 * Commit a settings mutation and a companion write as one recoverable unit.
	 *
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation Mutation.
	 * @param callable(array<string, mixed>): void                                             $validator Candidate validator.
	 * @param callable(array<string, mixed>, array<string, mixed>): (callable(): void)          $companion Transactional companion.
	 * @return T
	 */
	public function mutate_with_companion(
		callable $operation,
		callable $validator,
		callable $companion
	): mixed {
		$caller_owns = $this->transaction->is_active();
		if ( $caller_owns && ! $this->transaction->create_savepoint( 'pwmlang_settings_companion' ) ) {
			throw new RuntimeException( 'The settings transition could not create a savepoint.' );
		}

		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$owns_transaction = ! $caller_owns;
			if ( $owns_transaction && ! $this->transaction->start() ) {
				throw new RuntimeException( 'The settings transition could not start.' );
			}

			try {
				$snapshot = $this->snapshot();
				$mutation = $operation( $snapshot['settings'] );
				$settings = $mutation['settings'];
				$validator( $settings );
				$serialized = maybe_serialize( $settings );

				if (
					$snapshot['exists']
					&& $serialized === $snapshot['serialized']
					&& $this->is_nonautoload_value( $snapshot['autoload'] )
				) {
					$this->commit_or_release( $owns_transaction, $caller_owns );

					return $mutation['result'];
				}

				$after_commit = $companion( $snapshot['settings'], $settings );
				$this->before_compare_and_swap( $attempt, $snapshot['settings'] );
				$written = $this->compare_and_swap( $snapshot, $serialized );
				if ( null === $written ) {
					throw new RuntimeException( 'The plugin settings could not be persisted.' );
				}
				if ( ! $written ) {
					if ( $caller_owns ) {
						throw new RuntimeException( 'The settings transition conflicted inside a caller-owned transaction.' );
					}
					$this->rollback();
					continue;
				}

				$this->commit_or_release( $owns_transaction, $caller_owns );
				$complete = function (): void {
					$this->invalidate_cache();
					$this->set_peer_request_state();
				};
				$publish  = function () use ( $after_commit, $snapshot, $settings ): void {
					$this->invalidate_cache();
					$this->set_peer_request_state();
					$after_commit();
					$this->emit_hooks( $snapshot['exists'], $snapshot['settings'], $settings );
					$this->remember_committed( $settings );
				};
				if ( $caller_owns ) {
					$this->unpublished_settings = $settings;
					++$this->read_generation;
					$this->set_peer_request_state( $settings );
					$this->publications->defer_semantic(
						'settings-companion-' . md5( $snapshot['serialized'] . $serialized ),
						$publish,
						$complete
					);
				} else {
					$publish();
				}

				return $mutation['result'];
			} catch ( \Throwable $error ) {
				if ( $owns_transaction ) {
					$this->rollback();
				} elseif ( $caller_owns ) {
					$this->transaction->rollback_to_savepoint( 'pwmlang_settings_companion' );
					$this->transaction->release_savepoint( 'pwmlang_settings_companion' );
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the original internal error.
				throw $error;
			}
		}

		throw new RuntimeException( 'The plugin settings changed concurrently too many times.' );
	}

	/**
	 * Read the exact serialized database snapshot.
	 *
	 * @return array{exists: bool, serialized: string, autoload: string, settings: array<string, mixed>}
	 */
	private function snapshot(): array {
		$query = $this->wpdb->prepare(
			'SELECT option_value, autoload FROM %i WHERE option_name = %s LIMIT 1',
			$this->wpdb->options,
			self::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( null === $row ) {
			if ( '' !== $this->wpdb->last_error ) {
				throw new RuntimeException( 'The plugin settings could not be read.' );
			}

			return array(
				'exists'     => false,
				'serialized' => '',
				'autoload'   => '',
				'settings'   => array(),
			);
		}

		$serialized = (string) $row['option_value'];
		$value      = maybe_unserialize( $serialized );

		return array(
			'exists'     => true,
			'serialized' => $serialized,
			'autoload'   => (string) $row['autoload'],
			'settings'   => is_array( $value ) ? $value : array(),
		);
	}

	/**
	 * @param array{exists: bool, serialized: string, autoload: string, settings: array<string, mixed>} $snapshot Snapshot.
	 */
	private function compare_and_swap( array $snapshot, string $serialized ): ?bool {
		if ( ! $snapshot['exists'] ) {
			$query = $this->wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$this->wpdb->options,
				self::OPTION,
				$serialized,
				'off'
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$inserted = $this->wpdb->query( $query );

			return false === $inserted ? null : 1 === $inserted;
		}

		$query                = $this->wpdb->prepare(
			'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->wpdb->options,
			$serialized,
			'off',
			self::OPTION,
			$snapshot['serialized']
		);
		$previous_suppression = $this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		$error   = (string) $this->wpdb->last_error;
		$this->wpdb->suppress_errors( $previous_suppression );
		if ( false === $updated && str_contains( $error, 'Record has changed since last read' ) ) {
			return false;
		}

		return false === $updated ? null : 1 === $updated;
	}

	/**
	 * @param array{exists: bool, serialized: string, autoload: string, settings: array<string, mixed>} $snapshot Snapshot.
	 * @param array<string, mixed> $settings Committed settings.
	 */
	private function publish( array $snapshot, array $settings ): void {
		$this->invalidate_cache();
		$this->set_peer_request_state();
		$this->emit_hooks( $snapshot['exists'], $snapshot['settings'], $settings );
		$this->remember_committed( $settings );
	}

	private function invalidate_cache(): void {
		$this->unpublished_settings = null;
		$this->memoized_settings    = null;
		++$this->read_generation;
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Make a successful connection-local write visible to independently composed readers.
	 *
	 * Core option hooks remain deferred until durability is known. Peers sharing this
	 * database connection can safely reread the transactional row immediately.
	 *
	 * @param array<string, mixed>|null $settings Connection-local unpublished settings.
	 */
	private function set_peer_request_state( ?array $settings = null ): void {
		if ( null === self::$instances ) {
			return;
		}

		foreach ( self::$instances as $repository => $database ) {
			if ( $repository === $this || $database !== $this->wpdb ) {
				continue;
			}

			$repository->unpublished_settings = $settings;
			$repository->memoized_settings    = null;
			++$repository->read_generation;
		}
	}

	/**
	 * Retain a durable local write while keeping WordPress's option cache authoritative.
	 *
	 * @param array<string, mixed> $settings Committed settings.
	 */
	private function remember_committed( array $settings ): void {
		$this->unpublished_settings = null;
		$this->memoized_settings    = $settings;
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( self::OPTION, $settings, 'options' );
		}
	}

	/** Detect explicit cache flushes that may follow a write from another process. */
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

	/** Keep a long-lived repository synchronized with WordPress option writes. */
	private function register_cache_hooks(): void {
		if ( ! function_exists( 'has_action' ) || ! function_exists( 'add_action' ) ) {
			return;
		}

		$callback = array( $this, 'handle_option_change' );
		if ( false !== has_action( 'updated_option', $callback ) ) {
			return;
		}

		if ( null !== $this->memoized_settings ) {
			$this->memoized_settings = null;
			++$this->read_generation;
		}
		add_action( 'added_option', $callback );
		add_action( 'updated_option', $callback );
		add_action( 'deleted_option', $callback );
	}

	/**
	 * @param array<string, mixed> $previous Previous settings.
	 * @param array<string, mixed> $next     Committed settings.
	 */
	private function emit_hooks( bool $existed, array $previous, array $next ): void {
		if ( $existed ) {
			do_action( 'update_option_' . self::OPTION, $previous, $next, self::OPTION );
			do_action( 'updated_option', self::OPTION, $previous, $next );
			return;
		}

		do_action( 'add_option_' . self::OPTION, self::OPTION, $next );
		do_action( 'added_option', self::OPTION, $next );
	}

	/**
	 * @param array<string, mixed> $settings Settings snapshot.
	 */
	private function before_compare_and_swap( int $attempt, array $settings ): void {
		if ( null !== $this->before_compare_and_swap ) {
			( $this->before_compare_and_swap )( $attempt, $settings );
		}
	}

	private function commit_or_release( bool $owns_transaction, bool $caller_owns ): void {
		if ( $owns_transaction && ! $this->transaction->commit() ) {
			throw new RuntimeException( 'The settings transition could not commit.' );
		}
		if ( $caller_owns ) {
			$this->transaction->release_savepoint( 'pwmlang_settings_companion' );
		}
	}

	private function rollback(): void {
		$previous = $this->wpdb->suppress_errors( true );
		$this->transaction->rollback();
		$this->wpdb->suppress_errors( $previous );
	}

	private function is_nonautoload_value( string $autoload ): bool {
		return in_array( $autoload, array( 'no', 'off', 'auto-off' ), true );
	}
}
