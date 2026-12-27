<?php
/**
 * Focused transaction infrastructure tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use RuntimeException;
use wpdb;

/** Verifies transaction state detection, support checks, control statements, and deferred publications. */
final class Transaction_Infrastructure_Test extends TestCase {

	public function test_publication_waits_for_the_transaction_state_to_confirm_commit(): void {
		$database    = $this->database();
		$active      = true;
		$transaction = new Transaction(
			$database,
			state_reader: static function () use ( &$active ): bool {
				return $active;
			}
		);
		$queue       = new After_Commit_Publications( $database, $transaction );
		$events      = array();

		$queue->defer_semantic(
			'event',
			static function () use ( &$events ): void {
				$events[] = 'published';
			}
		);

		try {
			$queue->flush();
			self::fail( 'An active transaction must not publish callbacks.' );
		} catch ( RuntimeException ) {
			self::assertSame( 1, $queue->pending() );
		}

		$active = false;
		$queue->flush();

		self::assertSame( array( 'published' ), $events );
		self::assertSame( 0, $queue->pending() );
	}

	public function test_rollback_discards_publication_and_runs_completion_cleanup(): void {
		$database    = $this->database();
		$transaction = new Transaction(
			$database,
			state_reader: static fn(): bool => true
		);
		$queue       = new After_Commit_Publications( $database, $transaction );
		$events      = array();

		$queue->defer_durability(
			'state',
			static function () use ( &$events ): void {
				$events[] = 'published';
			},
			static function () use ( &$events ): void {
				$events[] = 'cleaned';
			}
		);
		$queue->discard();

		self::assertSame( array( 'cleaned' ), $events );
	}

	public function test_checkpoint_rollback_discards_only_nested_callbacks(): void {
		$database    = $this->database();
		$active      = true;
		$transaction = new Transaction(
			$database,
			state_reader: static function () use ( &$active ): bool {
				return $active;
			}
		);
		$queue       = new After_Commit_Publications( $database, $transaction );
		$events      = array();
		$queue->defer_semantic(
			'outer-before',
			static function () use ( &$events ): void {
				$events[] = 'outer-before';
			}
		);
		$checkpoint = $queue->checkpoint();
		$queue->defer_semantic(
			'replacement',
			static function () use ( &$events ): void {
				$events[] = 'replacement';
			},
			static function () use ( &$events ): void {
				$events[] = 'replacement-cleaned';
			}
		);

		$queue->rollback_to_checkpoint( $checkpoint );
		$queue->defer_semantic(
			'outer-after',
			static function () use ( &$events ): void {
				$events[] = 'outer-after';
			}
		);
		$active = false;
		$queue->flush();

		self::assertSame( array( 'replacement-cleaned', 'outer-before', 'outer-after' ), $events );
	}

	public function test_checkpoint_success_retains_nested_callbacks(): void {
		$database    = $this->database();
		$active      = true;
		$transaction = new Transaction(
			$database,
			state_reader: static function () use ( &$active ): bool {
				return $active;
			}
		);
		$queue       = new After_Commit_Publications( $database, $transaction );
		$events      = array();
		$queue->defer_semantic(
			'outer',
			static function () use ( &$events ): void {
				$events[] = 'outer';
			}
		);
		$queue->checkpoint();
		$queue->defer_semantic(
			'replacement',
			static function () use ( &$events ): void {
				$events[] = 'replacement';
			}
		);

		$active = false;
		$queue->flush();

		self::assertSame( array( 'outer', 'replacement' ), $events );
	}

