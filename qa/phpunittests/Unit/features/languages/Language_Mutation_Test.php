<?php
/**
 * Staged language mutation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Language_Mutation;
use PHPUnit\Framework\TestCase;

/**
 * Verifies validated mutation shapes and transitions.
 */
final class Language_Mutation_Test extends TestCase {

	public function test_code_change_round_trips_the_legacy_array_format(): void {
		$mutation = Language_Mutation::code_change( 'fr', 'code-job' );

		self::assertSame(
			array(
				'state'       => 'changing',
				'target_code' => 'fr',
				'alias'       => 'fr',
				'job_id'      => 'code-job',
			),
			$mutation->to_array()
		);
		self::assertSame( $mutation->to_array(), Language_Mutation::from_array( $mutation->to_array() )->to_array() );
		self::assertTrue( $mutation->accepts_canonical_writes() );
		self::assertSame( 'fr', $mutation->storage_alias() );
	}

	public function test_legacy_code_change_without_redundant_alias_is_normalized(): void {
		$mutation = Language_Mutation::from_array(
			array(
				'state'       => 'changing',
				'target_code' => 'fr',
			)
		);

		self::assertSame( 'fr', $mutation->to_array()['alias'] );
	}

	public function test_code_change_owns_finalization_and_cancellation_transitions(): void {
		$finalizing = Language_Mutation::code_change( 'fr' )->prepare_code_finalization();

		self::assertSame( 'finalizing', $finalizing->state() );
		self::assertFalse( $finalizing->accepts_canonical_writes() );

		$cancelling = $finalizing->cancel();
		self::assertSame( 'cancelling', $cancelling->state() );
		self::assertSame( 'finalizing', $cancelling->operation() );
		self::assertSame( 'fr', $cancelling->storage_alias() );
	}

	public function test_deletion_preserves_activation_across_cancellation(): void {
		$mutation = Language_Mutation::deletion( 'en', true, 'delete-job' )->cancel();

		self::assertSame(
			array(
				'state'            => 'cancelling',
				'replacement_code' => 'en',
				'prior_active'     => true,
				'job_id'           => 'delete-job',
				'operation'        => 'deleting',
			),
			$mutation->to_array()
		);
		self::assertTrue( $mutation->is_deletion() );
		self::assertTrue( $mutation->prior_active() );
	}

	/**
	 * @dataProvider invalid_state_provider
	 *
	 * @param array<string, mixed> $state Invalid stored state.
	 */
	public function test_rehydration_rejects_malformed_persisted_state( array $state ): void {
		$this->expectException( DomainException::class );
		Language_Mutation::from_array( $state );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function invalid_state_provider(): array {
		return array(
			'unknown state'       => array( array( 'state' => 'done' ) ),
			'missing target'      => array( array( 'state' => 'changing' ) ),
			'invalid code'        => array(
				array(
					'state'       => 'changing',
					'target_code' => 'fra',
					'alias'       => 'fra',
				),
			),
			'mismatched alias'    => array(
				array(
					'state'       => 'changing',
					'target_code' => 'fr',
					'alias'       => 'de',
				),
			),
			'missing operation'   => array(
				array(
					'state'       => 'cancelling',
					'target_code' => 'fr',
					'alias'       => 'fr',
				),
			),
			'wrong deletion data' => array(
				array(
					'state'            => 'deleting',
					'replacement_code' => 'en',
					'prior_active'     => 'yes',
				),
			),
		);
	}
}
