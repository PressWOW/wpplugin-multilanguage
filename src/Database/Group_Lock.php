<?php
/**
 * Database-level translation-group lock.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use RuntimeException;
use Throwable;
use wpdb;

/**
 * Serializes check-and-create operations across PHP workers and transactions.
 */
final class Group_Lock {

	private const TIMEOUT_SECONDS = 2;

	/**
	 * Locks held until an externally-owned transaction has ended with the request.
	 *
	 * @var array<string, array{database: wpdb, name: string}>
	 */
	private static array $deferred_locks = array();

	/**
	 * Constructor.
	 */
	private Transaction $transaction;

	private After_Commit_Publications $publications;

	public function __construct(
		private wpdb $wpdb,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
	}

	/**
	 * Build a deterministic lock name below MySQL's 64-character limit.
	 */
	public static function name( string $group_id ): string {
		return 'pwmlang:' . substr( hash( 'sha256', $group_id ), 0, 48 );
	}

	/**
	 * Execute an operation while the connection owns the group's named lock.
	 *
	 * @template T
	 * @param string        $group_id Group UUID.
	 * @param callable(): T $operation Serialized operation.
	 * @return T
	 */
	public function run( string $group_id, callable $operation ): mixed {
		$name = self::name( $group_id );
		$wpdb = $this->wpdb;
		$key  = spl_object_id( $wpdb ) . ':' . $name;

		if ( isset( self::$deferred_locks[ $key ] ) ) {
			return $operation();
		}

		$query = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$acquired = $wpdb->get_var( $query );

		if ( 1 !== (int) $acquired ) {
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
			self::$deferred_locks[ $key ] = array(
				'database' => $wpdb,
				'name'     => $name,
			);
			$this->publications->defer_cache(
				'group-lock:' . $name,
				null,
				static function () use ( $key, $name, $wpdb ): void {
					if ( ! isset( self::$deferred_locks[ $key ] ) ) {
						return;
					}

					$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
					$wpdb->get_var( $query );
					unset( self::$deferred_locks[ $key ] );
				}
			);
			$released = 1;
		} else {
			$released = $this->release( $name );
		}

		if ( 1 !== (int) $released ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous internal exception is preserved, not rendered.
			throw new RuntimeException(
				'The translation group lock could not be released safely.',
				0,
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserving the original internal exception.
				$error
			);
		}

		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original internal exception.
			throw $error;
		}

		return $result;
	}

	/**
	 * Execute an operation while owning every group lock in canonical order.
	 *
	 * @template T
	 * @param array<int, string> $group_ids Group UUIDs.
	 * @param callable(): T      $operation Serialized operation.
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

	/**
	 * Release locks after an externally-owned transaction's request boundary.
	 */
	public static function release_deferred_locks(): void {
		foreach ( self::$deferred_locks as $key => $lock ) {
			$wpdb  = $lock['database'];
			$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock['name'] );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$wpdb->get_var( $query );
			unset( self::$deferred_locks[ $key ] );
		}
	}

	/**
	 * Release one connection-owned lock.
	 */
	private function release( string $name ): int {
		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $wpdb->get_var( $query );
	}
}
