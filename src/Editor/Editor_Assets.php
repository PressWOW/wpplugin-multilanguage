<?php
/**
 * Gutenberg translation-sidebar assets.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Editor;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use WP_Post;
use WP_Screen;

/**
 * Loads the editor bundle only for editable enabled block-editor posts.
 */
final class Editor_Assets implements Hookable {

	public function __construct( private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = $this->current_post();
		if (
			! $screen instanceof WP_Screen
			|| ! $post instanceof WP_Post
			|| 'post' !== $screen->base
			|| $screen->post_type !== $post->post_type
			|| ! $this->types->is_linked_post_type( $post->post_type )
			|| ! use_block_editor_for_post( $post )
			|| ! current_user_can( 'edit_post', $post->ID )
		) {
			return;
		}

		$path    = defined( 'PWMLANG_PATH' ) ? (string) PWMLANG_PATH : '';
		$url     = defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '';
		$version = defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '';
		$asset   = is_readable( $path . 'build/editor.asset.php' )
		? require $path . 'build/editor.asset.php'
		: array();
		$asset   = is_array( $asset ) ? $asset : array();

		wp_enqueue_script(
			'pwmlang-editor',
			$url . 'build/editor.js',
			array_values(
				array_filter(
					(array) ( $asset['dependencies'] ?? array() ),
					'is_string'
				)
			),
			(string) ( $asset['version'] ?? $version ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'pwmlang-editor', 'presswow-multilanguage', $path . 'languages' );
		wp_enqueue_style(
			'pwmlang-editor',
			$url . 'assets/css/editor.css',
			array( 'wp-components', 'wp-theme' ),
			$version
		);

		$config = array(
			'enabled'         => true,
			'editor'          => 'block',
			'postId'          => $post->ID,
			'postType'        => $post->post_type,
			'nonce'           => wp_create_nonce( 'wp_rest' ),
			'editUrlTemplate' => admin_url( 'post.php' ) . '?post={id}&action=edit',
		);
		wp_add_inline_script(
			'pwmlang-editor',
			'window.pwmlangEditor = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}

	private function current_post(): ?WP_Post {
		global $post;
		if ( $post instanceof WP_Post ) {
			return $post;
		}

		return null;
	}
}
