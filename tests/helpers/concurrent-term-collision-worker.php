<?php
/**
 * Independent core term-write worker for collision races.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 13 !== $argc ) {
	exit( 2 );
}

[
	,
	$wp_root,
	$plugin_root,
	$db_host,
	$db_user,
	$db_password,
	$db_name,
	$db_table_prefix,
	$user_id,
	$operation_json,
	$ready_file,
	$start_file,
	$result_file,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'DB_HOST', $db_host );
define( 'DB_USER', $db_user );
define( 'DB_PASSWORD', $db_password );
define( 'DB_NAME', $db_name );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'term-race-auth-key' );
define( 'SECURE_AUTH_KEY', 'term-race-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'term-race-logged-in-key' );
define( 'NONCE_KEY', 'term-race-nonce-key' );
define( 'AUTH_SALT', 'term-race-auth-salt' );
define( 'SECURE_AUTH_SALT', 'term-race-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'term-race-logged-in-salt' );
define( 'NONCE_SALT', 'term-race-nonce-salt' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated WordPress bootstrap requires its resolved test prefix.
$table_prefix           = $db_table_prefix;
$_SERVER['HTTP_HOST']   = 'example.org';
$_SERVER['REQUEST_URI'] = '/';

require ABSPATH . 'wp-settings.php';
require rtrim( $plugin_root, '/\\' ) . '/presswow-multilanguage.php';
pwmlang_init();

$operation = json_decode( $operation_json, true, 512, JSON_THROW_ON_ERROR );
$outcome   = array(
	'success'  => false,
	'conflict' => false,
);

try {
	global $wpdb;
	wp_set_current_user( (int) $user_id );
	add_filter(
		'pre_insert_term',
		static function ( string|WP_Error $term ) use ( $ready_file ): string|WP_Error {
			file_put_contents( $ready_file, wp_json_encode( array( 'phase' => 'insert_after_preflight' ) ) );
			usleep( 200000 );
			return $term;
		},
		PHP_INT_MIN + 2
	);
	add_filter(
		'wp_update_term_parent',
		static function ( int $parent ) use ( $ready_file ): int {
			file_put_contents( $ready_file, wp_json_encode( array( 'phase' => 'update_after_preflight' ) ) );
			usleep( 200000 );
			return $parent;
		},
		PHP_INT_MIN + 1
	);

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated process barrier.
	file_put_contents(
		$ready_file,
		wp_json_encode(
			array(
				'phase'         => 'ready',
				'connection_id' => (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ),
			)
		)
	);
	$deadline = microtime( true ) + 5;
	while ( ! file_exists( $start_file ) && microtime( true ) < $deadline ) {
		usleep( 10000 );
	}
	if ( ! file_exists( $start_file ) ) {
		throw new RuntimeException( 'The race barrier was not released.' );
	}
	file_put_contents( $ready_file, wp_json_encode( array( 'phase' => 'core_write' ) ) );

	$args = array(
		'parent'           => (int) $operation['parent'],
		'slug'             => (string) $operation['slug'],
		'pwmlang_language' => (string) $operation['language'],
	);
	if ( 'insert' === $operation['type'] ) {
		$result = wp_insert_term(
			(string) $operation['name'],
			(string) $operation['taxonomy'],
			$args
		);
	} else {
		$args['name'] = (string) $operation['name'];
		$result       = wp_update_term(
			(int) $operation['term_id'],
			(string) $operation['taxonomy'],
			$args
		);
	}

	if ( $result instanceof WP_Error ) {
		$outcome['conflict'] = in_array( $result->get_error_code(), array( 'term_exists', 'duplicate_term_slug', 'pwmlang_term_collision_busy' ), true );
		$outcome['code']     = $result->get_error_code();
	} else {
		$outcome['success'] = true;
		$outcome['term_id'] = (int) $result['term_id'];
	}
	file_put_contents( $ready_file, wp_json_encode( array( 'phase' => 'core_returned' ) ) );
} catch ( PressWOW\MultiLanguage\Terms\Term_Update_Exception $error ) {
	$outcome['conflict'] = 'term_exists' === $error->error()->get_error_code();
	$outcome['code']     = $error->error()->get_error_code();
} catch ( Throwable $error ) {
	$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

remove_all_actions( 'shutdown' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated worker result.
file_put_contents( $result_file, wp_json_encode( $outcome, JSON_THROW_ON_ERROR ) );
