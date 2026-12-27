<?php
/**
 * Plugin Name: PressWOW Multi-Language
 * Plugin URI: https://presswow.com/multilanguage
 * Update URI: https://console.presswow.com/plugins/presswow-multilanguage
 * Description: Folder-based multilingual content management for WordPress.
 * Version: 1.2.0
 * Requires at least: 7.2
 * Requires PHP: 8.5
 * Author: PressWOW
 * Author URI: https://presswow.com
 * License: MIT
 * Copyright: Copyright (c) 2026 Stefanie Hetjens
 * Text Domain: presswow-multilanguage
 * Domain Path: /languages
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PWMLANG_VERSION', '1.2.0' );
define( 'PWMLANG_FILE', __FILE__ );
define( 'PWMLANG_PATH', plugin_dir_path( __FILE__ ) );
define( 'PWMLANG_URL', plugin_dir_url( __FILE__ ) );
define( 'PWMLANG_BASENAME', plugin_basename( __FILE__ ) );

require_once PWMLANG_PATH . 'src/Generated/Plugin_Kernel.php';

/**
 * Check the minimum supported PHP and WordPress versions.
 *
 * Optional version arguments provide a deterministic integration-test seam.
 *
 * @param string|null $php_version       PHP version, or null for the runtime version.
 * @param string|null $wordpress_version WordPress version, or null for the runtime version.
 * @return bool True when the plugin can initialize.
 */
function pwmlang_check_requirements( ?string $php_version = null, ?string $wordpress_version = null ): bool {
	if ( null === $php_version && null === $wordpress_version ) {
		return \PressWOW\MultiLanguage\Generated\Plugin_Kernel::check_requirements();
	}

	global $wp_version;

	$minimum_php_value = ( new ReflectionClassConstant( \PressWOW\MultiLanguage\Generated\Plugin_Kernel::class, 'MINIMUM_PHP' ) )->getValue();
	$minimum_wp_value  = ( new ReflectionClassConstant( \PressWOW\MultiLanguage\Generated\Plugin_Kernel::class, 'MINIMUM_WP' ) )->getValue();
	$minimum_php       = is_string( $minimum_php_value ) ? $minimum_php_value : '';
	$minimum_wp        = is_string( $minimum_wp_value ) ? $minimum_wp_value : '';

	$php_version                   = $php_version ?? PHP_VERSION;
	$wordpress_version             = $wordpress_version ?? (string) $wp_version;
	$php_version_unsupported       = version_compare( $php_version, $minimum_php, '<' );
	$wordpress_version_unsupported = version_compare( explode( '-', $wordpress_version )[0], explode( '-', $minimum_wp )[0], '<' );

	if ( ! $php_version_unsupported && ! $wordpress_version_unsupported ) {
		return true;
	}

	add_action(
		'admin_notices',
		static function () use ( $php_version_unsupported, $wordpress_version_unsupported, $minimum_php, $minimum_wp ): void {
			$errors = array();

			if ( $php_version_unsupported ) {
				$errors[] = sprintf(
					/* translators: %s: Required PHP version. */
					__( 'PressWOW Multi-Language requires PHP %s or higher.', 'presswow-multilanguage' ),
					$minimum_php
				);
			}

			if ( $wordpress_version_unsupported ) {
				$errors[] = sprintf(
					/* translators: %s: Required WordPress version. */
					__( 'PressWOW Multi-Language requires WordPress %s or higher.', 'presswow-multilanguage' ),
					$minimum_wp
				);
			}

			foreach ( $errors as $error ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html( $error )
				);
			}
		}
	);

	return false;
}

/**
 * Load the production dependency autoloader.
 *
 * @return bool True when dependencies are available.
 */
function pwmlang_load_autoloader(): bool {
	return \PressWOW\MultiLanguage\Generated\Plugin_Kernel::load_autoloader();
}

/**
 * Load the plugin runtime after all plugins are available.
 */
function pwmlang_init(): void {
	\PressWOW\MultiLanguage\Generated\Plugin_Kernel::boot(
		static function (): void {
			require_once PWMLANG_PATH . 'src/functions.php';
			\PressWOW\MultiLanguage\Plugin::instance()->init();
		}
	);
}
add_action( 'plugins_loaded', 'pwmlang_init' );

/**
 * Register native WordPress updates from PressWOW Console.
 */
function pwmlang_init_update_checker(): void {
	\PressWOW\MultiLanguage\Generated\Plugin_Kernel::init_update_checker();
}
add_action( 'init', 'pwmlang_init_update_checker' );

/**
 * Preserve all multilingual data and refresh WordPress rewrite rules.
 */
function pwmlang_activate(): void {
	global $wpdb;
	( new \PressWOW\MultiLanguage\Bootstrap\Lifecycle_Module() )->compose( $wpdb )->activation->run();
}

/**
 * Preserve all multilingual data and refresh WordPress rewrite rules.
 */
function pwmlang_deactivate(): void {
	global $wpdb;
	( new \PressWOW\MultiLanguage\Bootstrap\Lifecycle_Module() )->compose( $wpdb )->deactivation->run();
}

\PressWOW\MultiLanguage\Generated\Plugin_Kernel::register_lifecycle_hooks(
	'pwmlang_activate',
	'pwmlang_deactivate',
	false,
	false,
	true,
	true
);
