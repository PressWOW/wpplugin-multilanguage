<?php
/**
 * Synchronization target atomicity tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use RuntimeException;
use wpdb;

final class Sync_Target_Mutation_Boundary_Test extends TestCase {
	public function test_multiple_reservations_are_acquired_as_one_global_sorted_union(): void {
		$database = $this->database();
		$first    = $this->reservation_adapter(
			'first-before',
			array( array( 'snapshot' => 'first-before', 'keys' => array( 'term:90', 'post:17:alpha', 'term:20' ) ) )
		);
		$second   = $this->reservation_adapter(
			'second-before',
			array( array( 'snapshot' => 'second-before', 'keys' => array( 'term:80', 'post:17:beta', 'term:10' ) ) )
		);
		$fields   = array(
			'first'  => $this->definition( 'first', $first ),
			'second' => $this->definition( 'second', $second ),
		);
		$engine   = $this->engine(
			$database,
			new Transaction( $database, array( $database->posts ), support_reader: static fn(): bool => false )
		);

		$engine->run_target_mutation(
			17,
			$fields,
			array( 'first' => 'first-after', 'second' => 'second-after' ),
			static function () use ( $fields ): void {
				$fields['first']->write( 17, 'first-after' );
				$fields['second']->write( 17, 'second-after' );
			}
		);

		$keys = array( 'post:17:alpha', 'post:17:beta', 'term:10', 'term:20', 'term:80', 'term:90' );
		self::assertSame(
			array_map( static fn( string $key ): string => 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 ), $keys ),
			array_slice( $database->lock_names, 0, 6 ),
			'Every taxonomy definition must contribute to one sorted acquisition before activation.'
		);
		self::assertSame( 'first-after', $first->value );
		self::assertSame( 'second-after', $second->value );
	}

	public function test_stale_discovery_releases_and_retries_the_complete_union(): void {
		$database = $this->database();
		$adapter  = $this->reservation_adapter(
			'before',
			array(
				array( 'snapshot' => 'before-v1', 'keys' => array( 'post:23:category', 'term:41' ) ),
				array( 'snapshot' => 'before-v2', 'keys' => array( 'post:23:category', 'term:42' ) ),
			)
		);
		$field    = $this->definition( 'assignment', $adapter );
		$engine   = $this->engine(
			$database,
			new Transaction( $database, array( $database->posts ), support_reader: static fn(): bool => false )
		);

		$engine->run_target_mutation(
			23,
			array( 'assignment' => $field ),
			array( 'assignment' => 'after' ),
			static function () use ( $field ): void {
				$field->write( 23, 'after' );
			}
		);

		self::assertGreaterThanOrEqual( 4, $adapter->preparations );
		self::assertSame( 'after', $adapter->value );
		self::assertSame( 8, count( $database->lock_names ), 'The stale union must be fully released before the authoritative union is retried and released.' );
	}

	public function test_non_transactional_failure_compensates_every_selected_field_in_reverse_order(): void {
		$database = $this->database();
		$writes   = array();
		$first    = $this->adapter( 'first-before', false, $writes, 'first' );
		$second   = $this->adapter( 'second-before', true, $writes, 'second' );
		$fields   = array(
			'first'  => $this->definition( 'first', $first ),
			'second' => $this->definition( 'second', $second ),
		);
		$engine   = $this->engine(
			$database,
			new Transaction( $database, array( $database->posts ), support_reader: static fn(): bool => false )
		);

		try {
			$engine->run_target_mutation(
				17,
				$fields,
				array( 'first' => 'first-after', 'second' => 'second-after' ),
				static function () use ( $fields ): void {
					$fields['first']->write( 17, 'first-after' );
					$fields['second']->write( 17, 'second-after' );
				}
			);
			self::fail( 'The deterministic second-field failure must escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'second failed', $error->getMessage() );
		}

		self::assertSame( 'first-before', $first->value );
		self::assertSame( 'second-before', $second->value );
		self::assertSame(
			array(
				'first:first-after',
				'second:second-after',
				'second:second-before',
				'first:first-before',
			),
			$writes
		);
	}

	public function test_caller_transaction_failure_rolls_back_to_its_target_savepoint(): void {
		$database = $this->database();
		$writes   = array();
		$first    = $this->adapter( 'first-before', false, $writes, 'first' );
		$second   = $this->adapter( 'second-before', true, $writes, 'second' );
		$fields   = array(
			'first'  => $this->definition( 'first', $first ),
			'second' => $this->definition( 'second', $second ),
		);
		$queries  = array();
		$engine   = $this->engine(
			$database,
			new Transaction(
				$database,
				array( $database->posts ),
				state_reader: static fn(): bool => true,
				support_reader: static fn(): bool => true,
				query_executor: static function ( string $query ) use ( &$queries, $first, $second ): int {
					$queries[] = $query;
					if ( str_starts_with( $query, 'ROLLBACK TO SAVEPOINT ' ) ) {
						$first->value  = 'first-before';
						$second->value = 'second-before';
					}

					return 1;
				}
			)
		);

		try {
			$engine->run_target_mutation(
				29,
				$fields,
				array( 'first' => 'first-after', 'second' => 'second-after' ),
				static function () use ( $fields ): void {
					$fields['first']->write( 29, 'first-after' );
					$fields['second']->write( 29, 'second-after' );
				}
			);
			self::fail( 'The deterministic second-field failure must escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'second failed', $error->getMessage() );
		}

		self::assertSame( 'first-before', $first->value );
		self::assertSame( 'second-before', $second->value );
		self::assertCount( 3, $queries );
		self::assertStringStartsWith( 'SAVEPOINT pwmlang_sync_target_', $queries[0] );
		self::assertStringStartsWith( 'ROLLBACK TO SAVEPOINT pwmlang_sync_target_', $queries[1] );
		self::assertStringStartsWith( 'RELEASE SAVEPOINT pwmlang_sync_target_', $queries[2] );
		self::assertSame( array( 'first:first-after', 'second:second-after' ), $writes, 'Confirmed rollback must not replay field hooks through compensation writes.' );
		self::assertSame( 1, $first->invalidations );
		self::assertSame( 1, $second->invalidations );
	}

	public function test_plugin_owned_transaction_failure_rolls_back_without_compensation_writes(): void {
		$database = $this->database();
		$writes   = array();
		$first    = $this->adapter( 'first-before', false, $writes, 'first' );
		$second   = $this->adapter( 'second-before', true, $writes, 'second' );
		$fields   = array(
			'first'  => $this->definition( 'first', $first ),
			'second' => $this->definition( 'second', $second ),
		);
		$queries  = array();
		$engine   = $this->engine(
			$database,
			new Transaction(
				$database,
				array( $database->posts ),
				state_reader: static fn(): bool => false,
				support_reader: static fn(): bool => true,
				query_executor: static function ( string $query ) use ( &$queries, $first, $second ): int {
					$queries[] = $query;
					if ( 'ROLLBACK' === $query ) {
						$first->value  = 'first-before';
						$second->value = 'second-before';
					}

					return 1;
				}
			)
		);

		try {
			$engine->run_target_mutation(
				31,
				$fields,
				array( 'first' => 'first-after', 'second' => 'second-after' ),
				static function () use ( $fields ): void {
					$fields['first']->write( 31, 'first-after' );
					$fields['second']->write( 31, 'second-after' );
				}
			);
			self::fail( 'The deterministic second-field failure must escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'second failed', $error->getMessage() );
		}

		self::assertSame( 'first-before', $first->value );
		self::assertSame( 'second-before', $second->value );
		self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $queries );
		self::assertSame( array( 'first:first-after', 'second:second-after' ), $writes );
		self::assertSame( 1, $first->invalidations );
		self::assertSame( 1, $second->invalidations );
	}

	private function engine( wpdb $database, Transaction $transaction ): Sync_Engine {
		$settings   = new Settings_Repository( $database );
		$group_lock = new Group_Lock( $database, $transaction );
		$versions   = new Cache_Versions();

		return new Sync_Engine(
			new Sync_Plan( new Field_Registry( $database, new Term_Identity_Reader( $database ) ), $settings ),
			new Post_Translation_Repository( $database, $group_lock, $versions ),
			new Term_Translation_Repository( $database, $group_lock, $versions ),
			new Language_Catalog(
				new Language_Validator(
					new Flag_Registry(),
					static fn( string $value ): string => $value,
					static fn( string $value ): string => $value
				),
				$settings
			),
			new Language_Availability( $settings ),
			$group_lock,
			$database,
			$transaction
		);
	}

	/** @param array<int, string> $writes */
	private function adapter( string $initial, bool $fail_once, array &$writes, string $name ): object {
		return new class($initial, $fail_once, $writes, $name) {
			public int $invalidations = 0;

			/** @param array<int, string> $writes */
			public function __construct(
				public string $value,
				private bool $fail_once,
				private array &$writes,
				private string $name
			) {}

			public function read( int $object_id ): string {
				unset( $object_id );

				return $this->value;
			}

			public function write( int $object_id, mixed $value ): void {
				unset( $object_id );
				$this->value    = (string) $value;
				$this->writes[] = $this->name . ':' . $this->value;
				if ( $this->fail_once ) {
					$this->fail_once = false;
					throw new RuntimeException( $this->name . ' failed' );
				}
			}

			public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
				unset( $object_id, $snapshot );
				++$this->invalidations;
			}
		};
	}

	private function definition( string $key, object $adapter ): Field_Definition {
		return new Field_Definition( 'post', $key, $key, $adapter, true, true );
	}

	/** @param array<int, array{snapshot: string, keys: array<int, string>}> $plans */
	private function reservation_adapter( string $initial, array $plans ): object {
		return new class($initial, $plans) {
			public int $preparations = 0;

			/** @param array<int, array{snapshot: string, keys: array<int, string>}> $plans */
			public function __construct( public string $value, private array $plans ) {}

			public function read( int $object_id ): string {
				unset( $object_id );

				return $this->value;
			}

			public function write( int $object_id, mixed $value ): void {
				unset( $object_id );
				$this->value = (string) $value;
			}

			/** @return array{snapshot: string, keys: array<int, string>} */
			public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
				unset( $object_id, $planned_value );
				$index = min( $this->preparations, count( $this->plans ) - 1 );
				++$this->preparations;

				return $this->plans[ $index ];
			}

			/** @param array<int, string> $keys */
			public function activate_snapshot_reservation( int $object_id, array $keys ): void {
				unset( $object_id, $keys );
			}

			public function release_snapshot( int $object_id, mixed $snapshot ): void {
				unset( $object_id, $snapshot );
			}
		};
	}

	private function database(): wpdb {
		return new class() extends wpdb {
			/** @var array<int, string> */
			public array $lock_names = array();

			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $terms              = 'wp_terms';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $term_relationships = 'wp_term_relationships';
			public $termmeta           = 'wp_termmeta';
			public $prefix             = 'wp_';

			public function __construct() {}

			public function prepare( $query, ...$args ) {
				if ( str_contains( (string) $query, 'GET_LOCK' ) || str_contains( (string) $query, 'RELEASE_LOCK' ) ) {
					$this->lock_names[] = (string) ( $args[0] ?? '' );
				}

				return (string) $query;
			}

			public function get_var( $query = null, $x = 0, $y = 0 ) {
				unset( $query, $x, $y );

				return '1';
			}
		};
	}
}
