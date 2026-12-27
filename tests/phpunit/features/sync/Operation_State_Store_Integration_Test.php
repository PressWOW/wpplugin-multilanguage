<?php
/**
 * Synchronization operation-state store integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

/**
 * Verifies durable synchronization-state persistence on Sync_Engine.
 */
final class Operation_State_Store_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Sync_Engine::OPTION );
	}

	public function tear_down(): void {
		delete_option( Sync_Engine::OPTION );
		parent::tear_down();
	}

	public function test_operations_round_trip_without_autoloading(): void {
		global $wpdb;

		$engine    = $this->engine( $wpdb );
		$operation = $this->operation( 'operation-a', 10 );

		$engine->store_operation_state( $operation );

		self::assertSame( $operation, $engine->all_operation_states()['operation-a'] );
		self::assertSame(
			'off',
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT autoload FROM %i WHERE option_name = %s',
					$wpdb->options,
					Sync_Engine::OPTION
				)
			)
		);
	}

	public function test_store_retains_only_the_25_newest_operations(): void {
		global $wpdb;

		$engine = $this->engine( $wpdb );
		for ( $index = 1; $index <= 30; ++$index ) {
			$engine->store_operation_state( $this->operation( 'operation-' . $index, $index ) );
		}

		$operations = $engine->all_operation_states();
		self::assertCount( 25, $operations );
		self::assertArrayNotHasKey( 'operation-5', $operations );
		self::assertArrayHasKey( 'operation-6', $operations );
		self::assertArrayHasKey( 'operation-30', $operations );
	}

	public function test_inherited_transaction_respects_rollback_and_commit_outcomes(): void {
		global $wpdb;

		$engine = $this->engine( $wpdb );
		$engine->store_operation_state( $this->operation( 'base', 1 ) );

		$wpdb->query( 'START TRANSACTION' );
		try {
			$engine->with_transaction_context(
				function () use ( $engine ): void {
					$engine->store_operation_state( $this->operation( 'rolled-back', 2 ) );
				}
			);
			self::assertArrayHasKey( 'rolled-back', $engine->all_operation_states() );
		} finally {
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
		}
		self::assertArrayNotHasKey( 'rolled-back', $engine->all_operation_states() );

		$wpdb->query( 'START TRANSACTION' );
		$engine->with_transaction_context(
			function () use ( $engine ): void {
				$engine->store_operation_state( $this->operation( 'committed', 3 ) );
			}
		);
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );

		self::assertArrayHasKey( 'committed', $engine->all_operation_states() );
	}

	private function engine( wpdb $wpdb ): Sync_Engine {
		$settings   = new Settings_Repository( $wpdb );
		$group_lock = new Group_Lock( $wpdb );
		$versions   = new Cache_Versions();

		return new Sync_Engine(
			new Sync_Plan( new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ) ), $settings ),
			new Post_Translation_Repository( $wpdb, $group_lock, $versions ),
			new Term_Translation_Repository( $wpdb, $group_lock, $versions ),
			new Language_Catalog( new Language_Validator( new Flag_Registry() ), $settings ),
			new Language_Availability( $settings ),
			$group_lock,
			$wpdb
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function operation( string $id, int $created_at ): array {
		return array(
			'id'         => $id,
			'created_at' => $created_at,
			'complete'   => false,
			'values'     => array( 'title' => $id ),
		);
	}
}
