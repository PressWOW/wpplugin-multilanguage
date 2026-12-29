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

\PressWOW\MultiLanguage\Generated\Plugin_Kernel::register_hooks();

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
	activation_requires_autoloader: true,
	deactivation_requires_autoloader: true
);
