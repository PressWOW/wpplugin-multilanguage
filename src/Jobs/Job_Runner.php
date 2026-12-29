<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use RuntimeException;
use Throwable;
use wpdb;

final class Job_Runner implements Hookable {

	public const CRON_HOOK    = 'pwmlang_run_jobs';
	public const LOCK_PREFIX  = 'pwmlang_job_lock_';
	public const LOCK_TTL     = 300;
	public const MAX_ATTEMPTS = 3;

	/** @var array<string, Job_Handler> */
	private array $handlers = array();

	public function __construct( private Job_Store $store, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ), 101 );
	}
	public function register_handler( string $type, Job_Handler $handler ): void {
		$this->handlers[ $type ] = $handler;
	}
	public function schedule(): void {
		if ( $this->store->has_runnable() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 1, self::CRON_HOOK );
		}
	}
	public function ensure_scheduled(): void {
		$this->schedule();
	}
	public function run_next(): ?Job {
		$job = $this->store->next_pending();
		return null === $job ? null : $this->run( $job->id() );
	}
	public function run_scheduled(): void {
		$this->run_next();
	}

	public function run( string $job_id ): Job {
		$job = $this->store->get( $job_id ) ?? throw new DomainException( 'The requested job does not exist.' );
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
			if ( null === $current || $current->is_terminal() ) {
				return $current ?? $job;
			}
			$running = $current->start();
			if ( ! $this->store->replace_if_matches( $current, $running ) ) {
				return $this->store->get( $current->id() ) ?? $current;
			}
			if ( ! $lease->renew( self::LOCK_TTL ) ) {
				return $this->store->get( $running->id() ) ?? $running;
			}
			try {
				$handler = $this->handlers[ $current->type() ] ?? throw new RuntimeException( 'No handler is registered for the background job.' );
				/** Filters the bounded background-job batch size. */
				$next = $handler->process( $running, min( 500, max( 1, (int) apply_filters( 'pwmlang_batch_size', 100, $current->type() ) ) ) );
				if ( $next->id() !== $running->id() || $next->type() !== $running->type() || 'running' === $next->status() || $next->attempts() !== $running->attempts() || $next->cursor() < $running->cursor() || $next->processed() < $running->processed() || $next->succeeded() < $running->succeeded() || $next->failed() < $running->failed() ) {
					throw new RuntimeException( 'The background job handler returned invalid state.' );
				}
			} catch ( Throwable $error ) {
				$next = $running->record_error( '' === $error->getMessage() ? get_class( $error ) : $error->getMessage(), self::MAX_ATTEMPTS <= $running->attempts() + 1 );
			}
			return $lease->renew( self::LOCK_TTL ) && $this->store->replace_if_matches( $running, $next ) ? $next : ( $this->store->get( $running->id() ) ?? $running );
		} finally {
			$lease->release();
			$this->schedule();
		}
	}

	public static function lock_name( string $job_id ): string {
		return self::LOCK_PREFIX . md5( $job_id );
	}
	public static function deactivate( wpdb $wpdb ): void {
		wp_unschedule_hook( self::CRON_HOOK );
		Job_Store::clear_locks( $wpdb );
	}
}
