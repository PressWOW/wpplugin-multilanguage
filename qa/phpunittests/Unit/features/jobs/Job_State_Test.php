<?php
/**
 * Background job state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;

require_once dirname( __DIR__, 3 ) . '/Support/job-store-functions.php';

final class Job_State_Test extends TestCase {
	public function test_job_round_trips_only_serializable_state(): void {
		$job    = Job::create( 'type-backfill', array_combine( array( 'object_kind', 'object_type', 'language' ), array( 'post', 'page', 'de' ) ), 'fixed-id' );
		$legacy = $job->to_array();
		unset( $legacy['last_error'] );

		self::assertSame( $job->to_array(), Job::from_array( $job->to_array() )->to_array() );
		self::assertSame( array( 'pending', 0, '' ), array( $job->status(), $job->cursor(), Job::from_array( $legacy )->to_array()['last_error'] ) );
	}

	public function test_batch_progress_and_failures_are_bounded(): void {
		$job      = Job::create( 'type-backfill', array(), 'fixed-id' )->start()->advance( 50, 48, range( 1, 200 ), false );
		$complete = $job->start()->advance( 50, 0, array(), true );
		$retry    = $complete->retry();

		self::assertSame( array( 'pending', 50, 50, 48, 2 ), array( $job->status(), $job->cursor(), $job->processed(), $job->succeeded(), $job->failed() ) );
		self::assertCount( Job::FAILED_ID_LIMIT, $job->failed_ids() );
		self::assertSame( 'failed', $complete->status() );
		self::assertSame( array( 'pending', 0, array(), 0 ), array( $retry->status(), $retry->cursor(), $retry->failed_ids(), $retry->failed() ) );
	}

	public function test_execution_errors_are_bounded_and_manual_retry_clears_quarantine(): void {
		$message = str_repeat( 'x', Job::ERROR_BYTE_LIMIT + 100 );
		$job     = Job::create( 'type-backfill', array(), 'execution-failure' )->start()->record_error( $message, false );
		self::assertSame( 1, $job->to_array()['attempts'] );

		$job = $job->start()->advance( 10, 10, array(), false, 10 );
		self::assertSame( 0, $job->to_array()['attempts'], 'A successful batch resets consecutive handler failures.' );

		$failed = $job->start()->record_error( $message, true );
		self::assertSame( array( 'failed', Job::ERROR_BYTE_LIMIT, 1 ), array( $failed->status(), strlen( $failed->to_array()['last_error'] ), $failed->to_array()['attempts'] ) );

		$retry = $failed->retry();
		self::assertSame( array( 'pending', '', 0 ), array( $retry->status(), $retry->to_array()['last_error'], $retry->to_array()['attempts'] ) );
	}

	/**
	 * @dataProvider invalid_payload_provider
	 *
	 * @param array<string, mixed> $payload Invalid payload.
	 */
	public function test_job_rejects_runtime_objects_and_oversized_payloads( array $payload ): void {
		$this->expectException( DomainException::class );
		Job::create( 'type-backfill', $payload );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public function invalid_payload_provider(): array {
		$deep = array_reduce( range( 1, 12 ), static fn( array $a ): array => array( 'nested' => $a ), array( 'value' => true ) );
		$many = array_combine( array_map( static fn( int $i ): string => 'item-' . $i, range( 0, 299 ) ), range( 0, 299 ) );

		return array(
			'runtime object' => array( array( 'handler' => static fn(): bool => true ) ),
			'bytes'          => array( array( 'value' => str_repeat( 'x', Job::PAYLOAD_BYTE_LIMIT + 1 ) ) ),
			'depth'          => array( $deep ),
			'items'          => array( $many ),
		);
	}

	public function test_completed_history_is_evicted_before_active_work(): void {
		$stored = array();
		for ( $index = 0; $index < Job_Store::JOB_LIMIT; ++$index ) {
			$job                  = Job::create( 'bounded-test', array(), 'job-' . $index );
			$stored[ $job->id() ] = ( 0 === $index ? $job->start()->advance( 1, 1, array(), true ) : $job )->to_array();
		}

		$next = Job_Store::append_to_states( $stored, array( Job::create( 'bounded-test', array(), 'new-job' ) ) );
		self::assertCount( Job_Store::JOB_LIMIT, $next );
		self::assertArrayNotHasKey( 'job-0', $next );
		self::assertArrayHasKey( 'new-job', $next );
	}

	public function test_unique_batch_skips_equivalent_active_work(): void {
		$existing = Job::create( 'type-backfill', array( 'type' => 'page' ), 'existing' );
		$next     = Job_Store::append_to_states(
			array( $existing->id() => $existing->to_array() ),
			array( Job::create( 'type-backfill', array( 'type' => 'page' ), 'candidate' ) ),
			array( 'type-backfill' => 'type' )
		);

		self::assertSame( array( 'existing' ), array_keys( $next ) );
	}

	public function test_phase_cursor_state_survives_rehydration_and_explicit_retry_restarts_the_state_machine(): void {
		$running = Job::create( 'language-code-change', array_combine( array( 'old_code', 'new_code', 'phase', 'phase_cursor' ), array( 'de', 'it', 2, 40 ) ), 'phase-state-test' )->start();
		$stored  = Job::from_array( $running->advance_with_payload( array_merge( $running->payload(), array( 'phase_cursor' => 41 ) ), 1, 0, array( 41 ), true, 1 )->to_array() );
		$retry   = $stored->retry();

		self::assertSame( array( 2, 41, 'failed' ), array( $stored->payload()['phase'], $stored->payload()['phase_cursor'], $stored->status() ) );
		self::assertSame( array( 'pending', 0, 0, 0 ), array( $retry->status(), $retry->cursor(), $retry->payload()['phase'], $retry->payload()['phase_cursor'] ) );
	}
}
