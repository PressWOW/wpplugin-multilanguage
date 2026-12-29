<?php
/**
 * Bounded second-connection worker for translation-group integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Repository_Conflict;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args          = pwmlang_worker_argv( array( 12 ) );
$worker_prefix = $args[7];
[ $group_id, $term_taxonomy_id, $ready_file, $result_file ] = array_slice( $args, 8 );
$database = pwmlang_bootstrap_wpdb_worker( $args );
$outcome  = array( 'conflict' => false );

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Race worker lock-timeout setup and final row read.
try {
	$database->query( 'SET SESSION innodb_lock_wait_timeout = 3' );
	pwmlang_worker_write_json( $ready_file, array( 'connection_id' => pwmlang_worker_mysql_conn_id( $database ) ) );
	[ , , , $terms ] = pwmlang_worker_repos( $database );
	$terms->insert_member( (int) $term_taxonomy_id, 900000001, 'post_tag', 'en', $group_id );
} catch ( Repository_Conflict $error ) {
	$outcome['conflict'] = true;
	$outcome['message']  = $error->getMessage();
} catch ( Throwable $error ) {
	$outcome['error'] = pwmlang_worker_error( $error );
}

$outcome['rows'] = $database->get_results(
	$database->prepare( 'SELECT group_id, taxonomy, language FROM %i WHERE group_id = %s', $worker_prefix . 'pwmlang_term_translations', $group_id ),
	ARRAY_A
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
pwmlang_worker_write_json( $result_file, $outcome );
