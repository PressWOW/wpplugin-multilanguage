<?php
/**
 * Gutenberg translation-sidebar asset integration.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Editor\Editor_Assets;
use PressWOW\MultiLanguage\Modes\Content_Mode;

final class Editor_Assets_Integration_Test extends Integration_Test_Case {

	private Editor_Assets $assets;

	public function set_up(): void {
		parent::set_up();
		$this->assets = array_values( array_filter( pwmlang_test_runtime_services(), static fn( object $s ): bool => $s instanceof Editor_Assets ) )[0] ?? self::fail( 'Editor_Assets missing.' );
		wp_dequeue_script( 'pwmlang-editor' );
		wp_dequeue_style( 'pwmlang-editor' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $post;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test post global.
		$post = null;
		unset( $_GET['post'] );
		unregister_post_type( 'pwml_classic_editor' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_assets_use_manifest_dependencies_and_only_load_for_enabled_block_editor_post(): void {
		global $wp_scripts;
		$post_id = self::factory()->post->create();
		$this->seed_languages( array( 'en' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		$this->enqueue_for( $post_id );
		self::assertSame( array( true, true ), array( wp_script_is( 'pwmlang-editor', 'enqueued' ), wp_style_is( 'pwmlang-editor', 'enqueued' ) ) );
		$manifest = require PWMLANG_PATH . 'build/editor.asset.php';
		$script   = $wp_scripts->registered['pwmlang-editor'];
		self::assertSame( array( $manifest['dependencies'], $manifest['version'] ), array( $script->deps, $script->ver ) );
		self::assertNotSame( PWMLANG_VERSION, $script->ver );
		$inline = implode( "\n", $script->extra['before'] ?? array() );
		self::assertStringContainsString( '"postId":' . $post_id, $inline );
		self::assertStringContainsString( '"nonce":', $inline );
		self::assertStringNotContainsString( 'languages', $inline );
	}

	public function test_assets_are_absent_when_uneditable_disabled_or_classic_editor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->seed_languages( array( 'en' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		$this->enqueue_for( self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ) ) ) );
		self::assertSame( array( false, false ), array( wp_script_is( 'pwmlang-editor', 'enqueued' ), wp_style_is( 'pwmlang-editor', 'enqueued' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->seed_languages( array( 'en' ), 'en' );
		$this->enqueue_for( self::factory()->post->create() );
		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		register_post_type( 'pwml_classic_editor', array_combine( array( 'public', 'show_in_rest', 'supports' ), array( true, false, array( 'title', 'editor' ) ) ) );
		$this->seed_languages( array( 'en' ), 'en', array( 'pwml_classic_editor' => Content_Mode::LINKED ) );
		$this->enqueue_for( self::factory()->post->create( array( 'post_type' => 'pwml_classic_editor' ) ), 'pwml_classic_editor' );
		self::assertSame( array( false, false ), array( wp_script_is( 'pwmlang-editor', 'enqueued' ), wp_style_is( 'pwmlang-editor', 'enqueued' ) ) );
	}

	private function enqueue_for( int $post_id, string $screen = 'post' ): void {
		global $post;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates active post editor screen.
		$post = get_post( $post_id );
		set_current_screen( $screen );
		$this->assets->enqueue();
	}
}
