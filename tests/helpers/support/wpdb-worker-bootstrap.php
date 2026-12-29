<?php
/**
 * Shared bootstrap and WordPress stub functions for isolated wpdb workers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/worker-barrier.php';
require_once __DIR__ . '/worker-services.php';

$GLOBALS['pwmlang_worker_filters'] = array();

function is_multisite(): bool {
	return false;
}

function add_filter( string $hook_name, callable $callback ): bool {
	$GLOBALS['pwmlang_worker_filters'][ $hook_name ][] = $callback;
	return true;
}

function remove_filter( string $hook_name, callable $callback ): bool {
	foreach ( $GLOBALS['pwmlang_worker_filters'][ $hook_name ] ?? array() as $index => $registered ) {
		if ( $registered === $callback ) {
			unset( $GLOBALS['pwmlang_worker_filters'][ $hook_name ][ $index ] );
		}
	}
	return true;
}

function has_filter( string $hook_name ): bool {
	return ! empty( $GLOBALS['pwmlang_worker_filters'][ $hook_name ] );
}

function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['pwmlang_worker_filters'][ $hook_name ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function add_action( string $hook_name, callable $callback ): bool {
	return add_filter( $hook_name, $callback );
}

function do_action( string $hook_name, mixed ...$args ): void {
	foreach ( $GLOBALS['pwmlang_worker_filters'][ $hook_name ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}

function maybe_serialize( mixed $data ): mixed {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors WordPress core option serialization.
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
}

function maybe_unserialize( mixed $data ): mixed {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Mirrors WordPress core option deserialization.
	return is_string( $data ) && preg_match( '/^[aObis]:/', $data ) ? unserialize( $data ) : $data;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated wpdb worker option stubs.
function get_option( string $option, mixed $default_value = false ): mixed {
	global $wpdb;
	$pre = apply_filters( 'pre_option_' . $option, false, $option, $default_value );
	if ( false !== $pre ) {
		return $pre;
	}
	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option ) );
	return null === $value ? $default_value : maybe_unserialize( $value );
}

function update_option( string $option, mixed $value, mixed $autoload = null ): bool {
	global $wpdb;
	unset( $autoload );
	$old_value = get_option( $option, null );
	$updated   = false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)', $wpdb->options, $option, maybe_serialize( $value ), 'off' ) );
	if ( $updated ) {
		do_action( 'updated_option', $option, $old_value, $value );
	}
	return $updated;
}

function add_option( string $option, mixed $value = '', mixed $deprecated = '', mixed $autoload = null ): bool {
	global $wpdb;
	unset( $deprecated, $autoload );
	return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $option, maybe_serialize( $value ), 'off' ) );
}

function delete_option( string $option ): bool {
	global $wpdb;
	return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

function wp_cache_get(): false {
	return false;
}
function wp_cache_add(): bool {
	return true;
}
function wp_cache_incr(): int {
	return 2;
}
function wp_cache_delete(): bool {
	return true;
}
function clean_post_cache(): void {}
function clean_term_cache(): void {}
function wp_debug_backtrace_summary(): string {
	return '';
}
function is_wp_error( mixed $thing = null ): bool {
	return $thing instanceof WP_Error;
}
function current_time(): string {
	return gmdate( 'Y-m-d H:i:s' );
}
function wp_next_scheduled(): false {
	return false;
}
function wp_schedule_single_event(): bool {
	return true;
}
function sanitize_key( string $key ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ) ?? '';
}
function sanitize_text_field( string $value ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Isolated worker without wp-includes/formatting.php.
	return trim( strip_tags( $value ) );
}
function sanitize_locale_name( string $value ): string {
	return preg_replace( '/[^A-Za-z0-9_@.-]/', '', $value ) ?? '';
}
function wp_generate_uuid4(): string {
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
}
function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated worker stub for wp_json_encode().
	return json_encode( $value, $flags );
}

function pwmlang_bootstrap_wpdb_worker( array $args ): wpdb {
	[ , $wp_root, $plugin_root, $db_host, $db_user, $db_password, $db_name, $table_prefix ] = $args;
	defined( 'ABSPATH' ) || define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
	defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );
	defined( 'WP_DEBUG' ) || define( 'WP_DEBUG', false );
	defined( 'SAVEQUERIES' ) || define( 'SAVEQUERIES', false );
	require_once ABSPATH . WPINC . '/class-wpdb.php';
	require_once rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';
	$database = new wpdb( $db_user, $db_password, $db_name, $db_host );
	$database->set_prefix( $table_prefix );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated worker initializes global wpdb for option stubs.
	$GLOBALS['wpdb'] = $database;

	return $database;
}
