<?php
/**
 * Shared global-scope WordPress bootstrap for full wp-settings.php workers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/worker-barrier.php';
require_once __DIR__ . '/worker-services.php';

[
	,
	$pwmlang_wp_root,
	$pwmlang_plugin_root,
	$pwmlang_db_host,
	$pwmlang_db_user,
	$pwmlang_db_password,
	$pwmlang_db_name,
	$pwmlang_table_prefix,
]                    = $pwmlang_wp_worker['args'];
$pwmlang_salt_prefix = $pwmlang_wp_worker['salt_prefix'] ?? 'worker';
$pwmlang_plugin_root = rtrim( $pwmlang_plugin_root, '/\\' );

define( 'ABSPATH', rtrim( $pwmlang_wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'DB_NAME', $pwmlang_db_name );
define( 'DB_USER', $pwmlang_db_user );
define( 'DB_PASSWORD', $pwmlang_db_password );
define( 'DB_HOST', $pwmlang_db_host );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
foreach ( array( 'AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE' ) as $pwmlang_k ) {
	$pwmlang_slug = $pwmlang_salt_prefix . '-' . strtolower( str_replace( '_', '-', $pwmlang_k ) );
	define( $pwmlang_k . '_KEY', $pwmlang_slug . '-key' );
	define( $pwmlang_k . '_SALT', $pwmlang_slug . '-salt' );
}
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_USE_THEMES', false );

if ( ! empty( $pwmlang_wp_worker['set_http_server'] ) ) {
	$_SERVER['HTTP_HOST']   = 'example.org';
	$_SERVER['REQUEST_URI'] = '/';
}

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress bootstrap requires its resolved test prefix.
$table_prefix            = $pwmlang_table_prefix;
$GLOBALS['table_prefix'] = $table_prefix;
// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

require ABSPATH . 'wp-settings.php';
require_once $pwmlang_plugin_root . '/vendor/autoload.php';
if ( ! empty( $pwmlang_wp_worker['load_test_factory'] ) ) {
	require_once $pwmlang_plugin_root . '/tests/phpunit/support/Translation_Service_Test_Factory.php';
}
