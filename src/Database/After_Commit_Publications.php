<?php
/**
 * Deferred after-commit publications.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use RuntimeException;
use Throwable;
use wpdb;

/** Retains and resolves request-bounded callbacks for one database connection. */
final class After_Commit_Publications {

	private const CALLBACK_CACHE_UNKNOWN_SAFE = 'cache_unknown_safe';

	private const CALLBACK_DURABILITY_CONFIRMED = 'durability_confirmed';

	private const CALLBACK_SEMANTIC = 'semantic';

	/**
	 * @var array<string, array{
	 *     publications: self,
	 *     callbacks: array<string, array{
	 *         commit: (callable(): void)|null,
	 *         complete: (callable(): void)|null,
	 *         mode: 'cache_unknown_safe'|'durability_confirmed'|'semantic'
	 *     }>
	 * }>
	 */
	private static array $deferred = array();

	private static bool $shutdown_registered = false;

	private Transaction $transaction;

	public function __construct(
		private wpdb $wpdb,
		?Transaction $transaction = null
	) {
		$this->transaction = $transaction ?? new Transaction( $wpdb );
	}

	public function defer_cache(
		string $key,
		?callable $after_commit = null,
		?callable $after_completion = null
	): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_CACHE_UNKNOWN_SAFE );
	}

	public function defer_durability(
		string $key,
		callable $after_commit,
		?callable $after_completion = null
	): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_DURABILITY_CONFIRMED );
	}

	public function defer_semantic(
		string $key,
		callable $after_commit,
		?callable $after_completion = null
	): void {
		$this->defer( $key, $after_commit, $after_completion, self::CALLBACK_SEMANTIC );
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
		return count( self::$deferred[ $this->connection_key() ]['callbacks'] ?? array() );
	}

	public function publication_count(): int {
		$callbacks = self::$deferred[ $this->connection_key() ]['callbacks'] ?? array();

		return count(
			array_filter(
				$callbacks,
				static fn( array $callback ): bool => null !== $callback['commit']
			)
		);
	}

	/** @return array<int, string> Deferred callback keys that predate a nested mutation. */
	public function checkpoint(): array {
		return array_keys( self::$deferred[ $this->connection_key() ]['callbacks'] ?? array() );
	}

	/**
	 * Remove callbacks queued after a nested mutation checkpoint.
	 *
	 * @param array<int, string> $checkpoint Callback keys returned by checkpoint().
	 */
	public function rollback_to_checkpoint( array $checkpoint ): void {
		$key = $this->connection_key();
		if ( ! isset( self::$deferred[ $key ] ) ) {
			return;
		}
		$preserved = array_fill_keys( $checkpoint, true );
		$removed   = array();
		foreach ( self::$deferred[ $key ]['callbacks'] as $callback_key => $callback ) {
			if ( isset( $preserved[ $callback_key ] ) ) {
				continue;
			}
			$removed[] = $callback;
			unset( self::$deferred[ $key ]['callbacks'][ $callback_key ] );
		}
		if ( array() === self::$deferred[ $key ]['callbacks'] ) {
			unset( self::$deferred[ $key ] );
		}

		$error = null;
		foreach ( $removed as $callback ) {
			if ( null === $callback['complete'] ) {
				continue;
			}
			try {
				( $callback['complete'] )();
			} catch ( Throwable $caught ) {
				$error ??= $caught;
			}
		}
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing callback cleanup failure.
			throw $error;
		}
	}

	public static function defer_after_transaction(
		wpdb $wpdb,
		string $key,
		?callable $after_commit = null,
		?callable $after_completion = null
	): void {
		self::for_connection( $wpdb )->defer_cache( $key, $after_commit, $after_completion );
	}

	public static function defer_durability_after_commit(
		wpdb $wpdb,
		string $key,
		callable $after_commit,
		?callable $after_completion = null
	): void {
		self::for_connection( $wpdb )->defer_durability( $key, $after_commit, $after_completion );
	}

	public static function defer_semantic_after_commit(
		wpdb $wpdb,
		string $key,
		callable $after_commit,
		?callable $after_completion = null
	): void {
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
				$entry['publications']->finish( true, true );
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	private function defer(
		string $key,
		?callable $after_commit,
		?callable $after_completion,
		string $mode
	): void {
		$connection_key = $this->connection_key();
		if ( ! isset( self::$deferred[ $connection_key ] ) ) {
			self::$deferred[ $connection_key ] = array(
				'publications' => $this,
				'callbacks'    => array(),
			);
		}
		if ( isset( self::$deferred[ $connection_key ]['callbacks'][ $key ] ) ) {
			return;
		}

		self::$deferred[ $connection_key ]['callbacks'][ $key ] = array(
			'commit'   => $after_commit,
			'complete' => $after_completion,
			'mode'     => $mode,
		);
		self::register_shutdown_cleanup();
	}

	private function finish( bool $committed, bool $outcome_unknown = false ): void {
		$key = $this->connection_key();
		if ( ! isset( self::$deferred[ $key ] ) ) {
			return;
		}

		$callbacks = self::$deferred[ $key ]['callbacks'];
		unset( self::$deferred[ $key ] );
		$error            = null;
		$semantic_blocked = false;

		foreach ( $callbacks as $callback ) {
			try {
				if (
					$committed
					&& (
						self::CALLBACK_CACHE_UNKNOWN_SAFE === $callback['mode']
						|| (
							! $outcome_unknown
							&& (
								self::CALLBACK_DURABILITY_CONFIRMED === $callback['mode']
								|| ! $semantic_blocked
							)
						)
					)
					&& null !== $callback['commit']
				) {
					( $callback['commit'] )();
				}
			} catch ( Throwable $caught ) {
				$error          ??= $caught;
				$semantic_blocked = true;
			} finally {
				try {
					if ( null !== $callback['complete'] ) {
						( $callback['complete'] )();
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

	private function connection_key(): string {
		return 'connection:' . spl_object_id( $this->wpdb );
	}

	private static function for_connection( wpdb $wpdb ): self {
		$key = 'connection:' . spl_object_id( $wpdb );
		if ( isset( self::$deferred[ $key ] ) ) {
			return self::$deferred[ $key ]['publications'];
		}

		return new self( $wpdb, new Transaction( $wpdb ) );
	}

	private static function register_shutdown_cleanup(): void {
		if ( self::$shutdown_registered ) {
			return;
		}

		self::$shutdown_registered = true;
		register_shutdown_function( array( self::class, 'finish_request' ) );
	}
}
