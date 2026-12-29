<?php
/**
 * Independent translated-option compare-and-swap worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args = pwmlang_worker_argv( array( 14 ) );
[ $language, $option, $worker_path, $ready_file, $trigger_file, $result_file ] = array_slice( $args, 8 );
$worker_database = pwmlang_bootstrap_wpdb_worker( $args );

pwmlang_worker_run_json(
	$result_file,
	static function ( array $result ) use ( $worker_database, $language, $option, $worker_path, $ready_file, $trigger_file ): array {
		$repository = new Option_Value_Repository(
			$worker_database,
			new Language_Mutation_Barrier( $worker_database ),
			new Language_Availability( new Settings_Repository( $worker_database ) ),
			static function ( int $attempt ) use ( $ready_file, $trigger_file ): void {
				if ( 0 === $attempt ) {
					pwmlang_worker_barrier( $ready_file, $trigger_file, 'ready', 5.0, 'The concurrent option trigger timed out.' );
				}
			}
		);
		$repository->write( $language, $option, $worker_path, 'value-' . $worker_path );
		$result['ok'] = true;

		return $result;
	}
);
