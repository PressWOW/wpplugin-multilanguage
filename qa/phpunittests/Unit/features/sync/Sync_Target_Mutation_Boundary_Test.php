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
use PressWOW\MultiLanguage\Sync\Adapters\Cache_Invalidating_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Reservable_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use RuntimeException;
use wpdb;

final class Sync_Target_Mutation_Boundary_Test extends TestCase {
	public function test_multiple_reservations_are_acquired_as_one_global_sorted_union(): void {
		$database = $this->database();
		$first    = $this->reservation_adapter( 'first-before', array( array( 'first-before', array( 'term:90', 'post:17:alpha', 'term:20' ) ) ) );
		$second   = $this->reservation_adapter( 'second-before', array( array( 'second-before', array( 'term:80', 'post:17:beta', 'term:10' ) ) ) );

		$this->run_two_fields( $this->engine( $database ), 17, $first, $second );

		$keys = array( 'post:17:alpha', 'post:17:beta', 'term:10', 'term:20', 'term:80', 'term:90' );
		self::assertSame( array_map( static fn( string $key ): string => 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 ), $keys ), array_slice( $database->lock_names, 0, 6 ), 'Every taxonomy definition must contribute to one sorted acquisition before activation.' );
		self::assertSame( array( 'first-after', 'second-after' ), array( $first->value, $second->value ) );
	}

	public function test_stale_discovery_releases_and_retries_the_complete_union(): void {
		$database = $this->database();
		$adapter  = $this->reservation_adapter( 'before', array( array( 'before-v1', array( 'post:23:category', 'term:41' ) ), array( 'before-v2', array( 'post:23:category', 'term:42' ) ) ) );
		$field    = $this->definition( 'assignment', $adapter );

		$this->engine( $database )->run_target_mutation(
			23,
			array( 'assignment' => $field ),
			array( 'assignment' => 'after' ),
			static function () use ( $field ): void {
				$field->write( 23, 'after' );
			}
		);

		self::assertGreaterThanOrEqual( 4, $adapter->preparations );
		self::assertSame( 'after', $adapter->value );
		self::assertCount( 8, $database->lock_names, 'The stale union must be fully released before the authoritative union is retried and released.' );
	}

	/**
	 * @dataProvider failure_recovery_provider
	 *
	 * @param array<int, string> $expected_writes
	 * @param array<int, string> $expected_query_prefixes
	 */
	public function test_second_field_failure_recovers_atomically( int $post_id, bool $tx_supported, bool $caller_active, string $rollback_prefix, array $expected_writes, array $expected_query_prefixes, int $expected_invalidations ): void {
		$database = $this->database();
		$writes   = array();
		$queries  = array();
		$first    = $this->adapter( 'first-before', false, $writes, 'first' );
		$second   = $this->adapter( 'second-before', true, $writes, 'second' );
		$executor = $tx_supported ? static function ( string $query ) use ( &$queries, $first, $second, $rollback_prefix ): int {
			$queries[] = $query;
			if ( str_starts_with( $query, $rollback_prefix ) ) {
				$first->value  = 'first-before';
				$second->value = 'second-before';
			}
			return 1;
		} : null;
		$engine   = $this->engine( $database, new Transaction( $database, array( $database->posts ), state_reader: $tx_supported ? static fn(): bool => $caller_active : null, support_reader: static fn(): bool => $tx_supported, query_executor: $executor ) );

		try {
			$this->run_two_fields( $engine, $post_id, $first, $second );
			self::fail( 'The deterministic second-field failure must escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'second failed', $error->getMessage() );
		}

		self::assertSame( array( 'first-before', 'second-before' ), array( $first->value, $second->value ) );
		self::assertSame( $expected_writes, $writes );
		self::assertCount( count( $expected_query_prefixes ), $queries );
		foreach ( $expected_query_prefixes as $index => $prefix ) {
			self::assertStringStartsWith( $prefix, $queries[ $index ] );
		}
		if ( $expected_invalidations > 0 ) {
			self::assertSame( array( $expected_invalidations, $expected_invalidations ), array( $first->invalidations, $second->invalidations ) );
		}
	}

	/** @return array<string, array{int, bool, bool, string, array<int, string>, array<int, string>, int}> */
	public function failure_recovery_provider(): array {
		return array(
			'non-transactional reverses writes'   => array( 17, false, false, '', array( 'first:first-after', 'second:second-after', 'second:second-before', 'first:first-before' ), array(), 0 ),
			'caller transaction uses savepoint'   => array( 29, true, true, 'ROLLBACK TO SAVEPOINT ', array( 'first:first-after', 'second:second-after' ), array( 'SAVEPOINT pwmlang_sync_target_', 'ROLLBACK TO SAVEPOINT pwmlang_sync_target_', 'RELEASE SAVEPOINT pwmlang_sync_target_' ), 1 ),
			'plugin transaction rolls back clean' => array( 31, true, false, 'ROLLBACK', array( 'first:first-after', 'second:second-after' ), array( 'START TRANSACTION', 'ROLLBACK' ), 1 ),
		);
	}

	private function run_two_fields( Sync_Engine $engine, int $post_id, Field_Adapter $first, Field_Adapter $second ): void {
		$fields = array_combine( array( 'first', 'second' ), array( $this->definition( 'first', $first ), $this->definition( 'second', $second ) ) );
		$engine->run_target_mutation(
			$post_id,
			$fields,
			array_combine( array( 'first', 'second' ), array( 'first-after', 'second-after' ) ),
			static function () use ( $fields, $post_id ): void {
				$fields['first']->write( $post_id, 'first-after' );
				$fields['second']->write( $post_id, 'second-after' );
			}
		);
	}

	private function engine( wpdb $database, ?Transaction $transaction = null ): Sync_Engine {
		$transaction ??= new Transaction( $database, array( $database->posts ), support_reader: static fn(): bool => false );
		$settings      = new Settings_Repository( $database );
		$group_lock    = new Group_Lock( $database, $transaction );
		$versions      = new Cache_Versions();
		$identity      = static fn( string $value ): string => $value;

		return new Sync_Engine( new Sync_Plan( new Field_Registry( $database, new Term_Identity_Reader( $database ) ), $settings ), new Post_Translation_Repository( $database, $group_lock, $versions ), new Term_Translation_Repository( $database, $group_lock, $versions ), new Language_Catalog( new Language_Validator( new Flag_Registry(), $identity, $identity ), $settings ), new Language_Availability( $settings ), $group_lock, $database, $transaction );
	}

	/** @param array<int, string> $writes */
	private function adapter( string $initial, bool $fail_once, array &$writes, string $name ): Cache_Invalidating_Adapter {
		return new class( $initial, $fail_once, $writes, $name ) implements Cache_Invalidating_Adapter {
			public int $invalidations = 0;
			/** @param array<int, string> $writes */
			public function __construct( public string $value, private bool $fail_once, private array &$writes, private string $name ) {}
			public function read( int $object_id ): string {
				return $this->value;
			}
			public function write( int $object_id, mixed $value ): void {
				$this->value    = (string) $value;
				$this->writes[] = $this->name . ':' . $this->value;
				if ( $this->fail_once ) {
					$this->fail_once = false;
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Pure PHP unit test fixture exception.
					throw new RuntimeException( $this->name . ' failed' );
				}
			}
			public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
				++$this->invalidations;
			}
		};
	}

	private function definition( string $key, Field_Adapter $adapter ): Field_Definition {
		return new Field_Definition( 'post', $key, $key, $adapter, true, true );
	}

	/** @param array<int, array{0: string, 1: array<int, string>}> $plans */
	private function reservation_adapter( string $initial, array $plans ): Reservable_Adapter {
		return new class( $initial, $plans ) implements Reservable_Adapter {
			public int $preparations = 0;
			/** @param array<int, array{0: string, 1: array<int, string>}> $plans */
			public function __construct( public string $value, private array $plans ) {}
			public function read( int $object_id ): string {
				return $this->value;
			}
			public function write( int $object_id, mixed $value ): void {
				$this->value = (string) $value;
			}
			public function snapshot( int $object_id ): string {
				return $this->read( $object_id );
			}
			public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
				return $this->read( $object_id ) === $snapshot;
			}
			public function restore( int $object_id, mixed $snapshot ): void {
				$this->write( $object_id, $snapshot );
			}
			public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {}
			/** @return array{snapshot: string, keys: array<int, string>} */
			public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
				return array_combine( array( 'snapshot', 'keys' ), $this->plans[ min( $this->preparations++, count( $this->plans ) - 1 ) ] );
			}
			/** @param array<int, string> $keys */
			public function activate_snapshot_reservation( int $object_id, array $keys ): void {}
			public function release_snapshot( int $object_id, mixed $snapshot ): void {}
		};
	}

	private function database(): wpdb {
		return new class() extends wpdb {
			/** @var array<int, string> */
			public array $lock_names   = array();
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
				return '1';
			}
		};
	}
}
