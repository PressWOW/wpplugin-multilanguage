<?php
/**
 * Bounded second-connection worker for replacement row-lock tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/worker-barrier.php';

[
	,
	$db_host,
	$db_user,
	$db_password,
	$db_name,
	$worker_prefix,
	$object_type,
	$object_id,
	$alternate_group_id,
	$ready_file,
	$signal_file,
	$result_file,
] = pwmlang_worker_argv( array( 12 ) );

$host    = preg_match( '/^(.+):([0-9]+)$/', $db_host, $matches ) ? $matches[1] : $db_host;
$port    = isset( $matches[2] ) ? (int) $matches[2] : 3306;
$outcome = array();

try {
	// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Dedicated second raw connection for row-lock race test.
	$database = new mysqli( $host, $db_user, $db_password, $db_name, $port );
	$database->query( 'SET SESSION innodb_lock_wait_timeout = 3' );
	pwmlang_worker_barrier( $ready_file, $signal_file, 'ready', 5.0, 'Replacement did not signal destination selection.' );

	$table  = $worker_prefix . ( 'post' === $object_type ? 'pwmlang_post_translations' : 'pwmlang_term_translations' );
	$column = 'post' === $object_type ? 'post_id' : 'term_taxonomy_id';
	$database->begin_transaction();

	$query = $database->prepare( "SELECT * FROM {$table} WHERE {$column} = ? FOR UPDATE" );
	$query->bind_param( 'i', $object_id );
	$query->execute();
	$row = $query->get_result()->fetch_assoc();
	$query->close();

	$outcome['affected_rows'] = 0;
	if ( is_array( $row ) ) {
		$query = $database->prepare( "DELETE FROM {$table} WHERE {$column} = ?" );
		$query->bind_param( 'i', $object_id );
		$query->execute();
		$query->close();

		if ( 'post' === $object_type ) {
			$query = $database->prepare( "INSERT INTO {$table} (group_id, post_id, language, created_at) VALUES (?, ?, ?, ?)" );
			$query->bind_param( 'siss', $alternate_group_id, $row['post_id'], $row['language'], $row['created_at'] );
		} else {
			$query = $database->prepare( "INSERT INTO {$table} (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at) VALUES (?, ?, ?, ?, ?, ?)" );
			$query->bind_param( 'siisss', $alternate_group_id, $row['term_taxonomy_id'], $row['term_id'], $row['taxonomy'], $row['language'], $row['created_at'] );
		}
		$query->execute();
		$query->close();
		$outcome['affected_rows'] = 1;
	}
	$database->commit();
	$database->close();
} catch ( mysqli_sql_exception $error ) {
	if ( in_array( $error->getCode(), array( 1205, 1213 ), true ) ) {
		$outcome['affected_rows'] = 0;
		$outcome['conflict']      = true;
	} else {
		$outcome['error'] = pwmlang_worker_error( $error );
	}
} catch ( Throwable $error ) {
	$outcome['error'] = pwmlang_worker_error( $error );
}

pwmlang_worker_write_json( $result_file, $outcome );
