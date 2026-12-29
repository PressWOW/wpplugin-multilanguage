<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use InvalidArgumentException;
use mysqli;
use RuntimeException;
use Throwable;
use WeakMap;
use wpdb;

final class Transaction {

	private static int $publication_sequence = 0;
	/** @var WeakMap<wpdb, bool>|null */
	private static ?WeakMap $supports_in_transaction = null;
	/** @var WeakMap<wpdb, array<string, string>>|null */
	private static ?WeakMap $table_engines = null;
	/** @var array<int, string> */
	private array $tables;
	private After_Commit_Publications $publications;

	/** @param array<int, string> $tables */
	public function __construct( private wpdb $wpdb, array $tables = array(), private ?Closure $state_reader = null, private ?Closure $support_reader = null, ?After_Commit_Publications $publications = null, private ?Closure $query_executor = null ) {
		$this->tables       = $this->validate_tables( $wpdb, $tables );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this );
	}

	/** @param array<int, string> $tables */
	public function with_tables( array $tables, ?Closure $support_reader = null, ?After_Commit_Publications $publications = null ): self {
		return new self( $this->wpdb, $tables, $this->state_reader, $support_reader ?? $this->support_reader, $publications ?? $this->publications, $this->query_executor );
	}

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
		return $this->probe_without_errors(
			function ( string $previous_error ): bool {
				if ( false === $this->wpdb->query( 'SAVEPOINT pwmlang_tx_probe' ) ) {
					return false;
				}
				if ( false !== $this->wpdb->query( 'RELEASE SAVEPOINT pwmlang_tx_probe' ) ) {
					$this->wpdb->last_error = $previous_error;
					return true;
				}
				$dbh = $this->wpdb->__get( 'dbh' );
				if ( ( $dbh instanceof mysqli && 1305 === $dbh->errno ) || str_contains( strtolower( (string) $this->wpdb->last_error ), 'does not exist' ) ) {
					$this->wpdb->last_error = $previous_error;
				}
				return false;
			}
		);
	}

	public function supports_in_transaction_variable(): bool {
		self::$supports_in_transaction ??= new WeakMap();
		if ( isset( self::$supports_in_transaction[ $this->wpdb ] ) ) {
			return self::$supports_in_transaction[ $this->wpdb ];
		}
		return $this->probe_without_errors(
			function ( string $previous_error ): bool {
				$result = $this->wpdb->query( "SHOW SESSION VARIABLES LIKE 'in_transaction'" );
				if ( ! is_int( $result ) ) {
					return false;
				}
				$this->wpdb->last_error                       = $previous_error;
				self::$supports_in_transaction[ $this->wpdb ] = $result > 0;
				return $result > 0;
			}
		);
	}

	public function supports_transactions(): bool {
		if ( null !== $this->support_reader ) {
			return (bool) ( $this->support_reader )();
		}
		if ( array() === $this->tables ) {
			return false;
		}
		self::$table_engines ??= new WeakMap();
		$cached                = self::$table_engines[ $this->wpdb ] ?? array();
		$missing               = array_values( array_diff( $this->tables, array_keys( $cached ) ) );
		if ( array() !== $missing ) {
			$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared inline; placeholders match allowlisted table names.
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", ...$missing ), ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					if ( '' !== (string) ( $row['TABLE_NAME'] ?? '' ) && is_string( $row['ENGINE'] ?? null ) ) {
						$cached[ (string) $row['TABLE_NAME'] ] = strtolower( $row['ENGINE'] );
					}
				}
				self::$table_engines[ $this->wpdb ] = $cached;
			}
		}
		return array_all( $this->tables, static fn( string $table ): bool => 'innodb' === ( $cached[ $table ] ?? '' ) );
	}

	public function start(): bool {
		return $this->control( 'START TRANSACTION' );
	}
	public function commit(): bool {
		return $this->control( 'COMMIT' );
	}
	public function rollback(): bool {
		return $this->control( 'ROLLBACK' );
	}
	public function create_savepoint( string $name ): bool {
		return $this->control( 'SAVEPOINT ' . $this->savepoint_name( $name ) );
	}
	public function rollback_to_savepoint( string $name ): bool {
		return $this->control( 'ROLLBACK TO SAVEPOINT ' . $this->savepoint_name( $name ) );
	}
	public function release_savepoint( string $name ): bool {
		return $this->control( 'RELEASE SAVEPOINT ' . $this->savepoint_name( $name ) );
	}

	/**
	 * @template T
	 * @param callable(): T           $operation
	 * @param (callable(): void)|null $after_success
	 * @return T
	 */
	public function run( callable $operation, ?callable $after_success = null ): mixed {
		$supports      = $this->supports_transactions();
		$caller_owns   = $supports && $this->is_active();
		$transactional = $supports && ! $caller_owns;
		$this->assert_control( ! $transactional || $this->start(), 'Unable to start the database transaction; retry and inspect persisted state.' );
		try {
			$result = $operation();
			$this->assert_control( ! $transactional || $this->commit(), 'Unable to commit the database transaction; retry and inspect persisted state.' );
		} catch ( Throwable $error ) {
			if ( $transactional ) {
				$this->rollback_on_failure( $error, null, 'The database operation failed and rollback could not be confirmed; retry and inspect persisted state.' );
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
	 * @template T
	 * @param callable(): T    $operation
	 * @param callable(): void $on_rollback
	 * @param callable(): void $on_compensate
	 * @return T
	 */
	public function run_with_savepoint( string $savepoint, callable $operation, callable $on_rollback, callable $on_compensate ): mixed {
		$supports = $this->supports_transactions();
		$nested   = $supports && $this->is_active();
		$started  = $supports && ! $nested;
		$this->assert_control( ! $nested || $this->create_savepoint( $savepoint ), 'Unable to create the transaction savepoint.' );
		$this->assert_control( ! $started || $this->start(), 'Unable to start the database transaction.' );
		try {
			$result = $operation();
			$this->assert_control( ! $nested || $this->release_savepoint( $savepoint ), 'Unable to release the transaction savepoint.' );
			$this->assert_control( ! $started || $this->commit(), 'Unable to commit the database transaction.' );
			return $result;
		} catch ( Throwable $error ) {
			if ( $nested || $started ) {
				$this->rollback_on_failure( $error, $nested ? $savepoint : null, $nested ? 'The database operation failed and savepoint rollback could not be confirmed.' : 'The database operation failed and rollback could not be confirmed.' );
				$on_rollback();
			} else {
				$on_compensate();
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing original internal exception.
			throw $error;
		}
	}

	/** @param callable(string): bool $operation */
	private function probe_without_errors( callable $operation ): bool {
		$previous_suppress = $this->wpdb->suppress_errors( true );
		$previous_error    = $this->wpdb->last_error;
		try {
			return $operation( $previous_error );
		} finally {
			$this->wpdb->suppress_errors( $previous_suppress );
		}
	}
	private function rollback_on_failure( Throwable $error, ?string $savepoint, string $message ): void {
		$rolled = $this->probe_without_errors(
			function () use ( $savepoint ): bool {
				if ( null === $savepoint ) {
					return $this->rollback();
				}
				$ok = $this->rollback_to_savepoint( $savepoint );
				$this->release_savepoint( $savepoint );
				return $ok;
			}
		);
		if ( ! $rolled ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserving original internal exception.
			throw new RuntimeException( $message, 0, $error );
		}
	}
	/**
	 * @param array<int, string> $tables
	 * @return array<int, string>
	 */
	private function validate_tables( wpdb $wpdb, array $tables ): array {
		$tables = array_values( array_unique( $tables ) );
		if ( array() === $tables ) {
			return array();
		}
		$props    = get_object_vars( $wpdb );
		$prefix   = is_string( $props['prefix'] ?? null ) ? $props['prefix'] : 'wp_';
		$termmeta = is_string( $props['termmeta'] ?? null ) ? $props['termmeta'] : $prefix . 'termmeta';
		$allowed  = array( $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $termmeta, $prefix . 'pwmlang_post_translations', $prefix . 'pwmlang_term_translations' );
		if ( array() !== array_diff( $tables, $allowed ) ) {
			throw new InvalidArgumentException( 'Transaction table is not allowlisted.' );
		}
		return $tables;
	}
	private function control( string $query ): bool {
		if ( null !== $this->query_executor ) {
			$result = ( $this->query_executor )( $query );
			return ( is_int( $result ) || is_bool( $result ) ) && false !== $result;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed internal transaction-control statements only.
		return false !== $this->wpdb->query( $query );
	}
	private function savepoint_name( string $name ): string {
		return 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $name ) ? $name : throw new InvalidArgumentException( 'Invalid transaction savepoint name.' );
	}
	private function publish_or_defer( callable $callback, bool $caller_owns ): void {
		if ( $caller_owns ) {
			$this->publications->defer_cache( 'mutation:' . ( ++self::$publication_sequence ), $callback );
			return;
		}
		$callback();
	}
	private function assert_control( bool $succeeded, string $message ): void {
		if ( ! $succeeded ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal control message.
			throw new RuntimeException( $message );
		}
	}
}
