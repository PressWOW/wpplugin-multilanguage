<?php
/**
 * Scoped language context lifetime tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use RuntimeException;

/**
 * Verifies nested operation scopes preserve replacement request contexts across exceptions.
 */
final class Scoped_Context_Test extends TestCase {

	public function test_nested_operation_scopes_restore_after_an_exception_without_losing_a_new_request_context(): void {
		$scope = new Scoped_Context( new Language_Context( 'de', false, 'request' ) );

		try {
			$scope->within_context(
				new Language_Context( 'en', false, 'outer-operation' ),
				function () use ( $scope ): void {
					self::assertSame( array( 'en', false, 'outer-operation' ), $scope->current()->to_array() );
					$scope->replace( new Language_Context( 'fr', false, 'next-request' ) );
					self::assertSame( array( 'en', false, 'outer-operation' ), $scope->current()->to_array() );

					$scope->within_context(
						new Language_Context( null, true, 'inner-operation' ),
						function () use ( $scope ): void {
							self::assertSame( array( null, true, 'inner-operation' ), $scope->current()->to_array() );
							throw new RuntimeException( 'nested failure' );
						}
					);
				}
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'nested failure', $error->getMessage() );
		}

		self::assertSame( array( 'fr', false, 'next-request' ), $scope->current()->to_array() );
	}
}
