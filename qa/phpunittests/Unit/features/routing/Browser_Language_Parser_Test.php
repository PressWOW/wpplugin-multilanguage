<?php
/**
 * Browser language parser tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;

final class Browser_Language_Parser_Test extends TestCase {
	/**
	 * @dataProvider match_cases
	 *
	 * @param array<int, array{string, string, int}> $languages
	 */
	public function test_accept_language_matching_contract( string $header, array $languages, ?string $expected ): void {
		$active = array_map(
			static fn( array $spec ): Language => new Language( $spec[0], $spec[1], $spec[0], $spec[0], 'ltr', $spec[2], true, '' ),
			$languages
		);

		self::assertSame( $expected, ( new Browser_Language_Parser() )->match( $header, $active ) );
	}

	/** @return array<string, array{string, array<int, array{string, string, int}>, ?string}> */
	public function match_cases(): array {
		$en_de = array( array( 'en', 'en_US', 0 ), array( 'de', 'de_DE', 1 ) );
		return array(
			'exact locale beats base code'     => array( 'de-CH,de;q=0.9,en;q=0.8', array( array( 'en', 'de_CH', 0 ), array( 'de', 'de_DE', 1 ) ), 'en' ),
			'higher quality wins'              => array( 'en;q=0.4, de;q=0.9', $en_de, 'de' ),
			'equal quality keeps header order' => array( 'en;q=0.8, de;q=0.8', $en_de, 'en' ),
			'unknown wildcard zero or broken'  => array( 'fr;q=1, *;q=0.9, de;q=0, broken;q=nope', $en_de, null ),
			'case and separator insensitive'   => array( 'EN-gb', array( array( 'en', 'en_GB', 0 ) ), 'en' ),
			'arbitrary params invalidate tag'  => array( 'de-DE;level=1,en-US;q=0.8', array( array( 'de', 'de_DE', 0 ), array( 'en', 'en_US', 1 ) ), 'en' ),
		);
	}
}
