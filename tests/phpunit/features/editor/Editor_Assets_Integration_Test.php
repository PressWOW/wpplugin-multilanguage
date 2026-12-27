<?php
/**
 * Gutenberg translation-sidebar asset integration.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Editor\Editor_Assets;

final class Editor_Assets_Integration_Test extends WP_UnitTestCase {

	private Editor_Assets $assets;

	public function set_up(): void {
		parent::set_up();
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof Editor_Assets ) {
				$this->assets = $service;
				break;
			}
		}
		self::assertTrue( isset( $this->assets ) );
		wp_dequeue_script( 'pwmlang-editor' );
		wp_dequeue_style( 'pwmlang-editor' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $post;
		$post = null;
		unset( $_GET['post'] );
		unregister_post_type( 'pwml_classic_editor' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_assets_use_manifest_dependencies_and_only_load_for_enabled_block_editor_post(): void {
		global $post, $wp_scripts;

		$post_id = self::factory()->post->create();
		$post    = get_post( $post_id );
		$this->set_enabled_types( array( 'post' ) );
		set_current_screen( 'post' );

		$this->assets->enqueue();

		self::assertTrue( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		self::assertTrue( wp_style_is( 'pwmlang-editor', 'enqueued' ) );
		$manifest = require PWMLANG_PATH . 'build/editor.asset.php';
		self::assertSame( $manifest['dependencies'], $wp_scripts->registered['pwmlang-editor']->deps );
		self::assertSame( $manifest['version'], $wp_scripts->registered['pwmlang-editor']->ver );
		self::assertNotSame( PWMLANG_VERSION, $wp_scripts->registered['pwmlang-editor']->ver );
		$inline = implode( "\n", $wp_scripts->registered['pwmlang-editor']->extra['before'] ?? array() );
		self::assertStringContainsString( '"postId":' . $post_id, $inline );
		self::assertStringContainsString( '"nonce":', $inline );
		self::assertStringNotContainsString( 'languages', $inline );
	}

	public function test_assets_are_absent_when_the_user_cannot_edit_the_specific_post(): void {
		global $post;

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = get_post(
			self::factory()->post->create(
				array( 'post_author' => $other )
			)
		);
		wp_set_current_user( $author );
		$this->set_enabled_types( array( 'post' ) );
		set_current_screen( 'post' );

		$this->assets->enqueue();

		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		self::assertFalse( wp_style_is( 'pwmlang-editor', 'enqueued' ) );
	}

	public function test_assets_are_absent_for_disabled_and_classic_editor_post_types(): void {
		global $post;

		$post = get_post( self::factory()->post->create() );
		set_current_screen( 'post' );
		$this->set_enabled_types( array() );
		$this->assets->enqueue();
		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );

		register_post_type(
			'pwml_classic_editor',
			array(
				'public'       => true,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		$post = get_post(
			self::factory()->post->create(
				array( 'post_type' => 'pwml_classic_editor' )
			)
		);
		$this->set_enabled_types( array( 'pwml_classic_editor' ) );
		set_current_screen( 'pwml_classic_editor' );
		$this->assets->enqueue();
		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		self::assertFalse( wp_style_is( 'pwmlang-editor', 'enqueued' ) );
	}

	/** @param array<int, string> $types */
	private function set_enabled_types( array $types ): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array_fill_keys( $types, 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
	}
}
