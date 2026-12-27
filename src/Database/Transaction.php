<?php
/**
 * Database transaction detection, control, and execution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use InvalidArgumentException;
use mysqli;
use RuntimeException;
use Throwable;
use WeakMap;
use wpdb;

/** Owns connection transaction-state detection, engine support checks, control statements, and transaction execution. */
final class Transaction {

	private static int $publication_sequence = 0;

	/** @var WeakMap<wpdb, bool>|null */
	private static ?WeakMap $supports_in_transaction = null;

	/** @var array<int, string> */
	private array $tables;

	private After_Commit_Publications $publications;

	/**
	 * @param wpdb                           $wpdb           WordPress database connection.
	 * @param array<int, string>             $tables         Optional fixed mutation tables for transactional engine checks.
	 * @param Closure|null                   $state_reader   Optional deterministic transaction-state reader seam.
	 * @param Closure|null                   $support_reader Optional deterministic transaction-support reader seam.
	 * @param After_Commit_Publications|null $publications   Optional deferred publication coordinator.
	 * @param Closure|null                   $query_executor Optional deterministic control-statement executor seam.
	 */
	public function __construct(
		private wpdb $wpdb,
		array $tables = array(),
		private ?Closure $state_reader = null,
		private ?Closure $support_reader = null,
		?After_Commit_Publications $publications = null,
		private ?Closure $query_executor = null
	) {
		$this->tables       = $this->validate_tables( $wpdb, $tables );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this );
	}

	/**
	 * Create a table-scoped transaction controller sharing this instance's connection and seams.
	 *
	 * @param array<int, string>             $tables         Fixed mutation tables.
	 * @param Closure|null                   $support_reader Optional deterministic transaction-support reader seam.
	 * @param After_Commit_Publications|null $publications   Optional deferred publication coordinator.
	 */
	public function with_tables(
		array $tables,
		?Closure $support_reader = null,
		?After_Commit_Publications $publications = null
	): self {
		return new self(
			$this->wpdb,
			$tables,
			$this->state_reader,
			$support_reader ?? $this->support_reader,
			$publications ?? $this->publications,
			$this->query_executor
		);
	}

	/**
	 * Determine whether the database connection is currently inside an active transaction.
	 */
	public function is_active(): bool {
		if ( null !== $this->state_reader ) {
			return (bool) ( $this->state_reader )();
		}

		if ( $this->supports_in_transaction_variable() ) {
			return 1 === (int) $this->wpdb->get_var( 'SELECT @@session.in_transaction' );
		}

		$autocommit = $this->wpdb->get_var( 'SELECT @@session.autocommit' );
		if ( null !== $autocommit && 0 === (int) $autocommit ) {
			return true;
		}

		$previous_suppress = $this->wpdb->suppress_errors( true );
		$previous_error    = $this->wpdb->last_error;

		try {
			$created = $this->wpdb->query( 'SAVEPOINT pwmlang_tx_probe' );
			if ( false === $created ) {
				return false;
			}

			$released = $this->wpdb->query( 'RELEASE SAVEPOINT pwmlang_tx_probe' );
			if ( false !== $released ) {
				$this->wpdb->last_error = $previous_error;
				return true;
			}

			$dbh     = $this->wpdb->__get( 'dbh' );
			$is_1305 = ( $dbh instanceof mysqli && 1305 === $dbh->errno )
			|| str_contains( strtolower( (string) $this->wpdb->last_error ), 'does not exist' );
			if ( $is_1305 ) {
				$this->wpdb->last_error = $previous_error;
			}

			return false;
		} finally {
			$this->wpdb->suppress_errors( $previous_suppress );
		}
	}

	/**
	 * Determine whether the database connection supports `@@session.in_transaction` (MariaDB) vs MySQL 8.0+.
	 */
	public function supports_in_transaction_variable(): bool {
		if ( null === self::$supports_in_transaction ) {
			self::$supports_in_transaction = new WeakMap();
		}

		if ( isset( self::$supports_in_transaction[ $this->wpdb ] ) ) {
			return self::$supports_in_transaction[ $this->wpdb ];
		}

		$previous_suppress = $this->wpdb->suppress_errors( true );
		$previous_error    = $this->wpdb->last_error;

		try {
			$result = $this->wpdb->query( "SHOW SESSION VARIABLES LIKE 'in_transaction'" );
			if ( is_int( $result ) ) {
				$supported                                    = $result > 0;
				self::$supports_in_transaction[ $this->wpdb ] = $supported;
				$this->wpdb->last_error                       = $previous_error;
				return $supported;
			}

			return false;
		} finally {
			$this->wpdb->suppress_errors( $previous_suppress );
		}
	}

	/**
	 * Determine whether every configured mutation table uses InnoDB.
	 */
	public function supports_transactions(): bool {
		if ( null !== $this->support_reader ) {
			return (bool) ( $this->support_reader )();
		}

		if ( array() === $this->tables ) {
			return false;
		}

		$engines = array();
		foreach ( $this->tables as $table ) {
			$query = $this->wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above using an allowlisted table name as a value.
			$engine = $this->wpdb->get_var( $query );

			if ( is_string( $engine ) ) {
				$engines[] = $engine;
			}
		}

		return count( $engines ) === count( $this->tables )
		&& array() === array_diff( array_map( 'strtolower', $engines ), array( 'innodb' ) );
	}

	public function start(): bool {
		return false !== $this->execute_control( 'START TRANSACTION' );
	}

	public function commit(): bool {
		return false !== $this->execute_control( 'COMMIT' );
	}

	public function rollback(): bool {
		return false !== $this->execute_control( 'ROLLBACK' );
	}

	public function create_savepoint( string $name ): bool {
		return false !== $this->execute_control( 'SAVEPOINT ' . $this->savepoint_name( $name ) );
	}

	public function rollback_to_savepoint( string $name ): bool {
		return false !== $this->execute_control( 'ROLLBACK TO SAVEPOINT ' . $this->savepoint_name( $name ) );
	}

	public function release_savepoint( string $name ): bool {
		return false !== $this->execute_control( 'RELEASE SAVEPOINT ' . $this->savepoint_name( $name ) );
	}

	/**
	 * Run a database-only operation with a transaction when supported.
	 *
	 * @template T
	 * @param callable(): T           $operation     Idempotently repairable operation.
	 * @param (callable(): void)|null $after_success Cache or hook publication after durable success.
	 * @return T
	 */
	public function run( callable $operation, ?callable $after_success = null ): mixed {
		$supports_transactions = $this->supports_transactions();
		$caller_owns           = $supports_transactions && $this->is_active();
		$transactional         = $supports_transactions && ! $caller_owns;

		if ( $transactional ) {
			$this->assert_control( $this->start(), 'start' );
		}

		try {
			$result = $operation();

			if ( $transactional ) {
				$this->assert_control( $this->commit(), 'commit' );
			}
		} catch ( Throwable $error ) {
			if ( $transactional ) {
				$previous = $this->wpdb->suppress_errors( true );
				$rollback = $this->rollback();
				$this->wpdb->suppress_errors( $previous );
				if ( false === $rollback ) {
					throw new RuntimeException(
						'The database operation failed and rollback could not be confirmed; retry and inspect persisted state.',
						0,
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserving the original internal exception.
						$error
					);
				}
				$this->publications->discard();
			} elseif ( null !== $after_success ) {
				$this->publish_or_defer( $after_success, $caller_owns );
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original internal exception.
			throw $error;
		}

		if ( $transactional ) {
			$this->publications->flush();
		}
		if ( null !== $after_success ) {
			$this->publish_or_defer( $after_success, $caller_owns );
		}

		return $result;
	}

	/**
	 * @param array<int, string> $tables Candidate mutation tables.
	 * @return array<int, string>
	 */
	private function validate_tables( wpdb $wpdb, array $tables ): array {
		$tables = array_values( array_unique( $tables ) );
		if ( array() === $tables ) {
			return array();
		}

		$properties   = get_object_vars( $wpdb );
		$prefix_value = $properties['prefix'] ?? null;
		$prefix       = is_string( $prefix_value ) ? $prefix_value : 'wp_';
		$termmeta     = $properties['termmeta'] ?? null;
		$allowed      = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			is_string( $termmeta ) ? $termmeta : $prefix . 'termmeta',
			$prefix . 'pwmlang_post_translations',
			$prefix . 'pwmlang_term_translations',
		);

		foreach ( $tables as $table ) {
			if ( ! in_array( $table, $allowed, true ) ) {
				throw new InvalidArgumentException( 'Transaction table is not allowlisted.' );
			}
		}

		return $tables;
	}

	private function execute_control( string $query ): int|bool {
		if ( null !== $this->query_executor ) {
			$result = ( $this->query_executor )( $query );

			return is_int( $result ) || is_bool( $result ) ? $result : false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed internal transaction-control statements only.
		return $this->wpdb->query( $query );
	}

	private function savepoint_name( string $name ): string {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $name ) ) {
			throw new InvalidArgumentException( 'Invalid transaction savepoint name.' );
		}

		return $name;
	}

	private function publish_or_defer( callable $callback, bool $caller_owns ): void {
		if ( $caller_owns ) {
			++self::$publication_sequence;
			$this->publications->defer_cache( 'mutation:' . self::$publication_sequence, $callback );
			return;
		}

		$callback();
	}

	private function assert_control( bool $succeeded, string $operation ): void {
		if ( ! $succeeded ) {
			throw new RuntimeException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal operation name.
				"Unable to {$operation} the database transaction; retry and inspect persisted state."
			);
		}
	}
}
