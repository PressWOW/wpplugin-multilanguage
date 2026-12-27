<?php
/**
 * Independent expired-lease takeover worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 11 !== $argc ) {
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
	$table_prefix,
	$job_id,
	$cursor,
	$result_file,
] = $argv;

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

function wp_generate_uuid4(): string {
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
	$hex      = bin2hex( $bytes );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
}

function wp_cache_delete(): bool {
	return true;
}

function wp_next_scheduled(): false {
	return false;
}

function wp_schedule_single_event(): bool {
	return true;
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$wpdb = new wpdb( $db_user, $db_password, $db_name, $db_host );
$wpdb->set_prefix( $table_prefix );

$result = array();
try {
	$store       = new PressWOW\MultiLanguage\Jobs\Job_Store( $wpdb );
	$runner      = new PressWOW\MultiLanguage\Jobs\Job_Runner( $store, $wpdb );
	$runner->register_handler(
		'test-takeover',
		new class( (int) $cursor ) {
			public function __construct( private int $cursor ) {}

			public function process(
				PressWOW\MultiLanguage\Jobs\Job $job,
				int $batch_size
			): PressWOW\MultiLanguage\Jobs\Job {
				unset( $batch_size );

				return $job->advance( $this->cursor, $this->cursor, array(), true, $this->cursor );
			}
		}
	);
	$job              = $runner->run( $job_id );
	$result['status'] = $job->status();
	$result['cursor'] = $job->cursor();
} catch ( Throwable $error ) {
	$result['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $result, JSON_THROW_ON_ERROR ) );
