<?php
/**
 * Real WordPress worker for concurrent shared attachment deletion.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/worker-barrier.php';

[ , $wp_root, $attachment_id, $start_file, $result_file ] = pwmlang_worker_argv( array( 5 ) );
require rtrim( $wp_root, '/\\' ) . '/wp-load.php';
pwmlang_worker_wait_for_file( $start_file, 10.0 );

$result = wp_delete_attachment( (int) $attachment_id, true );
pwmlang_worker_write_json(
	$result_file,
	array(
		'deleted' => $result instanceof WP_Post,
		'exists'  => null !== get_post( (int) $attachment_id ),
	)
);
