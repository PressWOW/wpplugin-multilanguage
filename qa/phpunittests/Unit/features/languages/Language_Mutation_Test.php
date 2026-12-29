<?php
/**
 * Staged language mutation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Mutation;

final class Language_Mutation_Test extends TestCase {

	public function test_code_change_and_deletion_transitions(): void {
		$mutation = Language_Mutation::code_change( 'fr', 'code-job' );
		$state    = $mutation->to_array();
		self::assertSame( array( 'changing', 'fr', 'code-job' ), array( $state['state'], $state['target_code'], $state['job_id'] ) );
		self::assertSame( $state, Language_Mutation::from_array( $state )->to_array() );
		self::assertTrue( $mutation->accepts_canonical_writes() );
		self::assertSame( 'fr', $mutation->storage_alias() );

		$rehydrated = Language_Mutation::from_array(
			array(
				'state'       => 'changing',
				'target_code' => 'fr',
			)
		);
		self::assertSame( array( 'changing', 'fr', 'fr' ), array( $rehydrated->state(), $rehydrated->target_code(), $rehydrated->storage_alias() ) );

		$finalizing = Language_Mutation::code_change( 'fr' )->prepare_code_finalization();
		self::assertSame( 'finalizing', $finalizing->state() );
		self::assertFalse( $finalizing->accepts_canonical_writes() );

		$cancelling = $finalizing->cancel();
		self::assertSame( array( 'cancelling', 'finalizing', 'fr' ), array( $cancelling->state(), $cancelling->operation(), $cancelling->storage_alias() ) );

		$deletion = Language_Mutation::deletion( 'en', true, 'delete-job' )->cancel();
		self::assertSame(
			array(
				'state'            => 'cancelling',
				'replacement_code' => 'en',
				'prior_active'     => true,
				'job_id'           => 'delete-job',
				'operation'        => 'deleting',
			),
			$deletion->to_array()
		);
		self::assertTrue( $deletion->is_deletion() && $deletion->prior_active() );
	}

	/**
	 * @dataProvider invalid_state_provider
	 * @param array<string, mixed> $state Invalid stored state.
	 */
	public function test_rehydration_rejects_malformed_persisted_state( array $state ): void {
		$this->expectException( DomainException::class );
		Language_Mutation::from_array( $state );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public function invalid_state_provider(): array {
		$row = static fn( string $state, array $extra = array() ): array => array( array_merge( array( 'state' => $state ), $extra ) );
		return array(
			'unknown state'       => $row( 'done' ),
			'missing target'      => $row( 'changing' ),
			'invalid code'        => $row( 'changing', array( 'target_code' => 'fra' ) ),
			'missing operation'   => $row( 'cancelling', array( 'target_code' => 'fr' ) ),
			'wrong deletion data' => $row(
				'deleting',
				array(
					'replacement_code' => 'en',
					'prior_active'     => 'yes',
				)
			),
		);
	}
}
