<?php
/**
 * Query language context resolution tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Query\Language_Query_Context;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Query_Context_Test extends TestCase {

	public function test_secondary_resolution_inherits_folder_and_nested_scoped_contexts(): void {
		$settings = array(
			'languages'              => array(
				'de' => \pwmlang_unit_language_record( 'de', 0, true ),
				'en' => \pwmlang_unit_language_record( 'en', 1, true, array( 'locale' => 'en_US' ) ),
			),
			'default_language'       => 'de',
			'language_mutations'     => array(),
			'retired_language_codes' => array(),
		);

		\pwmlang_unit_with_settings(
			$settings,
			function (): void {
				$context = $this->query_context( new Language_Context( 'de', false, 'folder' ) );
				self::assertSame( 'de', $context->resolve( false, null, false, false )->code );
				self::assertSame( 'en', $context->resolve( true, 'en', false, false )->code );

				$context->scoped()->with_language(
					'en',
					static function () use ( $context ): void {
						$resolved = $context->resolve( false, null, false, false );
						self::assertSame( array( 'en', 'scoped' ), array( $resolved->code, $resolved->source ) );
					}
				);
				self::assertSame( 'de', $context->resolve( false, null, false, false )->code );
				self::assertSame( 'de', $this->query_context( new Language_Context( 'de', false, 'admin' ) )->resolve( false, null, false, true )->code );
			}
		);
	}

	private function query_context( Language_Context $initial ): Language_Query_Context {
		$repository = \pwmlang_unit_settings_repository();
		$catalog    = new Language_Catalog( \pwmlang_unit_language_validator(), $repository );
		$resolver   = new Context_Resolver(
			static fn( string $code ): bool => null !== $catalog->get( $code ),
			static fn(): string => $catalog->default()?->code ?? '',
			new Query_Guard()
		);

		return new Language_Query_Context( $catalog, new Language_Availability( $repository ), $resolver, new Scoped_Context( $initial ) );
	}
}
