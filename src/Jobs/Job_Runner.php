<?php
/**
 * Bounded background job runner.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use RuntimeException;
use wpdb;

/**
 * Runs one bounded batch per cron or authenticated administrator request.
 */
final class Job_Runner implements Hookable {

	public const CRON_HOOK = 'pwmlang_run_jobs';

	public const LOCK_PREFIX = 'pwmlang_job_lock_';

	public const LOCK_TTL = 300;

	public const MAX_ATTEMPTS = 3;

	/**
	 * Runtime-only handlers, never persisted.
	 *
	 * @var array<string, object>
	 */
	private array $handlers = array();

	public function __construct( private Job_Store $store, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled' ) );
		add_action( 'admin_init', array( $this, 'maybe_run_admin_request' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ), 101 );
	}

	/**
	 * Register a runtime handler object.
	 */
	public function register_handler( string $type, object $handler ): void {
		if ( ! method_exists( $handler, 'process' ) ) {
			throw new DomainException( 'A job handler must expose process().' );
		}

		$this->handlers[ $type ] = $handler;
	}

	/**
	 * Schedule asynchronous work without duplicate cron events.
	 */
	public function schedule(): void {
		if ( $this->store->has_runnable() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 1, self::CRON_HOOK );
		}
	}

	/**
	 * Recover persisted work after activation, reactivation, or a lost request.
	 */
	public function ensure_scheduled(): void {
		$this->schedule();
	}

	/**
	 * Run the oldest pending job.
	 */
	public function run_next(): ?Job {
		$job = $this->store->next_pending();

		return null === $job ? null : $this->run( $job->id() );
	}

	/**
	 * WordPress action callback for one scheduled batch.
	 */
	public function run_scheduled(): void {
		$this->run_next();
	}

	/**
	 * Run one exact bounded job batch under an atomic option lock.
	 */
	public function run( string $job_id ): Job {
		$job = $this->store->get( $job_id );
		if ( null === $job ) {
			throw new DomainException( 'The requested job does not exist.' );
		}

		if ( $job->is_terminal() ) {
			return $job;
		}

		$lease = Option_Lease::acquire( self::lock_name( $job_id ), self::LOCK_TTL, $this->wpdb );
		if ( null === $lease ) {
			$this->schedule();
			return $job;
		}

		try {
			$current = $this->store->get( $job_id );
			if ( null === $current ) {
				$this->schedule();
				return $job;
			}
			$job = $current;
			if ( $job->is_terminal() ) {
				$this->schedule();
				return $job;
			}

			$running = $job->start();
			if ( ! $this->store->replace_if_matches( $job, $running ) ) {
				$this->schedule();
				return $this->current_or( $job );
			}
			if ( ! $lease->renew( self::LOCK_TTL ) ) {
				$this->schedule();
				return $this->current_or( $running );
			}

			try {
				$handler = $this->handlers[ $job->type() ] ?? null;
				if ( null === $handler ) {
					throw new RuntimeException( 'No handler is registered for the background job.' );
				}

				/**
				 * Filters the bounded background-job batch size.
				 *
				 * @param int    $size     Requested batch size.
				 * @param string $job_type Stable job type.
				 */
				$batch_size = (int) apply_filters( 'pwmlang_batch_size', 100, $job->type() );
				$batch_size = min( 500, max( 1, $batch_size ) );
				$result     = $handler->process( $running, $batch_size );
				$this->validate_result( $running, $result );
			} catch ( \Throwable $error ) {
				if ( ! $lease->renew( self::LOCK_TTL ) ) {
					$this->schedule();
					return $this->current_or( $running );
				}

				$message = '' === $error->getMessage() ? get_class( $error ) : $error->getMessage();
				$failed  = $running->record_error( $message, self::MAX_ATTEMPTS <= $running->to_array()['attempts'] + 1 );
				if ( ! $this->store->replace_if_matches( $running, $failed ) ) {
					$this->schedule();
					return $this->current_or( $running );
				}
				$this->schedule();

				return $failed;
			}

			if ( ! $lease->renew( self::LOCK_TTL ) ) {
				$this->schedule();
				return $this->current_or( $running );
			}
			if ( ! $this->store->replace_if_matches( $running, $result ) ) {
				$this->schedule();
				return $this->current_or( $running );
			}
			$this->schedule();

			return $result;
		} finally {
			$lease->release();
		}
	}

	/**
	 * Validate that a handler returned monotonic state for the claimed attempt.
	 */
	private function validate_result( Job $running, mixed $result ): void {
		if ( ! $result instanceof Job ) {
			throw new RuntimeException( 'The background job handler returned invalid state.' );
		}

		$running_state = $running->to_array();
		$result_state  = $result->to_array();
		if (
			$result->id() !== $running->id()
			|| $result->type() !== $running->type()
			|| 'running' === $result->status()
			|| $result_state['attempts'] !== $running_state['attempts']
			|| $result->cursor() < $running->cursor()
			|| $result->processed() < $running->processed()
			|| $result->succeeded() < $running->succeeded()
			|| $result->failed() < $running->failed()
		) {
			throw new RuntimeException( 'The background job handler returned invalid state.' );
		}
	}

	/**
	 * Return current authoritative state after another owner won a race.
	 */
	private function current_or( Job $fallback ): Job {
		return $this->store->get( $fallback->id() ) ?? $fallback;
	}

	/**
	 * Return the deterministic lease option for one exact job.
	 */
	public static function lock_name( string $job_id ): string {
		return self::LOCK_PREFIX . md5( $job_id );
	}

	/**
	 * Authenticated administrator runner seam.
	 */
	public function maybe_run_admin_request(): void {
		$requested = isset( $_REQUEST['pwmlang_run_jobs'] ) && is_scalar( $_REQUEST['pwmlang_run_jobs'] )
		? sanitize_text_field( wp_unslash( (string) $_REQUEST['pwmlang_run_jobs'] ) )
		: '';
		if ( '1' !== $requested ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to run multilingual background jobs.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'pwmlang_run_jobs' );
		$this->run_next();
	}

	/**
	 * Clear cron and ephemeral locks without deleting persisted work.
	 */
	public static function deactivate( wpdb $wpdb ): void {
		wp_unschedule_hook( self::CRON_HOOK );
		Job_Store::clear_locks( $wpdb );
	}
}