	public function test_support_detection_and_control_have_separate_test_seams(): void {
		$database    = $this->database();
		$queries     = array();
		$transaction = new Transaction(
			$database,
			array( 'wp_posts' ),
			support_reader: static fn(): bool => true,
			query_executor: static function ( string $query ) use ( &$queries ): int {
				$queries[] = $query;
				return 1;
			}
		);

		self::assertTrue( $transaction->supports_transactions() );
		self::assertTrue( $transaction->start() );
		self::assertTrue( $transaction->create_savepoint( 'pwmlang_test' ) );
		self::assertTrue( $transaction->rollback_to_savepoint( 'pwmlang_test' ) );
		self::assertTrue( $transaction->release_savepoint( 'pwmlang_test' ) );
		self::assertTrue( $transaction->commit() );
		self::assertSame(
			array(
				'START TRANSACTION',
				'SAVEPOINT pwmlang_test',
				'ROLLBACK TO SAVEPOINT pwmlang_test',
				'RELEASE SAVEPOINT pwmlang_test',
				'COMMIT',
			),
			$queries
		);
	}

	public function test_transaction_caches_mariadb_probe_and_reads_in_transaction(): void {
		$database = new class() extends wpdb {
			/** @var array<int, string> */
			public $queries = array();

			/** @var string */
			public $last_error = '';

			/** @var object|null */
			protected $dbh = null;

			public bool $in_tx = true;

			public function __construct() {}

			public function suppress_errors( $suppress = true ) {
				unset( $suppress );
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
				return "SHOW SESSION VARIABLES LIKE 'in_transaction'" === $query ? 1 : 0;
			}

			public function get_var( $query = null, $x = 0, $y = 0 ) {
				$this->queries[] = (string) $query;
				return 'SELECT @@session.in_transaction' === $query ? ( $this->in_tx ? '1' : '0' ) : null;
			}
		};

		$transaction = new Transaction( $database );

		self::assertTrue( $transaction->supports_in_transaction_variable() );
		self::assertTrue( $transaction->is_active() );
		$database->in_tx = false;
		self::assertFalse( $transaction->is_active() );
		self::assertSame(
			array(
				"SHOW SESSION VARIABLES LIKE 'in_transaction'",
				'SELECT @@session.in_transaction',
				'SELECT @@session.in_transaction',
			),
			$database->queries
		);
	}

	public function test_transaction_falls_back_to_savepoint_and_autocommit_on_mysql8(): void {
		$database = new class() extends wpdb {
			/** @var array<int, string> */
			public $queries = array();

			/** @var string */
			public $last_error = '';

			/** @var object|null */
			protected $dbh = null;

			public int $autocommit = 1;

			public bool $in_tx = false;

			public function __construct() {}

			public function suppress_errors( $suppress = true ) {
				unset( $suppress );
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
					return 0;
				}
				if ( 'SAVEPOINT pwmlang_tx_probe' === $query ) {
					return 0;
				}
				if ( 'RELEASE SAVEPOINT pwmlang_tx_probe' === $query ) {
					if ( ! $this->in_tx ) {
						$this->last_error = 'SAVEPOINT pwmlang_tx_probe does not exist';
						return false;
					}
					return 0;
				}
				return 0;
			}

			public function get_var( $query = null, $x = 0, $y = 0 ) {
				$this->queries[] = (string) $query;
				return 'SELECT @@session.autocommit' === $query ? (string) $this->autocommit : null;
			}
		};

		$transaction = new Transaction( $database );

		self::assertFalse( $transaction->supports_in_transaction_variable() );
		self::assertFalse( $transaction->is_active() );
		self::assertSame( '', $database->last_error );

		$database->in_tx = true;
		self::assertTrue( $transaction->is_active() );

		$database->in_tx      = false;
		$database->autocommit = 0;
		self::assertTrue( $transaction->is_active() );
		self::assertSame(
			1,
			count(
				array_filter(
					$database->queries,
					static fn( string $q ): bool => "SHOW SESSION VARIABLES LIKE 'in_transaction'" === $q
				)
			)
		);
	}

	private function database(): wpdb {
		return new class() extends wpdb {
			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $terms              = 'wp_terms';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $term_relationships = 'wp_term_relationships';
			public $prefix             = 'wp_';

			public function __construct() {}
		};
	}
}
