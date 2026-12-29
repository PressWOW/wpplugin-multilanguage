<?php
/**
 * Database schema definition contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Schema;

final class Schema_Definition_Test extends TestCase {
	public function test_schema_definitions_declare_no_foreign_keys(): void {
		$all_definitions = array(
			'core'         => Schema::core_table_definitions(),
			'translations' => Schema::translation_table_definitions(),
			'plugin'       => Schema::plugin_table_definitions(),
		);

		foreach ( $all_definitions as $group => $definitions ) {
			self::assertNotEmpty( $definitions, "Expected non-empty schema definitions for {$group}." );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Pure-PHP assertion scanning schema definitions for FOREIGN KEY.
		self::assertStringNotContainsString( 'FOREIGN KEY', strtoupper( serialize( $all_definitions ) ) );
	}

	public function test_group_lock_names_are_bounded_and_group_specific(): void {
		$first  = Group_Lock::name( '10000000-0000-4000-8000-000000000001' );
		$second = Group_Lock::name( '10000000-0000-4000-8000-000000000002' );

		self::assertSame( $first, Group_Lock::name( '10000000-0000-4000-8000-000000000001' ) );
		self::assertNotSame( $first, $second );
		self::assertLessThanOrEqual( 64, strlen( $first ) );
		self::assertStringStartsWith( 'pwmlang:', $first );
	}
}
