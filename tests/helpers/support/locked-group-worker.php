<?php
/**
 * Shared runner for locked translation-group second-connection workers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/wpdb-worker-bootstrap.php';

function pwmlang_run_locked_group_worker( array $args, array $initial, callable $action ): void {
	[ $object_type, $object_id, $param, $ready_file, $result_file ] = array_slice( $args, 8, 5 );
	pwmlang_worker_run_json(
		$result_file,
		static function ( array $outcome ) use ( $args, $object_type, $object_id, $param, $ready_file, $action ): array {
			$database              = pwmlang_bootstrap_wpdb_worker( $args );
			$checkpoint            = static function ( string $name ) use ( $ready_file ): void {
				if ( 'group_locked' === $name ) {
					pwmlang_worker_write_file( $ready_file, 'locked' );
					usleep( 500000 );
				}
			};
			[ , , $posts, $terms ] = pwmlang_worker_repos( $database, $checkpoint );
			$repository            = 'post' === $object_type ? $posts : $terms;

			return $action( $database, $repository, $object_type, (int) $object_id, $param, $outcome );
		},
		$initial
	);
}
