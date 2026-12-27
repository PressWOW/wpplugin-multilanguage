<?php
/**
 * REST background-job status and controls.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use Throwable;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

final class Jobs_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'jobs';

	public function __construct(
		private Job_Store $jobs,
		private Job_Runner $runner
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_jobs' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
				'schema'              => array( $this, 'get_public_item_schema' ),
			)
		);
		foreach ( array( 'run', 'retry' ) as $action ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/(?P<id>[A-Za-z0-9_-]+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => 'run' === $action ? array( $this, 'run' ) : array( $this, 'retry' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => array(
						'id' => array(
							'type'              => 'string',
							'pattern'           => '^[A-Za-z0-9_-]{1,128}$',
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
					'schema'              => array( $this, 'get_public_item_schema' ),
				)
			);
		}
	}

	public function list_jobs(): WP_REST_Response {
		return rest_ensure_response( array_map( array( $this, 'prepare_job' ), $this->jobs->all() ) );
	}

	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$job = $this->runner->run( (string) $request['id'] );
		} catch ( Throwable ) {
			return new WP_Error( 'pwmlang_job_locked', __( 'The background job is unavailable or currently locked.', 'presswow-multilanguage' ), array( 'status' => 409 ) );
		}

		return rest_ensure_response( $this->prepare_job( $job ) );
	}

	public function retry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->jobs->get( (string) $request['id'] );
		if ( null === $job ) {
			return new WP_Error( 'pwmlang_job_failed', __( 'The background job was not found.', 'presswow-multilanguage' ), array( 'status' => 404 ) );
		}
		try {
			$retry = $job->retry();
			if ( ! $this->jobs->replace_if_matches( $job, $retry ) ) {
				return new WP_Error( 'pwmlang_job_locked', __( 'The background job changed concurrently.', 'presswow-multilanguage' ), array( 'status' => 409 ) );
			}
			$this->runner->schedule();
		} catch ( Throwable ) {
			return new WP_Error( 'pwmlang_job_failed', __( 'The background job could not be retried.', 'presswow-multilanguage' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( $this->prepare_job( $retry ) );
	}

	public function permission(): true|WP_Error {
		return current_user_can( 'manage_options' )
		? true
		: new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to inspect background jobs.', 'presswow-multilanguage' ), array( 'status' => is_user_logged_in() ? 403 : 401 ) );
	}

	public function mutation_permission(): true|WP_Error {
		return $this->permission();
	}

	/** @return array<string, mixed> */
	private function prepare_job( Job $job ): array {
		$state = $job->to_array();
		unset( $state['payload'] );

		return $state;
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-job',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'type', 'status', 'cursor', 'processed', 'succeeded', 'failed', 'failed_ids', 'attempts', 'last_error', 'created_at', 'updated_at' ),
			'properties'           => array(
				'id'         => array(
					'type'      => 'string',
					'pattern'   => '^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$',
					'maxLength' => 128,
				),
				'type'       => array(
					'type'      => 'string',
					'pattern'   => '^[a-z0-9][a-z0-9._-]{0,63}$',
					'maxLength' => 64,
				),
				'status'     => array(
					'type' => 'string',
					'enum' => array( 'pending', 'running', 'complete', 'failed' ),
				),
				'cursor'     => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'processed'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'succeeded'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'failed'     => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'failed_ids' => array(
					'type'     => 'array',
					'maxItems' => Job::FAILED_ID_LIMIT,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'attempts'   => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'last_error' => array(
					'type'      => 'string',
					'maxLength' => Job::ERROR_BYTE_LIMIT,
				),
				'created_at' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'updated_at' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
	}
}
