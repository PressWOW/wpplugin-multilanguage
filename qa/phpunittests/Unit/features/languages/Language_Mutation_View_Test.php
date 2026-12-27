<?php
/**
 * Read-only language mutation view tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;
use ReflectionClass;

/** Locks the query boundary away from the mutable transition component. */
final class Language_Mutation_View_Test extends TestCase {

	public function test_view_owns_alias_reservation_and_availability_queries(): void {
		$view = new Language_Mutation_View(
			array(
				'languages'          => array(
					'en' => array( 'active' => true ),
					'de' => array( 'active' => false ),
				),
				'language_mutations' => array(
					'en' => array(
						'state'       => 'changing',
						'target_code' => 'gb',
						'alias'       => 'gb',
					),
				),
			)
		);

		self::assertSame( 'en', $view->canonical_code( 'gb' ) );
		self::assertSame( array( 'en', 'gb' ), $view->storage_codes( 'gb' ) );
		self::assertTrue( $view->target_is_reserved( 'gb' ) );
		self::assertTrue( $view->accepts_content_writes( 'en' ) );
		self::assertFalse( $view->accepts_content_writes( 'de' ) );
	}

	public function test_mutable_state_exposes_transitions_without_read_model_queries(): void {
		$methods = array_map(
			static fn( \ReflectionMethod $method ): string => $method->getName(),
			( new ReflectionClass( Language_Mutation_Commands::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC )
		);

		self::assertNotContains( 'canonical_code', $methods );
		self::assertNotContains( 'accepts_content_writes', $methods );
		self::assertContains( 'plan_code_change', $methods );
		self::assertContains( 'finalize_deletion', $methods );
	}
}
