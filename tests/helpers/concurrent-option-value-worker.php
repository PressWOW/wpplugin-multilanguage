<?php
/**
 * Independent translated-option compare-and-swap worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 14 !== $argc ) {
	exit( 2 );
}

$wp_root             = $argv[1];
$plugin_root         = $argv[2];
$db_host             = $argv[3];
$db_user             = $argv[4];
$db_password         = $argv[5];
$db_name             = $argv[6];
$worker_table_prefix = $argv[7];
$language            = $argv[8];
$option              = $argv[9];
$worker_path         = $argv[10];
$ready_file          = $argv[11];
$trigger_file        = $argv[12];
$result_file         = $argv[13];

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

function wp_debug_backtrace_summary(): string {
	return '';
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$worker_database = new wpdb( $db_user, $db_password, $db_name, $db_host );
$worker_database->set_prefix( $worker_table_prefix );

$result = array();
try {
	$languages  = new PressWOW\MultiLanguage\Languages\Language_Availability(
		new PressWOW\MultiLanguage\Options\Settings_Repository( $worker_database )
	);
	$repository = new PressWOW\MultiLanguage\Options\Option_Value_Repository(
		$worker_database,
		new PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $worker_database ),
		$languages,
		static function ( int $attempt ) use ( $ready_file, $trigger_file ): void {
			if ( 0 !== $attempt ) {
				return;
			}
			file_put_contents( $ready_file, 'ready' );
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $trigger_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			if ( ! file_exists( $trigger_file ) ) {
				throw new RuntimeException( 'The concurrent option trigger timed out.' );
			}
		}
	);
	$repository->write( $language, $option, $worker_path, 'value-' . $worker_path );
	$result['ok'] = true;
} catch ( Throwable $error ) {
	$result['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $result, JSON_THROW_ON_ERROR ) );
