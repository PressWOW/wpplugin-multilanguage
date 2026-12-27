<?php
/**
 * Conditional administration assets.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;

final class Admin_Assets implements Hookable {

	private bool $list_assets_enqueued = false;

	public function __construct( private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
	}

	public function enqueue( mixed $hook = '' ): void {
		if ( ! is_string( $hook ) ) {
			return;
		}
		$is_settings = in_array(
			$hook,
			array(
				'settings_page_' . Settings_Page::MENU_SLUG,
				'admin_page_' . Language_Deletion_Page::MENU_SLUG,
			),
			true
		);
		$is_list     = $this->is_multilingual_list_screen();
		if ( ! $is_settings && ! $is_list ) {
			return;
		}
		$url     = defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '';
		$path    = defined( 'PWMLANG_PATH' ) ? (string) PWMLANG_PATH : '';
		$version = defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '';
		wp_enqueue_style( 'pwmlang-admin', $url . 'assets/css/admin.css', array( 'wp-theme' ), $version );
		if ( $is_list ) {
			$this->list_assets_enqueued = true;
			$asset                      = is_readable( $path . 'build/admin.asset.php' ) ? require $path . 'build/admin.asset.php' : array();
			$dependencies               = is_array( $asset ) ? (array) ( $asset['dependencies'] ?? array() ) : array();
			$dependencies[]             = 'jquery';
			if ( $this->is_post_list_screen() ) {
				$dependencies[] = 'inline-edit-post';
			}
			wp_enqueue_script(
				'pwmlang-admin-list',
				$url . 'build/admin.js',
				array_values( array_unique( $dependencies ) ),
				is_array( $asset ) ? (string) ( $asset['version'] ?? $version ) : $version,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_localize_script(
				'pwmlang-admin-list',
				'pwmlangAdminList',
				array(
					'linkedTaxonomies'       => $this->types->linked_taxonomies(),
					'mixedLanguageMessage'   => __( 'Taxonomy changes are unavailable when selected posts use different languages.', 'presswow-multilanguage' ),
					'unknownLanguageMessage' => __( 'Taxonomy changes are unavailable because the post language could not be determined.', 'presswow-multilanguage' ),
				)
			);
			wp_set_script_translations( 'pwmlang-admin-list', 'presswow-multilanguage', $path . 'languages' );
		}
		if ( ! $is_settings ) {
			return;
		}
		$asset          = is_readable( $path . 'build/settings.asset.php' ) ? require $path . 'build/settings.asset.php' : array();
		$dependencies   = is_array( $asset ) ? (array) ( $asset['dependencies'] ?? array() ) : array();
		$dependencies[] = 'jquery-ui-sortable';
		wp_enqueue_script(
			'pwmlang-settings',
			$url . 'build/settings.js',
			array_values( array_unique( $dependencies ) ),
			is_array( $asset ) ? (string) ( $asset['version'] ?? $version ) : $version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'pwmlang-settings',
			'pwmlangSettings',
			array(
				'nonce'                => wp_create_nonce( 'wp_rest' ),
				'settingsPath'         => '/pwmlang/v1/settings',
				'savingMessage'        => __( 'Saving…', 'presswow-multilanguage' ),
				'savedMessage'         => __( 'Saved.', 'presswow-multilanguage' ),
				'failedMessage'        => __( 'The language change could not be saved.', 'presswow-multilanguage' ),
				/* translators: 1: Language being deleted. 2: Replacement language. */
				'deleteConfirmMessage' => __( 'Delete %1$s and move its content to %2$s? This cannot be undone after reassignment starts.', 'presswow-multilanguage' ),
			)
		);
	}

	public function admin_body_class( mixed $classes ): mixed {
		if ( ! is_string( $classes ) ) {
			return $classes;
		}

		return $this->list_assets_enqueued ? $classes . ' pwmlang-list-screen' : $classes;
	}

	private function is_multilingual_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}
		if ( 'edit' === $screen->base || 'upload' === $screen->base ) {
			$post_type = '' === (string) $screen->post_type ? 'attachment' : (string) $screen->post_type;

			return $this->types->is_linked_post_type( $post_type );
		}
		if ( 'edit-tags' === $screen->base && '' !== (string) $screen->taxonomy ) {
			return $this->types->is_linked_taxonomy( (string) $screen->taxonomy );
		}

		return false;
	}

	private function is_post_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof \WP_Screen && 'edit' === $screen->base;
	}
}
