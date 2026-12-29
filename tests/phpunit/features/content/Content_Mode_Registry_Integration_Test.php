<?php
/**
 * Content mode registry integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Content_Mode_Registry_Integration_Test extends Integration_Test_Case {

	private Content_Mode_Registry $modes;

	public function set_up(): void {
		parent::set_up();
		$this->modes = new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), Explicit_Dependency_Test_Factory::settings() );
	}

	public function test_modes_read_write_and_remove_from_authoritative_maps(): void {
		self::assertSame( array( null, null ), array( $this->modes->post_mode( 'post' ), $this->modes->taxonomy_mode( 'category' ) ) );
		$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		self::assertSame( array( Content_Mode::INTEGRATED, Content_Mode::LINKED, array( 'post' ), array( 'category' ) ), array( $this->modes->post_mode( 'post' ), $this->modes->taxonomy_mode( 'category' ), $this->modes->integrated_post_types(), $this->modes->linked_taxonomies() ) );

		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$this->modes->set_post_mode( 'page', Content_Mode::INTEGRATED );
		$this->modes->set_post_mode( 'post', null );
		self::assertSame( array( null, Content_Mode::INTEGRATED, array( 'page' => 'integrated' ) ), array( $this->modes->post_mode( 'post' ), $this->modes->post_mode( 'page' ), get_option( Settings_Repository::OPTION )['post_type_modes'] ) );
	}

	public function test_mode_writes_reject_unregistered_types(): void {
		$this->expectException( DomainException::class );
		$this->modes->set_post_mode( 'pwml_missing', Content_Mode::LINKED );
	}

	public function test_content_settings_render_allowlisted_mode_controls(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'content';
		try {
			ob_start();
			Settings_Page_Factory::create( Test_Service_Factory::languages() )->render_page();
			$html = (string) ob_get_clean();
		} finally {
			unset( $_GET['tab'] );
		}
		foreach ( array( 'name="post_type_modes[post]"', 'value="off"', 'value="linked"', 'value="integrated"' ) as $snippet ) {
			self::assertStringContainsString( $snippet, $html );
		}
		self::assertStringNotContainsString( 'name="post_types[]"', $html );
	}

	public function test_public_mode_inspection_returns_only_linked_integrated_or_off(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$this->modes->set_post_mode( 'page', Content_Mode::INTEGRATED );
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$this->modes->set_taxonomy_mode( 'post_tag', Content_Mode::INTEGRATED );
		$settings = get_option( Settings_Repository::OPTION );
		self::assertIsArray( $settings );
		$settings['post_type_modes']['unavailable_type']    = 'linked';
		$settings['taxonomy_modes']['unavailable_taxonomy'] = 'integrated';
		update_option( Settings_Repository::OPTION, $settings, false );
		$this->modes->refresh();
		foreach ( array( array( 'post', 'category', 'linked' ), array( 'page', 'post_tag', 'integrated' ), array( 'missing', 'missing', 'off' ), array( '', '', 'off' ), array( 'unavailable_type', 'unavailable_taxonomy', 'off' ) ) as $case ) {
			self::assertSame( array( $case[2], $case[2] ), array( pwmlang_get_post_type_mode( $case[0] ), pwmlang_get_taxonomy_mode( $case[1] ) ) );
		}
	}
}
