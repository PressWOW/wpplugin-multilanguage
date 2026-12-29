<?php
/**
 * Per-language classic navigation menu locations integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations_Admin;
use PressWOW\MultiLanguage\Options\Option_Registry;

final class Nav_Menu_Locations_Integration_Test extends Integration_Test_Case {

	private int $menu_en;
	private int $menu_de;
	private int $menu_de_alt;
	private string $old_permalink;

	public function set_up(): void {
		global $wp_rewrite;
		parent::set_up();
		$this->old_permalink = (string) get_option( 'permalink_structure', '' );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		$this->seed_languages( array( self::language( 'en', position: 0 ), self::language( 'de', position: 1 ), self::language( 'fr', position: 2, active: false ) ), 'en', array( 'page' => 'linked' ) );
		remove_theme_mod( 'nav_menu_locations' );
		register_nav_menus( self::locs( 'Primary Menu', 'Footer Menu' ) );
		$this->menu_en     = (int) wp_create_nav_menu( 'Main EN' );
		$this->menu_de     = (int) wp_create_nav_menu( 'Main DE' );
		$this->menu_de_alt = (int) wp_create_nav_menu( 'Footer DE' );
		set_current_screen( 'front' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $wp_rewrite;
		array_map( 'unregister_nav_menu', array( 'primary', 'footer' ) );
		array_map( 'wp_delete_nav_menu', array( $this->menu_en, $this->menu_de, $this->menu_de_alt ) );
		remove_theme_mod( 'nav_menu_locations' );
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		set_current_screen( 'front' );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_default_uses_native_theme_mod_and_non_default_uses_non_autoloaded_option_with_fallback(): void {
		global $wpdb;
		$this->set_locations( array( array( 'primary', $this->menu_en, 'en' ), array( 'footer', $this->menu_en, 'en' ), array( 'primary', $this->menu_de, 'de' ) ) );
		self::assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Nav_Menu_Locations::OPTION ) ), array( 'no', 'off' ) );
		$expected_en = self::locs( $this->menu_en, $this->menu_en );
		self::assertSame( array( $expected_en, $expected_en, self::locs( $this->menu_de, $this->menu_en ) ), array( $this->theme_mod_locations(), pwmlang_get_nav_menu_locations( 'en' ), pwmlang_get_nav_menu_locations( 'de' ) ) );
		$de = $this->locations_in( 'de' );
		self::assertSame( array( $this->menu_de, $this->menu_en, $this->menu_en, true ), array( $de['primary'] ?? 0, $de['footer'] ?? 0, $this->locations_in( 'en' )['primary'] ?? 0, pwmlang_with_language( 'de', static fn(): bool => has_nav_menu( 'primary' ) ) ) );
	}

	/** @dataProvider provide_rejected_location_calls */
	public function test_public_helpers_enforce_capabilities_and_validate_inputs( string $location, ?int $menu_id, string $language, ?string $role = null ): void {
		if ( null !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		self::assertFalse( pwmlang_set_nav_menu_location( $location, $menu_id ?? $this->menu_de, $language ) );
		if ( 'fr' === $language ) {
			self::assertSame( array(), pwmlang_get_nav_menu_locations( 'fr' ) );
		}
	}

	public static function provide_rejected_location_calls(): array {
		return array(
			'unregistered_location' => array( 'unregistered', null, 'de' ),
			'missing_menu'          => array( 'primary', 999999, 'de' ),
			'inactive_language'     => array( 'primary', null, 'fr' ),
			'unknown_language'      => array( 'primary', null, 'invalid' ),
			'subscriber_capability' => array( 'primary', null, 'de', 'subscriber' ),
		);
	}

	public function test_admin_screen_does_not_substitute_theme_mod_and_manage_or_edit_saves_preserve_default(): void {
		$this->set_locations( array( array( 'primary', $this->menu_en, 'en' ), array( 'primary', $this->menu_de, 'de' ) ) );
		set_current_screen( 'nav-menus' );
		$languages = Test_Service_Factory::languages();
		$service   = new Nav_Menu_Locations( $languages->catalog, new Scoped_Context( new Language_Context( 'de', false, 'admin' ) ) );
		self::assertSame( array( 'primary' => $this->menu_en ), $service->filter_theme_mod( array( 'primary' => $this->menu_en ) ) );
		$admin = new Nav_Menu_Locations_Admin( $service, $languages->catalog );
		$admin->save_location_map( self::locs( array( 'de' => (string) $this->menu_de_alt ), array( 'de' => (string) $this->menu_de ) ) );
		self::assertSame( array( $this->menu_en, $this->menu_de_alt, $this->menu_de ), array( $this->theme_mod_locations()['primary'], $service->get_locations( 'de' )['primary'], $service->get_locations( 'de' )['footer'] ) );
		$_POST = array_combine( array( 'pwmlang_edit_menu_locations_present', Nav_Menu_Locations_Admin::EDIT_NONCE_NAME, 'pwmlang_menu_locations' ), array( '1', wp_create_nonce( Nav_Menu_Locations_Admin::EDIT_NONCE_ACTION ), array( 'primary' => array( 'de' => '1' ) ) ) );
		try {
			$admin->handle_edit_menu_save( $this->menu_de );
		} finally {
			$_POST = array();
		}
		self::assertSame( array( $this->menu_de, $this->menu_en ), array( $service->get_locations( 'de' )['primary'], $this->theme_mod_locations()['primary'] ) );
		self::assertArrayNotHasKey( 'footer', $service->raw_overrides() );
	}

	public function test_deletes_override_on_menu_delete_and_migrates_on_language_code_change_and_deletion(): void {
		$this->set_locations( array( array( 'primary', $this->menu_en, 'en' ), array( 'primary', $this->menu_de, 'de' ), array( 'footer', $this->menu_de_alt, 'de' ) ) );
		wp_delete_nav_menu( $this->menu_de );
		self::assertSame( array( $this->menu_en, $this->menu_de_alt ), array( pwmlang_get_nav_menu_locations( 'de' )['primary'], pwmlang_get_nav_menu_locations( 'de' )['footer'] ) );
		$runtime = Job_Runtime_Factory::create( Test_Service_Factory::languages(), Job_Store_Test_Factory::create() );
		$this->run_job_to_completion( $runtime, $runtime->controller->change_code( 'de', 'at' ) );
		self::assertSame( $this->menu_de_alt, pwmlang_get_nav_menu_locations( 'at' )['footer'] );
		self::assertArrayNotHasKey( 'de', get_option( Nav_Menu_Locations::OPTION, array() )[ get_stylesheet() ]['footer'] ?? array() );
		$this->run_job_to_completion( $runtime, $runtime->controller->delete_language( 'at', 'en' ) );
		self::assertFalse( get_option( Nav_Menu_Locations::OPTION, false ) );
	}

	public function test_default_language_transition_keeps_native_theme_mod_for_new_default_and_isolates_former_default(): void {
		$this->set_locations( array( array( 'primary', $this->menu_en, 'en' ), array( 'primary', $this->menu_de, 'de' ) ) );
		$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry() );
		Test_Service_Factory::languages( default_transition: array( $transition, 'prepare' ) )->commands->set_default( 'de' );
		$stylesheet = (string) get_stylesheet();
		self::assertSame( array( $this->menu_en, $this->menu_de, $this->menu_en ), array( $this->theme_mod_locations()['primary'], get_option( Nav_Menu_Locations::OPTION )[ $stylesheet ]['primary']['de'], pwmlang_get_nav_menu_locations( 'en' )['primary'] ) );
		$this->assert_primary( 'de', $this->menu_en );
		$this->set_locations( array( array( 'primary', $this->menu_de_alt, 'de' ), array( 'primary', $this->menu_de, 'en' ) ) );
		self::assertSame( array( $this->menu_de_alt, $this->menu_de ), array( $this->theme_mod_locations()['primary'], get_option( Nav_Menu_Locations::OPTION )[ $stylesheet ]['primary']['en'] ) );
		$this->assert_primary( 'de', $this->menu_de_alt );
		$this->assert_primary( 'en', $this->menu_de );
	}

	private static function locs( mixed $primary, mixed $footer ): array {
		return array_combine( array( 'primary', 'footer' ), array( $primary, $footer ) );
	}

	private function set_locations( array $assignments ): void {
		foreach ( $assignments as list( $location, $menu_id, $language ) ) {
			self::assertTrue( pwmlang_set_nav_menu_location( $location, $menu_id, $language ) );
		}
	}

	private function assert_primary( string $language, int $expected ): void {
		self::assertSame( array( $expected, $expected ), array( pwmlang_get_nav_menu_locations( $language )['primary'], $this->locations_in( $language )['primary'] ?? 0 ) );
	}

	private function theme_mod_locations(): array {
		return get_option( 'theme_mods_' . get_stylesheet(), array() )['nav_menu_locations'] ?? array();
	}

	private function locations_in( string $language ): array {
		return pwmlang_with_language( $language, static fn(): array => get_nav_menu_locations() );
	}

	private function run_job_to_completion( object $runtime, string $job_id ): void {
		do {
			$result = $runtime->runner->run( $job_id, 50 );
		} while ( ! $result->is_terminal() );
		self::assertSame( 'complete', $result->status() );
	}
}
