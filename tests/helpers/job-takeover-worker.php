<?php
/**
 * Independent expired-lease takeover worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args                              = pwmlang_worker_argv( array( 11 ) );
[ $job_id, $cursor, $result_file ] = array_slice( $args, 8 );
$database                          = pwmlang_bootstrap_wpdb_worker( $args );
$result                            = array();

try {
	$runner = new Job_Runner( new Job_Store( $database ), $database );
	$runner->register_handler(
		'test-takeover',
		new class( (int) $cursor ) implements Job_Handler {
			public function __construct( private int $cursor ) {}

			public function process( Job $job, int $batch_size ): Job {
				unset( $batch_size );
				return $job->advance( $this->cursor, $this->cursor, array(), true, $this->cursor );
			}
		}
	);
	$job              = $runner->run( $job_id );
	$result['status'] = $job->status();
	$result['cursor'] = $job->cursor();
} catch ( Throwable $error ) {
	$result['error'] = pwmlang_worker_error( $error );
}

pwmlang_worker_write_json( $result_file, $result );
