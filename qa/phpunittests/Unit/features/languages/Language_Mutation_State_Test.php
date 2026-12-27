<?php
/**
 * Staged language mutation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;

/**
 * Verifies staged aliases and write availability independently of persistence.
 */
final class Language_Mutation_State_Test extends TestCase {

	public function test_code_change_alias_remains_canonical_until_publication(): void {
		$state = new Language_Mutation_View(
			$this->settings(
				array(
					'en' => array(
						'state'       => 'changing',
						'target_code' => 'gb',
						'alias'       => 'gb',
					),
				)
			)
		);

		self::assertSame( 'en', $state->canonical_code( 'gb' ) );
		self::assertSame( array( 'en', 'gb' ), $state->storage_codes( 'gb' ) );
		self::assertTrue( $state->codes_match( 'en', 'gb' ) );
		self::assertTrue( $state->accepts_content_writes( 'en' ) );
		self::assertTrue( $state->is_frozen( 'gb' ) );
		self::assertSame( array( 'en' => 22 ), $state->canonicalize_map( array( 'gb' => 22 ) ) );
	}

	public function test_finalizing_code_change_blocks_writes_but_keeps_internal_aliases(): void {
		$state = new Language_Mutation_View(
			$this->settings(
				array(
					'en' => array(
						'state'       => 'finalizing',
						'target_code' => 'gb',
						'alias'       => 'gb',
					),
				)
			)
		);

		self::assertFalse( $state->accepts_content_writes( 'en' ) );
		self::assertSame( 'en', $state->canonical_code( 'gb' ) );
		self::assertSame( array( 'en', 'gb' ), $state->storage_codes( 'en' ) );
	}

	public function test_deletion_state_is_unavailable_and_reserves_its_replacement(): void {
		$state = new Language_Mutation_View(
			$this->settings(
				array(
					'de' => array(
						'state'            => 'deleting',
						'replacement_code' => 'en',
						'prior_active'     => true,
					),
				),
				false
			)
		);

		self::assertTrue( $state->is_deleting( 'de' ) );
		self::assertTrue( $state->replacement_is_reserved( 'en' ) );
		self::assertFalse( $state->accepts_content_writes( 'de' ) );
		self::assertSame( array( 'de' ), $state->storage_codes( 'de' ) );
	}

	public function test_code_change_transitions_publish_the_target_and_retire_the_source(): void {
		$settings = $this->settings( array() );

		$settings = Language_Mutation_Commands::apply_plan_code_change( $settings, 'en', 'gb', 'code-job' );
		self::assertSame( 'changing', ( new Language_Mutation_View( $settings ) )->mutation( 'en' )['state'] ?? null );

		$settings = Language_Mutation_Commands::apply_prepare_code_finalization( $settings, 'en', 'gb' );
		self::assertFalse( ( new Language_Mutation_View( $settings ) )->accepts_content_writes( 'en' ) );

		$settings = Language_Mutation_Commands::apply_finalize_code_change( $settings, 'en', 'gb' );
		self::assertArrayNotHasKey( 'en', $settings['languages'] );
		self::assertArrayHasKey( 'gb', $settings['languages'] );
		self::assertSame( 'gb', $settings['default_language'] );
		self::assertSame( array( 'en' ), $settings['retired_language_codes'] );
		self::assertSame( array(), ( new Language_Mutation_View( $settings ) )->mutations() );
	}

	public function test_deletion_cancellation_restores_prior_activation(): void {
		$allowed = array();
		$checker = static function ( string $code, bool $active ) use ( &$allowed ): void {
			$allowed[] = array( $code, $active );
		};

		$settings = Language_Mutation_Commands::apply_plan_delete( $this->settings( array() ), 'de', 'en', 'delete-job' );
		self::assertFalse( $settings['languages']['de']['active'] );

		$settings = Language_Mutation_Commands::apply_cancel( $settings, 'de' );
		$settings = Language_Mutation_Commands::apply_finalize_cancellation( $settings, 'de', $checker );

		self::assertTrue( $settings['languages']['de']['active'] );
		self::assertSame( array( array( 'de', true ) ), $allowed );
		self::assertNull( ( new Language_Mutation_View( $settings ) )->mutation( 'de' ) );
	}

	public function test_failed_initial_deletion_reservation_can_be_rolled_back_exactly_once(): void {
		$settings = Language_Mutation_Commands::apply_plan_delete( $this->settings( array() ), 'de', 'en', 'delete-job' );

		$first = Language_Mutation_Commands::apply_rollback_planned( $settings, 'de', 'another-job' );
		self::assertFalse( $first['rolled_back'] );

		$second = Language_Mutation_Commands::apply_rollback_planned( $first['settings'], 'de', 'delete-job' );
		self::assertTrue( $second['rolled_back'] );
		self::assertTrue( $second['settings']['languages']['de']['active'] );

		$third = Language_Mutation_Commands::apply_rollback_planned( $second['settings'], 'de', 'delete-job' );
		self::assertFalse( $third['rolled_back'] );
	}

	/**
	 * Create representative normalized settings.
	 *
	 * @param array<string, array<string, mixed>> $mutations Mutations.
	 * @return array<string, mixed>
	 */
	private function settings( array $mutations, bool $de_active = true ): array {
		return array(
			'languages'              => array(
				'en' => array( 'active' => true ),
				'de' => array( 'active' => $de_active ),
			),
			'default_language'       => 'en',
			'language_mutations'     => $mutations,
			'retired_language_codes' => array(),
		);
	}
}
