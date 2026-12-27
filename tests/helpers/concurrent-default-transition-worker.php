<?php
/**
 * Independent production-owned default-language transition worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 11 !== $argc ) {
	exit( 2 );
}

$wp_root             = $argv[1];
$plugin_root         = $argv[2];
$db_host             = $argv[3];
$db_user             = $argv[4];
$db_password         = $argv[5];
$db_name             = $argv[6];
$worker_table_prefix = $argv[7];
$ready_file          = $argv[8];
$trigger_file        = $argv[9];
$result_file         = $argv[10];

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_DEBUG', false );
define( 'SAVEQUERIES', false );

function is_multisite(): bool {
	return false;
}

function apply_filters( string $hook_name, mixed $value ): mixed {
	unset( $hook_name );

	return $value;
}

function has_filter(): bool {
	return false;
}

function add_filter(): bool {
	return true;
}

function do_action(): void {}

function maybe_serialize( mixed $value ): mixed {
	return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
}

function maybe_unserialize( mixed $value ): mixed {
	if ( ! is_string( $value ) || ! preg_match( '/^[aObis]:/', $value ) ) {
		return $value;
	}

	return unserialize( $value );
}

function wp_cache_delete(): bool {
	return true;
}

function sanitize_key( string $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ) ?? '';
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function sanitize_locale_name( string $value ): string {
	return preg_replace( '/[^A-Za-z0-9_@.-]/', '', $value ) ?? '';
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$worker_database = new wpdb( $db_user, $db_password, $db_name, $db_host );
$worker_database->set_prefix( $worker_table_prefix );

$result = array();
try {
	$transition = new PressWOW\MultiLanguage\Options\Default_Language_Transition(
		new PressWOW\MultiLanguage\Options\Option_Registry(),
		$worker_database,
		static function () use ( $ready_file, $trigger_file ): void {
			file_put_contents( $ready_file, 'ready' );
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $trigger_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			if ( ! file_exists( $trigger_file ) ) {
				throw new RuntimeException( 'The transition trigger timed out.' );
			}
		}
	);
	$validator = new PressWOW\MultiLanguage\Languages\Language_Validator(
		new PressWOW\MultiLanguage\Languages\Flag_Registry()
	);
	$registry  = new PressWOW\MultiLanguage\Languages\Language_Commands(
		$validator,
		new PressWOW\MultiLanguage\Options\Settings_Repository( $worker_database ),
		new PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator(),
		array( $transition, 'prepare' )
	);
	$registry->set_default( 'en' );
	$result['ok'] = true;
} catch ( Throwable $error ) {
	$result['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $result, JSON_THROW_ON_ERROR ) );
