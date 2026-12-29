<?php
/**
 * Conditional administration assets.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Admin_Assets implements Hookable {

	private bool $list_assets_enqueued = false;

	public function __construct( private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
	}

	public function enqueue( mixed $hook = '' ): void {
		$is_settings = is_string( $hook ) && in_array( $hook, array( 'settings_page_' . Settings_Page::MENU_SLUG, 'admin_page_' . Language_Deletion_Page::MENU_SLUG ), true );
		$screen      = List_Table_Support::screen();
		$is_list     = is_string( $hook ) && List_Table_Support::is_linked_screen( $this->types, $screen );
		if ( ! $is_settings && ! $is_list ) {
			return;
		}
		wp_enqueue_style( 'pwmlang-admin', ( defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '' ) . 'assets/css/admin.css', array( 'wp-theme' ), defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '' );
		if ( $is_list ) {
			$this->list_assets_enqueued = true;
			$this->enqueue_bundle( 'pwmlang-admin-list', 'admin', 'pwmlangAdminList', array( 'linkedTaxonomies' => $this->types->linked_taxonomies() ), 'edit' === ( $screen->base ?? '' ) ? array( 'inline-edit-post' ) : array() );
		}
		if ( $is_settings ) {
			$config = array(
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'settingsPath' => '/pwmlang/v1/settings',
			);
			$this->enqueue_bundle( 'pwmlang-settings', 'settings', 'pwmlangSettings', $config );
		}
	}

	public function admin_body_class( mixed $classes ): mixed {
		return is_string( $classes ) && $this->list_assets_enqueued ? $classes . ' pwmlang-list-screen' : $classes;
	}

	/**
	 * @param array<string, mixed> $config     Inline bootstrap configuration.
	 * @param array<int, string>   $extra_deps Additional script dependencies.
	 */
	private function enqueue_bundle( string $handle, string $entry, string $global_name, array $config, array $extra_deps = array() ): void {
		$url     = defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '';
		$path    = defined( 'PWMLANG_PATH' ) ? (string) PWMLANG_PATH : '';
		$version = defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '';
		$asset   = is_readable( "{$path}build/{$entry}.asset.php" ) ? require "{$path}build/{$entry}.asset.php" : array();
		$deps    = array_merge( is_array( $asset ) ? array_filter( (array) ( $asset['dependencies'] ?? array() ), 'is_string' ) : array(), $extra_deps );
		$args    = array(
			'in_footer' => true,
			'strategy'  => 'defer',
		);
		wp_enqueue_script( $handle, "{$url}build/{$entry}.js", array_values( array_unique( $deps ) ), is_array( $asset ) ? (string) ( $asset['version'] ?? $version ) : $version, $args );
		wp_add_inline_script( $handle, "window.{$global_name} = " . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		wp_set_script_translations( $handle, 'presswow-multilanguage', $path . 'languages' );
	}
}
