<?php
/**
 * Reference mapper integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Sync\Reference_Mapper;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

final class Reference_Mapper_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Post_Translation_Repository $posts;

	private Term_Translation_Repository $terms;

	private Reference_Mapper $mapper;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en', 'fr' ) as $position => $code ) {
			$this->languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_CH',
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->languages->set_default( 'de' );

		$this->posts  = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->terms  = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$this->mapper = new Reference_Mapper(
			Translation_Service_Test_Factory::posts( $this->posts, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb ),
			Translation_Service_Test_Factory::terms( $this->terms, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb ),
			$wpdb
		);
	}

	public function test_post_references_use_the_target_member_and_fall_back_to_zero(): void {
		$source    = self::factory()->post->create();
		$target    = self::factory()->post->create();
		$ungrouped = self::factory()->post->create();
		$this->posts->insert_member( $source, 'de' );
		$group = (string) $this->posts->find_by_object( $source )['group_id'];
		$this->posts->insert_member( $target, 'en', $group );

		self::assertSame( $target, $this->mapper->map_post( $source, 0, 0, 'en' ) );
		self::assertSame( 0, $this->mapper->map_post( 0, 0, 0, 'en' ) );
		self::assertSame( 0, $this->mapper->map_post( 'invalid', 0, 0, 'en' ) );
		self::assertSame( 0, $this->mapper->map_post( $ungrouped, 0, 0, 'en' ) );
		self::assertSame( 0, $this->mapper->map_post( $source, 0, 0, 'fr' ) );
	}

	public function test_term_references_preserve_taxonomy_identity_and_missing_fallbacks(): void {
		$source    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$ungrouped = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt = $this->term_taxonomy_id( $target->term_id, 'category' );
		$this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
		$group = (string) $this->terms->find_by_object( $source_tt )['group_id'];
		$this->terms->insert_member( $target_tt, $target->term_id, 'category', 'en', $group );

		self::assertSame( $target->term_id, $this->mapper->map_term( $source->term_id, 'category', 'en' ) );
		self::assertNull( $this->mapper->map_term( 0, 'category', 'en' ) );
		self::assertNull( $this->mapper->map_term( $source->term_id, 'post_tag', 'en' ) );
		self::assertNull( $this->mapper->map_term( $ungrouped->term_id, 'category', 'en' ) );
		self::assertNull( $this->mapper->map_term( $source->term_id, 'category', 'fr' ) );
	}

	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				$taxonomy
			)
		);
	}
}
