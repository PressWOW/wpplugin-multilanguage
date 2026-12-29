<?php
/**
 * Focused transaction infrastructure tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use Closure;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use RuntimeException;
use wpdb;

final class Transaction_Infrastructure_Test extends TestCase {
	public function test_publication_waits_for_the_transaction_state_to_confirm_commit(): void {
		$active = true;
		$events = array();
		$queue  = $this->queue( $active );
		$queue->defer_semantic( 'event', $this->record( $events, 'published' ) );
		try {
			$queue->flush();
			self::fail( 'An active transaction must not publish callbacks.' );
		} catch ( RuntimeException ) {
			self::assertSame( 1, $queue->pending() );
		}

		$active = false;
		$queue->flush();
		self::assertSame( array( array( 'published' ), 0 ), array( $events, $queue->pending() ) );
	}

	public function test_rollback_discards_publication_and_runs_completion_cleanup(): void {
		$active = true;
		$events = array();
		$queue  = $this->queue( $active );
		$queue->defer_durability( 'state', $this->record( $events, 'published' ), $this->record( $events, 'cleaned' ) );
		$queue->discard();

		self::assertSame( array( 'cleaned' ), $events );
	}

	public function test_checkpoint_handles_nested_callbacks(): void {
		foreach ( array( array( true, array( 'replacement-cleaned', 'outer-before', 'outer-after' ) ), array( false, array( 'outer-before', 'replacement' ) ) ) as $case ) {
			$active = true;
			$events = array();
			$queue  = $this->queue( $active );
			$queue->defer_semantic( 'outer-before', $this->record( $events, 'outer-before' ) );
			$checkpoint = $queue->checkpoint();
			$queue->defer_semantic( 'replacement', $this->record( $events, 'replacement' ), $case[0] ? $this->record( $events, 'replacement-cleaned' ) : null );
			if ( $case[0] ) {
				$queue->rollback_to_checkpoint( $checkpoint );
				$queue->defer_semantic( 'outer-after', $this->record( $events, 'outer-after' ) );
			}
			$active = false;
			$queue->flush();
			self::assertSame( $case[1], $events );
		}
	}

	public function test_support_detection_and_control_have_separate_test_seams(): void {
		$queries     = array();
		$transaction = new Transaction(
			$this->probe_database( false ),
			array( 'wp_posts' ),
			support_reader: static fn(): bool => true,
			query_executor: static function ( string $query ) use ( &$queries ): int {
				$queries[] = $query;
				return 1;
			}
		);

		self::assertSame( array_fill( 0, 6, true ), array( $transaction->supports_transactions(), $transaction->start(), $transaction->create_savepoint( 'pwmlang_test' ), $transaction->rollback_to_savepoint( 'pwmlang_test' ), $transaction->release_savepoint( 'pwmlang_test' ), $transaction->commit() ) );
		self::assertSame( array( 'START TRANSACTION', 'SAVEPOINT pwmlang_test', 'ROLLBACK TO SAVEPOINT pwmlang_test', 'RELEASE SAVEPOINT pwmlang_test', 'COMMIT' ), $queries );
	}

	public function test_transaction_caches_mariadb_probe_and_reads_in_transaction(): void {
		$database        = $this->probe_database( true );
		$database->in_tx = true;
		$transaction     = new Transaction( $database );

		self::assertSame( array( true, true ), array( $transaction->supports_in_transaction_variable(), $transaction->is_active() ) );
		$database->in_tx = false;
		self::assertFalse( $transaction->is_active() );
		self::assertSame( array( "SHOW SESSION VARIABLES LIKE 'in_transaction'", 'SELECT @@session.in_transaction', 'SELECT @@session.in_transaction' ), $database->queries );
	}

	public function test_transaction_falls_back_to_savepoint_and_autocommit_on_mysql8(): void {
		$database    = $this->probe_database( false );
		$transaction = new Transaction( $database );

		self::assertSame( array( false, false, '' ), array( $transaction->supports_in_transaction_variable(), $transaction->is_active(), $database->last_error ) );
		$database->in_tx = true;
		self::assertTrue( $transaction->is_active() );
		$database->in_tx      = false;
		$database->autocommit = 0;
		self::assertTrue( $transaction->is_active() );
		self::assertCount( 1, array_filter( $database->queries, static fn( string $q ): bool => "SHOW SESSION VARIABLES LIKE 'in_transaction'" === $q ) );
	}

	private function queue( bool &$active ): After_Commit_Publications {
		$database = $this->probe_database( false );
		return new After_Commit_Publications(
			$database,
			new Transaction(
				$database,
				state_reader: static function () use ( &$active ): bool {
					return $active;
				}
			)
		);
	}

	/**
	 * @param array<int, string> $events
	 * @return Closure(): void
	 */
	private function record( array &$events, string $label ): Closure {
		return static function () use ( &$events, $label ): void {
			$events[] = $label;
		};
	}

	private function probe_database( bool $mariadb ): wpdb {
		return new class( $mariadb ) extends wpdb {
			/** @var array<int, string> */
			public $queries        = array();
			public $last_error     = '';
			public $posts          = 'wp_posts';
			public $prefix         = 'wp_';
			public int $autocommit = 1;
			public bool $in_tx     = false;
			/** @var object|null */
			protected $dbh = null;

			public function __construct( private bool $mariadb ) {}
			public function suppress_errors( $suppress = true ) {
				return false;
			}
			/**
			 * @param string $name Property name.
			 * @return mixed
			 */
			public function __get( $name ) {
				return property_exists( $this, $name ) ? $this->$name : null;
			}
			public function query( $query ) {
				$this->queries[] = (string) $query;
				if ( "SHOW SESSION VARIABLES LIKE 'in_transaction'" === $query ) {
					return $this->mariadb ? 1 : 0;
				}
				if ( 'RELEASE SAVEPOINT pwmlang_tx_probe' === $query && ! $this->in_tx ) {
					$this->last_error = 'SAVEPOINT pwmlang_tx_probe does not exist';
					return false;
				}
				return 0;
			}
			public function get_var( $query = null, $x = 0, $y = 0 ) {
				$this->queries[] = (string) $query;
				if ( $this->mariadb && 'SELECT @@session.in_transaction' === $query ) {
					return $this->in_tx ? '1' : '0';
				}
				return 'SELECT @@session.autocommit' === $query ? (string) $this->autocommit : null;
			}
		};
	}
}
