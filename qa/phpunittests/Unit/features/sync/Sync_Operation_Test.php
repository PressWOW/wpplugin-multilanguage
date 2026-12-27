<?php
/**
 * Synchronization operation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Sync\Sync_Operation;
use PHPUnit\Framework\TestCase;

/**
 * Verifies validated synchronization state and legacy serialization.
 */
final class Sync_Operation_Test extends TestCase {

	public function test_pending_operation_round_trips_the_existing_option_shape(): void {
		$operation = Sync_Operation::pending(
			str_repeat( 'a', 64 ),
			'post',
			'page',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			12,
			array( 'title' => 'Canonical title' ),
			array( 'de' => 24 ),
			100
		);
		$state     = $operation->to_array();

		self::assertSame( array( 'title' ), $state['field_keys'] );
		self::assertSame( 'pending', $state['targets'][24]['status'] );
		self::assertSame( 'pending', $state['targets'][24]['fields']['title']['status'] );
		self::assertSame( $state, Sync_Operation::from_array( $state )->to_array() );
	}

	public function test_completion_and_supersession_are_owned_transitions(): void {
		$operation = Sync_Operation::pending(
			str_repeat( 'b', 64 ),
			'term',
			'category',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			5,
			array( 'description' => 'Private' ),
			array( 'fr' => 9 ),
			100
		)->supersede( 120 );

		$state = $operation->to_array();
		self::assertTrue( $state['complete'] );
		self::assertTrue( $state['superseded'] );
		self::assertSame( 120, $state['completed_at'] );
		self::assertSame( 'omitted', $state['targets'][9]['status'] );
		self::assertSame( 'omitted', $state['targets'][9]['fields']['description']['status'] );
	}

	public function test_public_array_redacts_only_canonical_values(): void {
		$operation = Sync_Operation::pending(
			str_repeat( 'c', 64 ),
			'post',
			'book',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			3,
			array( 'title' => 'Secret source value' ),
			array( 'de' => 4 ),
			100
		);

		self::assertArrayHasKey( 'values', $operation->to_array() );
		self::assertArrayNotHasKey( 'values', $operation->to_public_array() );
		self::assertSame( str_repeat( 'c', 64 ), $operation->to_public_array()['id'] );
	}

	public function test_sync_factory_owns_deterministic_identity_without_reordering_fields(): void {
		$first  = Sync_Operation::for_sync(
			'post',
			'page',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			12,
			array(
				'title'  => 'Canonical title',
				'status' => 'publish',
			),
			array(
				'fr' => 36,
				'de' => 24,
			),
			100
		);
		$second = Sync_Operation::for_sync(
			'post',
			'page',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			12,
			array(
				'status' => 'publish',
				'title'  => 'Canonical title',
			),
			array(
				'de' => 24,
				'fr' => 36,
			),
			100
		);

		self::assertSame( $first->id(), $second->id() );
		self::assertSame( array( 'title', 'status' ), $first->to_array()['field_keys'] );
	}

	public function test_transition_validation_allows_progress_but_rejects_identity_changes(): void {
		$operation = Sync_Operation::pending(
			str_repeat( 'e', 64 ),
			'post',
			'page',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			12,
			array( 'title' => 'Canonical title' ),
			array( 'de' => 24 ),
			100
		);
		$progress  = $operation->to_array();

		$progress['targets'][24]['status']                    = 'failed';
		$progress['targets'][24]['error']                     = RuntimeException::class;
		$progress['targets'][24]['fields']['title']['status'] = 'failed';
		$progress['targets'][24]['fields']['title']['error']  = RuntimeException::class;

		self::assertSame( $progress, $operation->transition_to( $progress )->to_array() );

		$progress['source_id'] = 99;
		$this->expectException( DomainException::class );
		$operation->transition_to( $progress );
	}

	/**
	 * @dataProvider invalid_operation_provider
	 *
	 * @param array<string, mixed> $changes Invalid state overrides.
	 */
	public function test_rehydration_rejects_malformed_nested_state( array $changes ): void {
		$valid = Sync_Operation::pending(
			str_repeat( 'd', 64 ),
			'post',
			'page',
			'6d4aa52e-8d15-4f48-9e09-38df076fcb20',
			1,
			array( 'title' => 'Value' ),
			array( 'de' => 2 ),
			100
		)->to_array();

		$this->expectException( DomainException::class );
		Sync_Operation::from_array( array_replace_recursive( $valid, $changes ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function invalid_operation_provider(): array {
		return array(
			'invalid identifier'  => array( array( 'id' => 'short' ) ),
			'unknown kind'        => array( array( 'kind' => 'comment' ) ),
			'bad target status'   => array( array( 'targets' => array( 2 => array( 'status' => 'running' ) ) ) ),
			'bad field status'    => array( array( 'targets' => array( 2 => array( 'fields' => array( 'title' => array( 'status' => 'running' ) ) ) ) ) ),
			'premature timestamp' => array( array( 'completed_at' => 99 ) ),
		);
	}
}
