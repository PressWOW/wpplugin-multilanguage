<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use RuntimeException;
use Throwable;
use wpdb;

final class After_Commit_Publications {

	private const CALLBACK_CACHE_UNKNOWN_SAFE   = 'cache_unknown_safe';
	private const CALLBACK_DURABILITY_CONFIRMED = 'durability_confirmed';
	private const CALLBACK_SEMANTIC             = 'semantic';

	/** @var array<string, array{0: self, 1: array<string, array{0: (callable(): void)|null, 1: (callable(): void)|null, 2: 'cache_unknown_safe'|'durability_confirmed'|'semantic'}>}> */
	private static array $deferred           = array();
	private static bool $shutdown_registered = false;
	private Transaction $transaction;

	public function __construct( private wpdb $wpdb, ?Transaction $transaction = null ) {
		$this->transaction = $transaction ?? new Transaction( $wpdb );
	}

	public function defer_cache( string $key, ?callable $after_commit = null, ?callable $after_completion = null ): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_CACHE_UNKNOWN_SAFE );
	}
	public function defer_durability( string $key, callable $after_commit, ?callable $after_completion = null ): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_DURABILITY_CONFIRMED );
	}
	public function defer_semantic( string $key, callable $after_commit, ?callable $after_completion = null ): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_SEMANTIC );
	}

	/** @param array<int, mixed> $args */
	public function publish_action( string $hook, array $args, ?string $defer_key = null ): void {
		$callback = static function () use ( $hook, $args ): void {
			self::dispatch_action( $hook, $args );
		};
		if ( null !== $defer_key && $this->transaction->is_active() ) {
			$this->defer_semantic( $defer_key, $callback );
			return;
		}
		$callback();
	}

	/** @param array<int, mixed> $args */
	public static function dispatch_action( string $hook, array $args ): void {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers pass fixed pwmlang_* lifecycle hook names.
			do_action( $hook, ...$args );
		} catch ( Throwable $error ) {
			try {
				do_action( 'pwmlang_lifecycle_observer_failed', $hook, $error );
			} catch ( Throwable ) {
				return;
			}
		}
	}

	public function flush(): void {
		if ( $this->transaction->is_active() ) {
			throw new RuntimeException( 'Cannot publish deferred callbacks while the database transaction is active.' );
		}
		$this->finish( true );
	}
	public function discard(): void {
		$this->finish( false );
	}
	public function pending(): int {
		return count( self::$deferred[ $this->key() ][1] ?? array() );
	}
	public function publication_count(): int {
		return count( array_filter( self::$deferred[ $this->key() ][1] ?? array(), static fn( array $cb ): bool => null !== $cb[0] ) );
	}

	/** @return array<int, string> */
	public function checkpoint(): array {
		return array_keys( self::$deferred[ $this->key() ][1] ?? array() );
	}

	/** @param array<int, string> $checkpoint */
	public function rollback_to_checkpoint( array $checkpoint ): void {
		$key = $this->key();
		if ( ! isset( self::$deferred[ $key ] ) ) {
			return;
		}
		$preserved = array_fill_keys( $checkpoint, true );
		$removed   = array_diff_key( self::$deferred[ $key ][1], $preserved );
		$remaining = array_intersect_key( self::$deferred[ $key ][1], $preserved );
		if ( array() === $remaining ) {
			unset( self::$deferred[ $key ] );
		} else {
			self::$deferred[ $key ][1] = $remaining;
		}
		$this->run_callbacks( $removed, false, false );
	}

	public static function defer_after_transaction( wpdb $wpdb, string $key, ?callable $after_commit = null, ?callable $after_completion = null ): void {
		self::for_connection( $wpdb )->defer_cache( $key, $after_commit, $after_completion );
	}
	public static function defer_durability_after_commit( wpdb $wpdb, string $key, callable $after_commit, ?callable $after_completion = null ): void {
		self::for_connection( $wpdb )->defer_durability( $key, $after_commit, $after_completion );
	}
	public static function defer_semantic_after_commit( wpdb $wpdb, string $key, callable $after_commit, ?callable $after_completion = null ): void {
		self::for_connection( $wpdb )->defer_semantic( $key, $after_commit, $after_completion );
	}
	public static function flush_deferred( wpdb $wpdb ): void {
		self::for_connection( $wpdb )->flush();
	}
	public static function discard_deferred( wpdb $wpdb ): void {
		self::for_connection( $wpdb )->discard();
	}
	public static function pending_deferred( wpdb $wpdb ): int {
		return self::for_connection( $wpdb )->pending();
	}
	public static function pending_publications( wpdb $wpdb ): int {
		return self::for_connection( $wpdb )->publication_count();
	}

	public static function finish_request(): void {
		foreach ( self::$deferred as $entry ) {
			try {
				$entry[0]->finish( true, true );
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	/** @param 'cache_unknown_safe'|'durability_confirmed'|'semantic' $mode */
	private function defer( string $key, ?callable $after_commit, ?callable $after_completion, string $mode ): void {
		$conn                                 = $this->key();
		self::$deferred[ $conn ]            ??= array( $this, array() );
		self::$deferred[ $conn ][1][ $key ] ??= array( $after_commit, $after_completion, $mode );
		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			register_shutdown_function( array( self::class, 'finish_request' ) );
		}
	}

	private function finish( bool $committed, bool $outcome_unknown = false ): void {
		$key = $this->key();
		if ( ! isset( self::$deferred[ $key ] ) ) {
			return;
		}
		$callbacks = self::$deferred[ $key ][1];
		unset( self::$deferred[ $key ] );
		$this->run_callbacks( $callbacks, $committed, $outcome_unknown );
	}

	/** @param array<string, array{0: (callable(): void)|null, 1: (callable(): void)|null, 2: 'cache_unknown_safe'|'durability_confirmed'|'semantic'}> $callbacks */
	private function run_callbacks( array $callbacks, bool $committed, bool $outcome_unknown ): void {
		$error            = null;
		$semantic_blocked = false;
		foreach ( $callbacks as $cb ) {
			try {
				if ( $committed && null !== $cb[0] && ( self::CALLBACK_CACHE_UNKNOWN_SAFE === $cb[2] || ( ! $outcome_unknown && ( self::CALLBACK_DURABILITY_CONFIRMED === $cb[2] || ! $semantic_blocked ) ) ) ) {
					( $cb[0] )();
				}
			} catch ( Throwable $caught ) {
				$error          ??= $caught;
				$semantic_blocked = true;
			} finally {
				try {
					if ( null !== $cb[1] ) {
						( $cb[1] )();
					}
				} catch ( Throwable $caught ) {
					$error          ??= $caught;
					$semantic_blocked = true;
				}
			}
		}
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing an internal deferred callback failure.
			throw $error;
		}
	}

	private function key(): string {
		return 'connection:' . spl_object_id( $this->wpdb );
	}
	private static function for_connection( wpdb $wpdb ): self {
		return self::$deferred[ 'connection:' . spl_object_id( $wpdb ) ][0] ?? new self( $wpdb, new Transaction( $wpdb ) );
	}
}
