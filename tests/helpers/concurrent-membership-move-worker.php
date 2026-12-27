<?php
/**
 * Bounded second-connection worker for replacement row-lock tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 12 !== $argc ) {
	exit( 2 );
}

[
	,
	$db_host,
	$db_user,
	$db_password,
	$db_name,
	$table_prefix,
	$object_type,
	$object_id,
	$alternate_group_id,
	$ready_file,
	$signal_file,
	$result_file,
] = $argv;

$host = $db_host;
$port = 3306;
if ( preg_match( '/^(.+):([0-9]+)$/', $db_host, $matches ) ) {
	$host = $matches[1];
	$port = (int) $matches[2];
}

$outcome = array();

try {
	$database = new mysqli( $host, $db_user, $db_password, $db_name, $port );
	$database->query( 'SET SESSION innodb_lock_wait_timeout = 3' );
	file_put_contents( $ready_file, 'ready' );

	$deadline = microtime( true ) + 5.0;
	while ( ! file_exists( $signal_file ) && microtime( true ) < $deadline ) {
		usleep( 20000 );
	}
	if ( ! file_exists( $signal_file ) ) {
		throw new RuntimeException( 'Replacement did not signal destination selection.' );
	}

	$table  = 'post' === $object_type
		? $table_prefix . 'pwmlang_post_translations'
		: $table_prefix . 'pwmlang_term_translations';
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
			$query = $database->prepare(
				"INSERT INTO {$table} (group_id, post_id, language, created_at) VALUES (?, ?, ?, ?)"
			);
			$query->bind_param(
				'siss',
				$alternate_group_id,
				$row['post_id'],
				$row['language'],
				$row['created_at']
			);
		} else {
			$query = $database->prepare(
				"INSERT INTO {$table}
				(group_id, term_taxonomy_id, term_id, taxonomy, language, created_at)
				VALUES (?, ?, ?, ?, ?, ?)"
			);
			$query->bind_param(
				'siisss',
				$alternate_group_id,
				$row['term_taxonomy_id'],
				$row['term_id'],
				$row['taxonomy'],
				$row['language'],
				$row['created_at']
			);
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
		$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
	}
} catch ( Throwable $error ) {
	$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $outcome, JSON_THROW_ON_ERROR ) );
