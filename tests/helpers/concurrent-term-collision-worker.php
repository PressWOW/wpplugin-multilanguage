<?php
/**
 * Independent core term-write worker for collision races.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Generated\Plugin_Kernel;
use PressWOW\MultiLanguage\Plugin;
use PressWOW\MultiLanguage\Terms\Term_Update_Exception;

require_once __DIR__ . '/support/worker-barrier.php';

$args = pwmlang_worker_argv( array( 13 ) );
[ $user_id, $operation_json, $ready_file, $start_file, $result_file ] = array_slice( $args, 8 );

$pwmlang_wp_worker = array(
	'args'            => $args,
	'salt_prefix'     => 'term-race',
	'set_http_server' => true,
);
require __DIR__ . '/support/wp-worker-bootstrap.php';

require_once $pwmlang_plugin_root . '/presswow-multilanguage.php';
if ( ! Plugin_Kernel::boot() ) {
	throw new RuntimeException( 'Failed to boot PressWOW Multi-Language in worker.' );
}
if ( Plugin::initialized() instanceof Plugin ) {
	require_once PWMLANG_PATH . 'src/functions.php';
}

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
			pwmlang_worker_write_json( $ready_file, array( 'phase' => 'insert_after_preflight' ) );
			usleep( 200000 );
			return $term;
		},
		PHP_INT_MIN + 2
	);
	add_filter(
		'wp_update_term_parent',
		static function ( int $parent_term_id ) use ( $ready_file ): int {
			pwmlang_worker_write_json( $ready_file, array( 'phase' => 'update_after_preflight' ) );
			usleep( 200000 );
			return $parent_term_id;
		},
		PHP_INT_MIN + 1
	);

	pwmlang_worker_write_json(
		$ready_file,
		array(
			'phase'         => 'ready',
			'connection_id' => pwmlang_worker_mysql_conn_id( $wpdb ),
		)
	);
	if ( ! pwmlang_worker_wait_for_file( $start_file, 5.0 ) ) {
		throw new RuntimeException( 'The race barrier was not released.' );
	}
	pwmlang_worker_write_json( $ready_file, array( 'phase' => 'core_write' ) );

	$term_args = array(
		'parent'           => (int) $operation['parent'],
		'slug'             => (string) $operation['slug'],
		'pwmlang_language' => (string) $operation['language'],
	);
	if ( 'insert' === $operation['type'] ) {
		$result = wp_insert_term( (string) $operation['name'], (string) $operation['taxonomy'], $term_args );
	} else {
		$term_args['name'] = (string) $operation['name'];
		$result            = wp_update_term( (int) $operation['term_id'], (string) $operation['taxonomy'], $term_args );
	}

	if ( $result instanceof WP_Error ) {
		$outcome['conflict'] = in_array( $result->get_error_code(), array( 'term_exists', 'duplicate_term_slug', 'pwmlang_term_collision_busy' ), true );
		$outcome['code']     = $result->get_error_code();
	} else {
		$outcome['success'] = true;
		$outcome['term_id'] = (int) $result['term_id'];
	}
	pwmlang_worker_write_json( $ready_file, array( 'phase' => 'core_returned' ) );
} catch ( Term_Update_Exception $error ) {
	$outcome['conflict'] = 'term_exists' === $error->error()->get_error_code();
	$outcome['code']     = $error->error()->get_error_code();
} catch ( Throwable $error ) {
	$outcome['error'] = pwmlang_worker_error( $error );
}

remove_all_actions( 'shutdown' );
pwmlang_worker_write_json( $result_file, $outcome );
