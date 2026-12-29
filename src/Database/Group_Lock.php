<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use RuntimeException;
use Throwable;
use wpdb;

final class Group_Lock {

	private const TIMEOUT_SECONDS = 2;
	/** @var array<string, true> */
	private static array $deferred_locks = array();
	private Transaction $transaction;
	private After_Commit_Publications $publications;

	public function __construct( private wpdb $wpdb, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null ) {
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
	}

	public static function name( string $group_id ): string {
		return 'pwmlang:' . substr( hash( 'sha256', $group_id ), 0, 48 );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run( string $group_id, callable $operation ): mixed {
		$name = self::name( $group_id );
		$key  = spl_object_id( $this->wpdb ) . ':' . $name;
		if ( isset( self::$deferred_locks[ $key ] ) ) {
			return $operation();
		}
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			throw new Repository_Conflict( 'The translation group is currently being modified.' );
		}

		$result = null;
		$error  = null;
		try {
			$result = $operation();
		} catch ( Throwable $caught ) {
			$error = $caught;
		}

		if ( $this->transaction->is_active() ) {
			self::$deferred_locks[ $key ] = true;
			$this->publications->defer_cache(
				'group-lock:' . $name,
				null,
				function () use ( $key, $name ): void {
					if ( ! isset( self::$deferred_locks[ $key ] ) ) {
						return;
					}
					$this->release( $name );
					unset( self::$deferred_locks[ $key ] );
				}
			);
			$released = 1;
		} else {
			$released = $this->release( $name );
		}

		if ( 1 !== $released ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous internal exception is preserved, not rendered.
			throw new RuntimeException( 'The translation group lock could not be released safely.', 0, $error );
		}
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original internal exception.
			throw $error;
		}
		return $result;
	}

	/**
	 * @template T
	 * @param array<int, string> $group_ids
	 * @param callable(): T      $operation
	 * @return T
	 */
	public function run_many( array $group_ids, callable $operation ): mixed {
		$group_ids = array_values( array_unique( $group_ids ) );
		sort( $group_ids, SORT_STRING );
		$runner = $operation;
		foreach ( array_reverse( $group_ids ) as $group_id ) {
			$next   = $runner;
			$runner = fn(): mixed => $this->run( $group_id, $next );
		}
		return $runner();
	}

	private function release( string $name ): int {
		$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}
}
