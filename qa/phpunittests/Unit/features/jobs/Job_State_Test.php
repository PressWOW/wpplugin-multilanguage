<?php
/**
 * Background job state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/job-store-functions.php';

/**
 * Verifies bounded, serializable job state transitions.
 */
final class Job_State_Test extends TestCase {

	public function test_job_round_trips_only_serializable_state(): void {
		$job = Job::create(
			'type-backfill',
			array(
				'object_kind' => 'post',
				'object_type' => 'page',
				'language'    => 'de',
			),
			'fixed-id'
		);

		self::assertSame( $job->to_array(), Job::from_array( $job->to_array() )->to_array() );
		self::assertSame( 'pending', $job->status() );
		self::assertSame( 0, $job->cursor() );

		$legacy = $job->to_array();
		unset( $legacy['last_error'] );
		self::assertSame( '', Job::from_array( $legacy )->to_array()['last_error'] );
	}

	public function test_batch_progress_and_failures_are_bounded(): void {
		$job = Job::create( 'type-backfill', array(), 'fixed-id' )
			->start()
			->advance( 50, 48, range( 1, 200 ), false );

		self::assertSame( 'pending', $job->status() );
		self::assertSame( 50, $job->cursor() );
		self::assertSame( 50, $job->processed() );
		self::assertSame( 48, $job->succeeded() );
		self::assertSame( 2, $job->failed() );
		self::assertCount( Job::FAILED_ID_LIMIT, $job->failed_ids() );

		$complete = $job->start()->advance( 50, 0, array(), true );
		self::assertSame( 'failed', $complete->status() );

		$retry = $complete->retry();
		self::assertSame( 'pending', $retry->status() );
		self::assertSame( 0, $retry->cursor() );
		self::assertSame( array(), $retry->failed_ids() );
		self::assertSame( 0, $retry->failed() );
	}

	public function test_job_rejects_runtime_objects_and_invalid_state(): void {
		$this->expectException( DomainException::class );
		Job::create( 'type-backfill', array( 'handler' => static fn(): bool => true ) );
	}

	public function test_execution_errors_are_bounded_and_manual_retry_clears_quarantine(): void {
		$message = str_repeat( 'x', Job::ERROR_BYTE_LIMIT + 100 );
		$job     = Job::create( 'type-backfill', array(), 'execution-failure' )
			->start()
			->record_error( $message, false );
		self::assertSame( 1, $job->to_array()['attempts'] );

		$job = $job->start()->advance( 10, 10, array(), false, 10 );
		self::assertSame( 0, $job->to_array()['attempts'], 'A successful batch resets consecutive handler failures.' );

		$failed = $job->start()->record_error( $message, true );

		self::assertSame( 'failed', $failed->status() );
		self::assertSame( Job::ERROR_BYTE_LIMIT, strlen( $failed->to_array()['last_error'] ) );
		self::assertSame( 1, $failed->to_array()['attempts'] );

		$retry = $failed->retry();
		self::assertSame( 'pending', $retry->status() );
		self::assertSame( '', $retry->to_array()['last_error'] );
		self::assertSame( 0, $retry->to_array()['attempts'] );
	}

	/**
	 * @dataProvider oversized_payload_provider
	 *
	 * @param array<string, mixed> $payload Invalid payload.
	 */
	public function test_job_bounds_payload_bytes_depth_and_item_count( array $payload ): void {
		$this->expectException( DomainException::class );
		Job::create( 'type-backfill', $payload );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function oversized_payload_provider(): array {
		$deep = array( 'value' => true );
		for ( $index = 0; $index < 12; ++$index ) {
			$deep = array( 'nested' => $deep );
		}

		$many = array();
		for ( $index = 0; $index < 300; ++$index ) {
			$many[ 'item-' . $index ] = $index;
		}

		return array(
			'bytes' => array( array( 'value' => str_repeat( 'x', Job::PAYLOAD_BYTE_LIMIT + 1 ) ) ),
			'depth' => array( $deep ),
			'items' => array( $many ),
		);
	}

	public function test_completed_history_is_evicted_before_active_work(): void {
		$stored = array();
		for ( $index = 0; $index < Job_Store::JOB_LIMIT; ++$index ) {
			$job = Job::create( 'bounded-test', array(), 'job-' . $index );
			if ( 0 === $index ) {
				$job = $job->start()->advance( 1, 1, array(), true );
			}
			$stored[ $job->id() ] = $job->to_array();
		}

		$next = Job_Store::append_to_states( $stored, array( Job::create( 'bounded-test', array(), 'new-job' ) ) );

		self::assertCount( Job_Store::JOB_LIMIT, $next );
		self::assertArrayNotHasKey( 'job-0', $next );
		self::assertArrayHasKey( 'new-job', $next );
	}

	public function test_unique_batch_skips_equivalent_active_work(): void {
		$existing  = Job::create( 'type-backfill', array( 'type' => 'page' ), 'existing' );
		$candidate = Job::create( 'type-backfill', array( 'type' => 'page' ), 'candidate' );

		$next = Job_Store::append_to_states(
			array( $existing->id() => $existing->to_array() ),
			array( $candidate ),
			array( 'type-backfill' => 'type' )
		);

		self::assertSame( array( 'existing' ), array_keys( $next ) );
	}
}
