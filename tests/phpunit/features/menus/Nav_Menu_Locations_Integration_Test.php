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

final class Nav_Menu_Locations_Integration_Test extends WP_UnitTestCase {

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
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 'en_US', true, 0 ),
					'de' => $this->language( 'de', 'de_DE', true, 1 ),
					'fr' => $this->language( 'fr', 'fr_FR', false, 2 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array( 'page' => 'linked' ),
				'taxonomy_modes'   => array(),
			),
			false
		);
		delete_option( Nav_Menu_Locations::OPTION );
		remove_theme_mod( 'nav_menu_locations' );
		register_nav_menus(
			array(
				'primary' => 'Primary Menu',
				'footer'  => 'Footer Menu',
			)
		);
		$this->menu_en     = (int) wp_create_nav_menu( 'Main EN' );
		$this->menu_de     = (int) wp_create_nav_menu( 'Main DE' );
		$this->menu_de_alt = (int) wp_create_nav_menu( 'Footer DE' );
		set_current_screen( 'front' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $wp_rewrite;

		unregister_nav_menu( 'primary' );
		unregister_nav_menu( 'footer' );
		wp_delete_nav_menu( $this->menu_en );
		wp_delete_nav_menu( $this->menu_de );
		wp_delete_nav_menu( $this->menu_de_alt );
		remove_theme_mod( 'nav_menu_locations' );
		delete_option( Nav_Menu_Locations::OPTION );
		delete_option( Test_Language_Runtime::OPTION );
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_default_uses_native_theme_mod_and_non_default_uses_non_autoloaded_option_with_fallback(): void {
		global $wpdb;

		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_en, 'en' ) );
		self::assertTrue( pwmlang_set_nav_menu_location( 'footer', $this->menu_en, 'en' ) );
		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'de' ) );

		$autoload = $wpdb->get_var(
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Nav_Menu_Locations::OPTION )
		);
		self::assertContains( $autoload, array( 'no', 'off' ) );

		$theme_mods = get_option( 'theme_mods_' . get_stylesheet(), array() );
		self::assertSame(
			array(
				'primary' => $this->menu_en,
				'footer'  => $this->menu_en,
			),
			$theme_mods['nav_menu_locations'] ?? array()
		);

		self::assertSame(
			array(
				'primary' => $this->menu_en,
				'footer'  => $this->menu_en,
			),
			pwmlang_get_nav_menu_locations( 'en' )
		);
		self::assertSame(
			array(
				'primary' => $this->menu_de,
				'footer'  => $this->menu_en,
			),
			pwmlang_get_nav_menu_locations( 'de' )
		);

		$de_locations = pwmlang_with_language( 'de', static fn(): array => get_nav_menu_locations() );
		self::assertSame( $this->menu_de, $de_locations['primary'] ?? 0 );
		self::assertSame( $this->menu_en, $de_locations['footer'] ?? 0 );

		$en_locations = pwmlang_with_language( 'en', static fn(): array => get_nav_menu_locations() );
		self::assertSame( $this->menu_en, $en_locations['primary'] ?? 0 );
		self::assertTrue( pwmlang_with_language( 'de', static fn(): bool => has_nav_menu( 'primary' ) ) );
	}

	public function test_public_helpers_enforce_capabilities_and_validate_inputs(): void {
		self::assertFalse( pwmlang_set_nav_menu_location( 'unregistered', $this->menu_de, 'de' ) );
		self::assertFalse( pwmlang_set_nav_menu_location( 'primary', 999999, 'de' ) );
		self::assertFalse( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'fr' ) );
		self::assertFalse( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'invalid' ) );
		self::assertSame( array(), pwmlang_get_nav_menu_locations( 'fr' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertFalse( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'de' ) );
	}

	public function test_admin_screen_does_not_substitute_theme_mod_and_manage_or_edit_saves_preserve_default(): void {
		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_en, 'en' ) );
		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'de' ) );

		set_current_screen( 'nav-menus' );
		$languages = Test_Service_Factory::languages();
		$context   = new Scoped_Context( new Language_Context( 'de', false, 'admin' ) );
		$service   = new Nav_Menu_Locations( $languages->catalog, $context );
		self::assertSame(
			array( 'primary' => $this->menu_en ),
			$service->filter_theme_mod( array( 'primary' => $this->menu_en ) )
		);

		$admin = new Nav_Menu_Locations_Admin( $service, $languages->catalog );
		$admin->save_location_map(
			array(
				'primary' => array( 'de' => (string) $this->menu_de_alt ),
				'footer'  => array( 'de' => (string) $this->menu_de ),
			)
		);
		self::assertSame( $this->menu_en, get_option( 'theme_mods_' . get_stylesheet() )['nav_menu_locations']['primary'] );
		self::assertSame( $this->menu_de_alt, $service->get_locations( 'de' )['primary'] );
		self::assertSame( $this->menu_de, $service->get_locations( 'de' )['footer'] );

		// Edit Menus save: check primary for menu_de, leaving footer untouched (assigned to menu_de, unchecked => cleared).
		$_POST = array(
			'pwmlang_edit_menu_locations_present' => '1',
			Nav_Menu_Locations_Admin::EDIT_NONCE_NAME => wp_create_nonce( Nav_Menu_Locations_Admin::EDIT_NONCE_ACTION ),
			'pwmlang_menu_locations'              => array(
				'primary' => array( 'de' => '1' ),
			),
		);
		try {
			$admin->handle_edit_menu_save( $this->menu_de );
		} finally {
			$_POST = array();
		}
		self::assertSame( $this->menu_de, $service->get_locations( 'de' )['primary'] );
		self::assertArrayNotHasKey( 'footer', $service->raw_overrides() );
		self::assertSame( $this->menu_en, get_option( 'theme_mods_' . get_stylesheet() )['nav_menu_locations']['primary'] );
	}

	public function test_deletes_override_on_menu_delete_and_migrates_on_language_code_change_and_deletion(): void {
		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_en, 'en' ) );
		self::assertTrue( pwmlang_set_nav_menu_location( 'primary', $this->menu_de, 'de' ) );
		self::assertTrue( pwmlang_set_nav_menu_location( 'footer', $this->menu_de_alt, 'de' ) );

		// Deleting a nav menu scrubs it from pwmlang_nav_menu_locations and falls back to default.
		wp_delete_nav_menu( $this->menu_de );
		self::assertSame( $this->menu_en, pwmlang_get_nav_menu_locations( 'de' )['primary'] );
		self::assertSame( $this->menu_de_alt, pwmlang_get_nav_menu_locations( 'de' )['footer'] );

		// Language code change migrates stored menu location overrides from de -> at.
		$languages = Test_Service_Factory::languages();
		$jobs      = Job_Store_Test_Factory::create();
		$runtime   = Job_Runtime_Factory::create( $languages, $jobs );
		$change_id = $runtime->controller->change_code( 'de', 'at' );
		do {
			$change = $runtime->runner->run( $change_id, 50 );
		} while ( ! $change->is_terminal() );
		self::assertSame( 'complete', $change->status() );
		self::assertSame( $this->menu_de_alt, pwmlang_get_nav_menu_locations( 'at' )['footer'] );
		$stored = get_option( Nav_Menu_Locations::OPTION, array() );
		self::assertArrayNotHasKey( 'de', $stored[ get_stylesheet() ]['footer'] ?? array() );

		// Language deletion removes stored menu location overrides for at.
		$delete_id = $runtime->controller->delete_language( 'at', 'en' );
		do {
			$delete = $runtime->runner->run( $delete_id, 50 );
		} while ( ! $delete->is_terminal() );
		self::assertSame( 'complete', $delete->status() );
		self::assertFalse( get_option( Nav_Menu_Locations::OPTION, false ) );
	}

	/** @return array<string, mixed> */
	private function language( string $code, string $locale, bool $active, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $locale,
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => '',
		);
	}
}
