<?php
/**
 * REST background-job status and controls.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Jobs_Controller extends REST_Controller {

	protected $rest_base = 'jobs';

	public function __construct( private Job_Store $jobs, private Job_Runner $runner ) {}

	public function register_routes(): void {
		$perm = fn(): true|WP_Error => $this->manage_options_permission( __( 'You are not allowed to inspect background jobs.', 'presswow-multilanguage' ) );
		$args = REST_Schemas::arg_set( 'job_id' );
		$this->route( '', $this->endpoint( 'GET', 'list_jobs', $perm ) );
		foreach ( array( 'run', 'retry' ) as $action ) {
			$this->route( '/(?P<id>[A-Za-z0-9_-]+)/' . $action, $this->endpoint( 'POST', $action, $perm, $args ) );
		}
	}

	public function list_jobs(): WP_REST_Response {
		return rest_ensure_response( array_map( array( $this, 'prepare_job' ), $this->jobs->all() ) );
	}

	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			return rest_ensure_response( $this->prepare_job( $this->runner->run( (string) $request['id'] ) ) );
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_job_locked', __( 'The background job is unavailable or currently locked.', 'presswow-multilanguage' ), 409 );
		}
	}

	public function retry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->jobs->get( (string) $request['id'] );
		if ( null === $job ) {
			return $this->error( 'pwmlang_job_failed', __( 'The background job was not found.', 'presswow-multilanguage' ), 404 );
		}
		try {
			$retry = $job->retry();
			if ( ! $this->jobs->replace_if_matches( $job, $retry ) ) {
				return $this->error( 'pwmlang_job_locked', __( 'The background job changed concurrently.', 'presswow-multilanguage' ), 409 );
			}
			$this->runner->schedule();
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_job_failed', __( 'The background job could not be retried.', 'presswow-multilanguage' ), 500 );
		}
		return rest_ensure_response( $this->prepare_job( $retry ) );
	}

	/** @return array<string, mixed> */
	private function prepare_job( Job $job ): array {
		$state = $job->to_array();
		unset( $state['payload'] );
		return $state;
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::obj(
			array(
				'id'         => REST_Schemas::str( pattern: '^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$', max: 128 ),
				'type'       => REST_Schemas::str( pattern: '^[a-z0-9][a-z0-9._-]{0,63}$', max: 64 ),
				'status'     => REST_Schemas::str( values: array( 'pending', 'running', 'complete', 'failed', 'cancelling', 'cancelled' ) ),
				'cursor'     => 'int0',
				'processed'  => 'int0',
				'succeeded'  => 'int0',
				'failed'     => 'int0',
				'failed_ids' => REST_Schemas::arr( 'int1', Job::FAILED_ID_LIMIT ),
				'attempts'   => 'int0',
				'last_error' => REST_Schemas::str( max: Job::ERROR_BYTE_LIMIT ),
				'created_at' => 'int1',
				'updated_at' => 'int1',
			),
			title: 'pwmlang-job'
		);
	}
}
