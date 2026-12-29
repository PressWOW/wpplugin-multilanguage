<?php
/**
 * Synchronization operation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Sync\Sync_Operation;

final class Sync_Operation_Test extends TestCase {
	private const GROUP = '6d4aa52e-8d15-4f48-9e09-38df076fcb20';

	public function test_pending_operation_round_trips_the_existing_option_shape(): void {
		$state = $this->pending_op( 'a' )->to_array();

		self::assertSame( array( array( 'title' ), 'pending', 'pending' ), array( $state['field_keys'], $state['targets'][24]['status'], $state['targets'][24]['fields']['title']['status'] ) );
		self::assertSame( $state, Sync_Operation::from_array( $state )->to_array() );
	}

	public function test_completion_and_supersession_are_owned_transitions(): void {
		$state = $this->pending_op( 'b', 'term', 'category', 5, array( 'description' => 'Private' ), array( 'fr' => 9 ) )->supersede( 120 )->to_array();

		self::assertSame(
			array( true, true, 120, 'omitted', 'omitted' ),
			array( $state['complete'], $state['superseded'], $state['completed_at'], $state['targets'][9]['status'], $state['targets'][9]['fields']['description']['status'] )
		);
	}

	public function test_public_array_redacts_only_canonical_values(): void {
		$operation = $this->pending_op( 'c', 'post', 'book', 3, array( 'title' => 'Secret source value' ), array( 'de' => 4 ) );

		self::assertArrayHasKey( 'values', $operation->to_array() );
		self::assertArrayNotHasKey( 'values', $operation->to_public_array() );
		self::assertSame( str_repeat( 'c', 64 ), $operation->to_public_array()['id'] );
	}

	public function test_sync_factory_owns_deterministic_identity_without_reordering_fields(): void {
		$first  = Sync_Operation::for_sync( 'post', 'page', self::GROUP, 12, array_combine( array( 'title', 'status' ), array( 'Canonical title', 'publish' ) ), array_combine( array( 'fr', 'de' ), array( 36, 24 ) ), 100 );
		$second = Sync_Operation::for_sync( 'post', 'page', self::GROUP, 12, array_combine( array( 'status', 'title' ), array( 'publish', 'Canonical title' ) ), array_combine( array( 'de', 'fr' ), array( 24, 36 ) ), 100 );

		self::assertSame( $first->id(), $second->id() );
		self::assertSame( array( 'title', 'status' ), $first->to_array()['field_keys'] );
	}

	public function test_target_result_updates_progress_and_rejects_unknown_targets(): void {
		$field_res   = static fn( string $status, string $error ): array => array( 'title' => array_combine( array( 'status', 'error' ), array( $status, $error ) ) );
		$operation   = $this->pending_op( 'e' );
		$failed_meta = $field_res( 'failed', RuntimeException::class );
		$failed      = $operation->with_target_result( 24, 'failed', RuntimeException::class, $failed_meta );

		self::assertSame(
			array( $operation->id(), 12, 'failed', RuntimeException::class, 'failed', false ),
			array( $failed->id(), $failed->source_id, $failed->targets[24]['status'], $failed->targets[24]['error'], $failed->targets[24]['fields']['title']['status'], $failed->is_complete() )
		);

		$completed = $operation->with_target_result( 24, 'complete', '', $field_res( 'complete', '' ) )->with_completion( true, 120 );
		self::assertTrue( $completed->is_complete() );
		self::assertSame( array( 'title' ), $completed->completed_field_keys() );

		$this->expectException( DomainException::class );
		$operation->with_target_result( 99, 'failed', RuntimeException::class, $failed_meta );
	}

	/**
	 * @dataProvider invalid_operation_provider
	 *
	 * @param array<string, mixed> $changes Invalid state overrides.
	 */
	public function test_rehydration_rejects_malformed_nested_state( array $changes ): void {
		$valid = $this->pending_op( 'd', 'post', 'page', 1, array( 'title' => 'Value' ), array( 'de' => 2 ) )->to_array();

		$this->expectException( DomainException::class );
		Sync_Operation::from_array( array_replace_recursive( $valid, $changes ) );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public function invalid_operation_provider(): array {
		return array(
			'invalid identifier'  => array( array( 'id' => 'short' ) ),
			'unknown kind'        => array( array( 'kind' => 'comment' ) ),
			'bad target status'   => array( array( 'targets' => array( 2 => array( 'status' => 'running' ) ) ) ),
			'bad field status'    => array( array( 'targets' => array( 2 => array( 'fields' => array( 'title' => array( 'status' => 'running' ) ) ) ) ) ),
			'premature timestamp' => array( array( 'completed_at' => 99 ) ),
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, int>   $targets
	 */
	private function pending_op( string $id_char, string $kind = 'post', string $type = 'page', int $source_id = 12, array $values = array( 'title' => 'Canonical title' ), array $targets = array( 'de' => 24 ) ): Sync_Operation {
		return Sync_Operation::pending( str_repeat( $id_char, 64 ), $kind, $type, self::GROUP, $source_id, $values, $targets, 100 );
	}
}
