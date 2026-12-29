<?php
/**
 * Reference mapper integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Sync\Reference_Mapper;

final class Reference_Mapper_Integration_Test extends Integration_Test_Case {

	private Reference_Mapper $mapper;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		wp_cache_flush();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de' );

		$languages    = Test_Service_Factory::languages();
		$this->mapper = new Reference_Mapper(
			Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $languages->catalog, $languages->availability, new Cache_Versions(), $wpdb ),
			Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms( $wpdb ), $languages->catalog, $languages->availability, new Cache_Versions(), $wpdb ),
			$wpdb
		);
	}

	public function test_post_references_use_the_target_member_and_fall_back_to_zero(): void {
		list( $source, $target, $ungrouped ) = array_map( static fn(): int => self::factory()->post->create(), range( 1, 3 ) );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $target ) ) );

		self::assertSame( $target, $this->mapper->map_post( $source, 0, 0, 'en' ) );
		foreach ( array( array( 0, 'en' ), array( 'invalid', 'en' ), array( $ungrouped, 'en' ), array( $source, 'fr' ) ) as $case ) {
			self::assertSame( 0, $this->mapper->map_post( $case[0], 0, 0, $case[1] ) );
		}
	}

	public function test_term_references_preserve_taxonomy_identity_and_missing_fallbacks(): void {
		list( $source, $target, $ungrouped ) = array_map( static fn(): int => self::factory()->term->create( array( 'taxonomy' => 'category' ) ), range( 1, 3 ) );
		$this->seed_term_group( 'category', array_combine( array( 'de', 'en' ), array( $source, $target ) ) );

		self::assertSame( $target, $this->mapper->map_term( $source, 'category', 'en' ) );
		foreach ( array( array( 0, 'category', 'en' ), array( $source, 'post_tag', 'en' ), array( $ungrouped, 'category', 'en' ), array( $source, 'category', 'fr' ) ) as $case ) {
			self::assertNull( $this->mapper->map_term( $case[0], $case[1], $case[2] ) );
		}
	}
}
