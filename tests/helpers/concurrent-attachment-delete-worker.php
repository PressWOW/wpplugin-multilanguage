<?php
/**
 * Real WordPress worker for concurrent shared attachment deletion.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 5 !== $argc ) {
	exit( 2 );
}

[ , $wp_root, $attachment_id, $start_file, $result_file ] = $argv;
require rtrim( $wp_root, '/\\' ) . '/wp-load.php';

$deadline = microtime( true ) + 10;
while ( ! is_file( $start_file ) && microtime( true ) < $deadline ) {
	usleep( 10000 );
}

$result = wp_delete_attachment( (int) $attachment_id, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Worker IPC result.
file_put_contents(
	$result_file,
	wp_json_encode(
		array(
			'deleted' => $result instanceof WP_Post,
			'exists'  => null !== get_post( (int) $attachment_id ),
		)
	)
);
