<?php
/**
 * Synchronization operation-state store integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

final class Operation_State_Store_Integration_Test extends Integration_Test_Case {

	public function test_operations_round_trip_without_autoloading(): void {
		global $wpdb;

		$engine    = $this->engine( $wpdb );
		$operation = $this->operation( 'operation-a', 10 );
		$engine->store_operation_state( $operation );

		self::assertSame( $operation, $engine->all_operation_states()['operation-a'] );
		self::assertSame( 'off', $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, Sync_Engine::OPTION ) ) );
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
			$engine->with_transaction_context( fn() => $engine->store_operation_state( $this->operation( 'rolled-back', 2 ) ) );
			self::assertArrayHasKey( 'rolled-back', $engine->all_operation_states() );
		} finally {
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
		}
		self::assertArrayNotHasKey( 'rolled-back', $engine->all_operation_states() );

		$wpdb->query( 'START TRANSACTION' );
		$engine->with_transaction_context( fn() => $engine->store_operation_state( $this->operation( 'committed', 3 ) ) );
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		self::assertArrayHasKey( 'committed', $engine->all_operation_states() );
	}

	private function engine( wpdb $wpdb ): Sync_Engine {
		$languages = Test_Service_Factory::languages();

		return new Sync_Engine( new Sync_Plan( new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ) ), Explicit_Dependency_Test_Factory::settings( $wpdb ) ), Explicit_Dependency_Test_Factory::posts( $wpdb ), Explicit_Dependency_Test_Factory::terms( $wpdb ), $languages->catalog, $languages->availability, new Group_Lock( $wpdb ), $wpdb );
	}

	/** @return array<string, mixed> */
	private function operation( string $id, int $created_at ): array {
		return array_combine( array( 'id', 'created_at', 'complete', 'values' ), array( $id, $created_at, false, array( 'title' => $id ) ) );
	}
}
