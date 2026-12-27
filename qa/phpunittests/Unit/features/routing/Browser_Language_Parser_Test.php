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

	public function test_exact_locale_wins_before_base_code(): void {
		$parser = new Browser_Language_Parser();

		self::assertSame(
			'en',
			$parser->match(
				'de-CH,de;q=0.9,en;q=0.8',
				array(
					$this->language( 'en', 'de_CH', 0 ),
					$this->language( 'de', 'de_DE', 1 ),
				)
			)
		);
	}

	public function test_quality_then_header_order_controls_selection(): void {
		$parser = new Browser_Language_Parser();
		$active = array(
			$this->language( 'en', 'en_US', 0 ),
			$this->language( 'de', 'de_DE', 1 ),
		);

		self::assertSame( 'de', $parser->match( 'en;q=0.4, de;q=0.9', $active ) );
		self::assertSame( 'en', $parser->match( 'en;q=0.8, de;q=0.8', $active ) );
		self::assertNull( $parser->match( 'fr;q=1, *;q=0.9, de;q=0, broken;q=nope', $active ) );
	}

	public function test_locale_matching_is_case_and_separator_insensitive(): void {
		$parser = new Browser_Language_Parser();

		self::assertSame(
			'en',
			$parser->match( 'EN-gb', array( $this->language( 'en', 'en_GB', 0 ) ) )
		);
	}

	public function test_arbitrary_parameters_invalidate_the_language_entry(): void {
		$parser = new Browser_Language_Parser();

		self::assertSame(
			'en',
			$parser->match(
				'de-DE;level=1,en-US;q=0.8',
				array(
					$this->language( 'de', 'de_DE', 0 ),
					$this->language( 'en', 'en_US', 1 ),
				)
			)
		);
	}

	private function language( string $code, string $locale, int $position ): Language {
		return new Language( $code, $locale, $code, $code, 'ltr', $position, true, '' );
	}
}
