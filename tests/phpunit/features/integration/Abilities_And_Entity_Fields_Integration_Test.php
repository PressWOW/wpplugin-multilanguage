<?php
/**
 * WordPress 7.2 Abilities API and Entity Fields integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Integration\Abilities_Registrar;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Plugin;

final class Abilities_And_Entity_Fields_Integration_Test extends Integration_Test_Case {

	private const OFF_POST_TYPE = 'pwml_off_ability';

	private int $admin_id       = 0;
	private int $editor_id      = 0;
	private int $contributor_id = 0;
	private int $subscriber_id  = 0;

	public function set_up(): void {
		parent::set_up();
		register_post_type( self::OFF_POST_TYPE, array_combine( array( 'public', 'show_in_rest', 'supports' ), array( true, true, array( 'title', 'editor' ) ) ) );
		$this->seed_languages(
			array( self::language( 'de', position: 1 ), self::language( 'en', position: 2 ), self::language( 'fr', position: 3, active: false ) ),
			'de',
			array_combine( array( 'post', 'page' ), array( Content_Mode::LINKED, Content_Mode::INTEGRATED ) )
		);
		Plugin::initialized()?->public_api();

		$this->admin_id       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor_id      = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->contributor_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->subscriber_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin_id );
		$this->reset_entity_fields_registry();
	}

	public function tear_down(): void {
		$this->reset_entity_fields_registry();
		unregister_post_type( self::OFF_POST_TYPE );
		parent::tear_down();
	}

	public function test_multilanguage_abilities_cover_linked_posts_missing_posts_and_subscriber_denial(): void {
		self::assertInstanceOf( \WP_Ability_Category::class, wp_get_ability_category( Abilities_Registrar::CATEGORY ) );
		$de_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $de_post, $en_post ) ) );

		$languages_result = $this->exec( 'get-languages' );
		self::assertIsArray( $languages_result );
		self::assertSame( 'de', $languages_result['default_language'] ?? null );
		self::assertArrayHasKey( 'languages', $languages_result );

		$post_lang_result = $this->exec( 'get-post-language', array( 'post_id' => $de_post ) );
		self::assertIsArray( $post_lang_result );
		self::assertSame( array( $de_post, 'linked', 'de' ), array( $post_lang_result['post_id'], $post_lang_result['mode'], $post_lang_result['language'] ) );

		$translations_result = $this->exec( 'get-translations', array( 'post_id' => $de_post ) );
		self::assertIsArray( $translations_result );
		self::assertSame( 'de', $translations_result['language'] );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $de_post, $en_post ) ), $translations_result['translations'] );

		foreach ( array( 'get-post-language', 'get-translations' ) as $slug ) {
			$missing = $this->exec( $slug, array( 'post_id' => 99999999 ) );
			self::assertInstanceOf( \WP_Error::class, $missing );
			self::assertSame( 'pwmlang_post_not_found', $missing->get_error_code() );
		}

		wp_set_current_user( $this->subscriber_id );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-languages' ) );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-post-language', array( 'post_id' => $de_post ) ) );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-translations', array( 'post_id' => $de_post ) ) );
	}

	public function test_get_languages_active_only_false_requires_manage_options_and_reports_writable_flags(): void {
		wp_set_current_user( $this->editor_id );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-languages', array( 'active_only' => false ) ) );
		$editor_active = $this->exec( 'get-languages' );
		self::assertIsArray( $editor_active );
		self::assertSame( array( 'de', 'en' ), array_column( $editor_active['languages'], 'code' ) );

		wp_set_current_user( $this->admin_id );
		$all_languages = $this->exec( 'get-languages', array( 'active_only' => false ) );
		self::assertIsArray( $all_languages );
		$by_code = array_column( $all_languages['languages'], null, 'code' );
		self::assertSame( array( 'de', 'en', 'fr' ), array_keys( $by_code ) );
		self::assertSame( array( true, true, false ), array( $by_code['de']['writable'], $by_code['en']['writable'], $by_code['fr']['writable'] ) );
	}

	/**
	 * @dataProvider non_linked_post_modes
	 */
	public function test_abilities_report_non_linked_post_modes_without_language_or_translations( string $post_type, string $expected_mode ): void {
		$post_id         = self::factory()->post->create( array_combine( array( 'post_type', 'post_status' ), array( $post_type, 'publish' ) ) );
		$language_result = $this->exec( 'get-post-language', array( 'post_id' => $post_id ) );
		self::assertIsArray( $language_result );
		self::assertSame( array( $expected_mode, '' ), array( $language_result['mode'], $language_result['language'] ) );

		$translations_result = $this->exec( 'get-translations', array( 'post_id' => $post_id ) );
		self::assertIsArray( $translations_result );
		self::assertSame( '', $translations_result['language'] );
		self::assertSame( array(), $translations_result['translations'] );
	}

	/** @return array<string, array{string, string}> */
	public function non_linked_post_modes(): array {
		return array(
			'integrated page' => array( 'page', 'integrated' ),
			'off custom type' => array( self::OFF_POST_TYPE, 'off' ),
		);
	}

	public function test_abilities_enforce_post_level_edit_and_sibling_visibility_for_contributors_and_editors(): void {
		$private_post   = $this->post_as( $this->admin_id, 'private' );
		$own_draft      = $this->post_as( $this->contributor_id, 'draft' );
		$private_target = $this->post_as( $this->admin_id, 'private' );
		$this->seed_post_group( array( 'de' => $private_post ) );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $own_draft, $private_target ) ) );

		wp_set_current_user( $this->contributor_id );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-post-language', array( 'post_id' => $private_post ) ) );
		self::assertInstanceOf( \WP_Error::class, $this->exec( 'get-translations', array( 'post_id' => $private_post ) ) );
		$own_translations = $this->exec( 'get-translations', array( 'post_id' => $own_draft ) );
		self::assertIsArray( $own_translations );
		self::assertSame( array( 'de' => $own_draft ), $own_translations['translations'] );

		wp_set_current_user( $this->editor_id );
		$editor_lang = $this->exec( 'get-post-language', array( 'post_id' => $private_post ) );
		self::assertIsArray( $editor_lang );
		self::assertSame( 'de', $editor_lang['language'] );

		$editor_translations = $this->exec( 'get-translations', array( 'post_id' => $own_draft ) );
		self::assertIsArray( $editor_translations );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $own_draft, $private_target ) ), $editor_translations['translations'] );
	}

	public function test_entity_fields_register_only_on_linked_rest_post_types(): void {
		$linked_by_id = array_column( wp_get_registered_entity_fields( 'postType', 'post' ), null, 'id' );
		self::assertArrayHasKey( 'language', $linked_by_id );
		self::assertSame( 'presswow-multilanguage', $linked_by_id['language']['origin']['registeredBy'] ?? null );
		self::assertNotContains( 'language', array_column( wp_get_registered_entity_fields( 'postType', 'page' ), 'id' ) );
		self::assertNotContains( 'language', array_column( wp_get_registered_entity_fields( 'postType', self::OFF_POST_TYPE ), 'id' ) );
	}

	/** @param array<string, mixed> $input */
	private function exec( string $slug, array $input = array() ): mixed {
		$ability = wp_get_ability( 'presswow-multilanguage/' . $slug );
		self::assertInstanceOf( \WP_Ability::class, $ability );
		return $ability->execute( $input );
	}

	private function post_as( int $author_id, string $status ): int {
		return self::factory()->post->create( array_combine( array( 'post_author', 'post_status' ), array( $author_id, $status ) ) );
	}

	private function reset_entity_fields_registry(): void {
		if ( class_exists( \WP_Entity_Fields_Registry::class ) ) {
			( new ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' ) )->setValue( null, null );
		}
	}
}
