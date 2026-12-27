<?php
/**
 * Content mode registry integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Admin\Settings\Content_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Form_View;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

final class Content_Mode_Registry_Integration_Test extends WP_UnitTestCase {

	private Content_Mode_Registry $modes;

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings_Repository::OPTION );
		wp_cache_flush();
		$this->modes = new Content_Mode_Registry(
			new Type_Registry(),
			new Taxonomy_Registry(),
			Explicit_Dependency_Test_Factory::settings()
		);
	}

	public function test_modes_are_read_and_written_from_authoritative_maps_only(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'enabled_post_types' => array( 'post' ),
				'enabled_taxonomies' => array( 'category' ),
			),
			false
		);

		self::assertNull( $this->modes->post_mode( 'post' ) );
		self::assertNull( $this->modes->taxonomy_mode( 'category' ) );

		$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );

		self::assertSame( Content_Mode::INTEGRATED, $this->modes->post_mode( 'post' ) );
		self::assertSame( Content_Mode::LINKED, $this->modes->taxonomy_mode( 'category' ) );
		self::assertSame( array( 'post' ), $this->modes->integrated_post_types() );
		self::assertSame( array( 'category' ), $this->modes->linked_taxonomies() );
	}

	public function test_mode_writes_reject_unregistered_types_and_remove_off_entries(): void {
		$this->expectException( DomainException::class );
		$this->modes->set_post_mode( 'pwml_missing', Content_Mode::LINKED );
	}

	public function test_null_mode_removes_only_the_requested_entry(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$this->modes->set_post_mode( 'page', Content_Mode::INTEGRATED );
		$this->modes->set_post_mode( 'post', null );

		self::assertNull( $this->modes->post_mode( 'post' ) );
		self::assertSame( Content_Mode::INTEGRATED, $this->modes->post_mode( 'page' ) );
		self::assertSame(
			array(
				'page' => 'integrated',
			),
			get_option( Settings_Repository::OPTION )['post_type_modes']
		);
	}

	public function test_content_settings_render_allowlisted_mode_controls(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$tab = new Content_Tab(
			$this->modes,
			new Type_Registry(),
			new Taxonomy_Registry(),
			new Form_View(),
			Test_Service_Factory::languages()->catalog
		);

		ob_start();
		$tab->render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="post_type_modes[post]"', $html );
		self::assertStringContainsString( 'value="off"', $html );
		self::assertStringContainsString( 'value="linked"', $html );
		self::assertStringContainsString( 'value="integrated"', $html );
		self::assertStringNotContainsString( 'name="post_types[]"', $html );
	}

	public function test_public_mode_inspection_returns_only_linked_integrated_or_off(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$this->modes->set_post_mode( 'page', Content_Mode::INTEGRATED );
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$this->modes->set_taxonomy_mode( 'post_tag', Content_Mode::INTEGRATED );

		self::assertSame( 'linked', pwmlang_get_post_type_mode( 'post' ) );
		self::assertSame( 'integrated', pwmlang_get_post_type_mode( 'page' ) );
		self::assertSame( 'off', pwmlang_get_post_type_mode( 'missing' ) );
		self::assertSame( 'off', pwmlang_get_post_type_mode( '' ) );
		self::assertSame( 'linked', pwmlang_get_taxonomy_mode( 'category' ) );
		self::assertSame( 'integrated', pwmlang_get_taxonomy_mode( 'post_tag' ) );
		self::assertSame( 'off', pwmlang_get_taxonomy_mode( 'missing' ) );
		self::assertSame( 'off', pwmlang_get_taxonomy_mode( '' ) );

		$settings                                        = get_option( Settings_Repository::OPTION );
		$settings['post_type_modes']['unavailable_type'] = 'linked';
		$settings['taxonomy_modes']['unavailable_taxonomy'] = 'integrated';
		update_option( Settings_Repository::OPTION, $settings, false );
		$this->modes->refresh();
		self::assertSame( 'off', pwmlang_get_post_type_mode( 'unavailable_type' ) );
		self::assertSame( 'off', pwmlang_get_taxonomy_mode( 'unavailable_taxonomy' ) );
	}
}
