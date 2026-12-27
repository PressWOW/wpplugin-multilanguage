<?php
/**
 * Term-assignment ownership contracts.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Terms;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;

/**
 * Verifies unified hook and remapper ownership on Term_Assignment_Coordinator.
 */
final class Term_Assignment_Ownership_Test extends TestCase {

	public function test_coordinator_implements_hookable_and_post_language_remapper(): void {
		self::assertTrue( is_subclass_of( Term_Assignment_Coordinator::class, Hookable::class ) );
		self::assertTrue( is_subclass_of( Term_Assignment_Coordinator::class, Post_Language_Remapper::class ) );
		self::assertTrue( method_exists( Term_Assignment_Coordinator::class, 'register_hooks' ) );
		self::assertTrue( method_exists( Term_Assignment_Coordinator::class, 'assign' ) );
		self::assertTrue( method_exists( Term_Assignment_Coordinator::class, 'remap_post' ) );
	}

	public function test_obsolete_validator_facade_is_removed(): void {
		self::assertFileDoesNotExist(
			dirname( __DIR__, 5 ) . '/src/Terms/Term_Assignment_Validator.php'
		);
	}
}
