<?php
/**
 * WordPress 7.2 Abilities API and Entity Fields integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types = 1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Integration\Abilities_Registrar;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Abilities_And_Entity_Fields_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private int $admin_id = 0;

	private int $subscriber_id = 0;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );

		$this->languages = Test_Service_Factory::languages();
		$this->languages->add(
			array(
				'code'        => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
				'direction'   => 'ltr',
				'position'    => 0,
				'active'      => true,
				'flag'        => 'de',
			)
		);
		$this->languages->add(
			array(
				'code'        => 'en',
				'locale'      => 'en_US',
				'name'        => 'English',
				'native_name' => 'English',
				'direction'   => 'ltr',
				'position'    => 1,
				'active'      => true,
				'flag'        => 'us',
			)
		);
		$this->languages->set_default( 'de' );
		$this->languages->settings->mutate(
			static fn( array $settings ): array => array(
				'settings' => array_merge(
					$settings,
					array(
						'post_type_modes' => array( 'post' => 'linked' ),
					)
				),
				'result'   => null,
			)
		);
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		wp_cache_delete( Settings_Repository::OPTION, 'options' );
		\PressWOW\MultiLanguage\Plugin::initialized()?->public_api();

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin_id );
		$this->reset_entity_fields_registry();
	}

	public function tear_down(): void {
		global $wpdb;

		After_Commit_Publications::discard_deferred( $wpdb );
		$this->reset_entity_fields_registry();
		delete_option( Settings_Repository::OPTION );
		parent::tear_down();
	}

	private function reset_entity_fields_registry(): void {
		if ( class_exists( \WP_Entity_Fields_Registry::class ) ) {
			$instance = new ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
			$instance->setValue( null, null );
		}
	}

	public function test_multilanguage_abilities_and_entity_fields_register(): void {
		global $wpdb;

		$category = wp_get_ability_category( Abilities_Registrar::CATEGORY );
		self::assertInstanceOf( \WP_Ability_Category::class, $category );

		$get_languages     = wp_get_ability( 'presswow-multilanguage/get-languages' );
		$get_post_language = wp_get_ability( 'presswow-multilanguage/get-post-language' );
		$get_translations  = wp_get_ability( 'presswow-multilanguage/get-translations' );

		self::assertInstanceOf( \WP_Ability::class, $get_languages );
		self::assertInstanceOf( \WP_Ability::class, $get_post_language );
		self::assertInstanceOf( \WP_Ability::class, $get_translations );

		$de_post  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en_post  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$group_id = wp_generate_uuid4();
		pwmlang_set_post_language( $de_post, 'de' );
		pwmlang_set_post_language( $en_post, 'en' );

		foreach ( array(
			'de' => $de_post,
			'en' => $en_post,
		) as $language => $post_id ) {
			$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group_id,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
			clean_post_cache( $post_id );
		}

		$languages_result = $get_languages->execute( array() );
		self::assertIsArray( $languages_result );
		self::assertArrayHasKey( 'default_language', $languages_result );
		self::assertArrayHasKey( 'languages', $languages_result );

		$post_lang_result = $get_post_language->execute( array( 'post_id' => $de_post ) );
		self::assertIsArray( $post_lang_result );
		self::assertSame( $de_post, $post_lang_result['post_id'] );
		self::assertSame( 'de', $post_lang_result['language'] );

		$translations_result = $get_translations->execute( array( 'post_id' => $de_post ) );
		self::assertIsArray( $translations_result );
		self::assertSame( 'de', $translations_result['language'] );
		self::assertSame( $de_post, $translations_result['translations']['de'] );
		self::assertSame( $en_post, $translations_result['translations']['en'] );

		$missing = $get_post_language->execute( array( 'post_id' => 99999999 ) );
		self::assertInstanceOf( \WP_Error::class, $missing );
		self::assertSame( 'pwmlang_post_not_found', $missing->get_error_code() );

		wp_set_current_user( $this->subscriber_id );
		self::assertInstanceOf( \WP_Error::class, $get_languages->execute( array() ) );
		self::assertInstanceOf( \WP_Error::class, $get_post_language->execute( array( 'post_id' => $de_post ) ) );
		self::assertInstanceOf( \WP_Error::class, $get_translations->execute( array( 'post_id' => $de_post ) ) );

		$fields = wp_get_registered_entity_fields( 'postType', 'post' );
		self::assertContains( 'language', array_column( $fields, 'id' ) );
	}
}
