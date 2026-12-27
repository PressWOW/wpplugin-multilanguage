<?php
/**
 * Integrated language tag parser tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;

final class Language_Tag_Parser_Test extends TestCase {

	private Language_Tag_Parser $parser;

	protected function setUp(): void {
		$this->parser = new Language_Tag_Parser();
	}

	/**
	 * @dataProvider valid_values
	 *
	 * @param array<int,string> $language_order Configured language codes in fallback order.
	 */
	public function test_resolves_valid_values(
		string $value,
		string $current_language,
		string $default_language,
		array $language_order,
		string $expected
	): void {
		self::assertSame(
			$expected,
			$this->parser->resolve( $value, $current_language, $default_language, $language_order )
		);
	}

	/**
	 * @return array<string,array{string,string,string,array<int,string>,string}>
	 */
	public function valid_values(): array {
		return array(
			'current language'              => array(
				'[de]Hallo[/de][en]Hello[/en]',
				'de',
				'en',
				array( 'en', 'de' ),
				'Hallo',
			),
			'shared text'                   => array(
				'Welcome [de]Welt[/de][en]World[/en]!',
				'en',
				'de',
				array( 'de', 'en' ),
				'Welcome World!',
			),
			'first configured fallback'     => array(
				'[de]Hallo[/de][it]Ciao[/it]',
				'fr',
				'en',
				array( 'en', 'it', 'de', 'fr' ),
				'Ciao',
			),
			'no tags'                       => array(
				'No tags',
				'de',
				'en',
				array( 'en', 'de' ),
				'No tags',
			),
			'default language fallback'     => array(
				'[de]Hallo[/de][en]Hello[/en]',
				'fr',
				'de',
				array( 'en', 'de', 'fr' ),
				'Hallo',
			),
			'ordinary shortcode preserved'  => array(
				'[de][gallery ids="1,2"][/de][en][gallery ids="3,4"][/en]',
				'en',
				'de',
				array( 'de', 'en' ),
				'[gallery ids="3,4"]',
			),
			'unknown tags in selected text' => array(
				'[de]Hallo [xy]payload[/xy][/de][en]Hello[/en]',
				'de',
				'en',
				array( 'en', 'de' ),
				'Hallo [xy]payload[/xy]',
			),
			'unknown tags in shared text'   => array(
				'Before [xy]shared[/xy] [de]Hallo[/de][en]Hello[/en] after',
				'de',
				'en',
				array( 'en', 'de' ),
				'Before [xy]shared[/xy] Hallo after',
			),
			'unknown closing tag is shared' => array(
				'[en]Hello[/en][/xy]',
				'de',
				'en',
				array( 'en', 'de' ),
				'Hello[/xy]',
			),
			'repeated selected segments'    => array(
				'[de]Hallo[/de], [de]Welt[/de]![en]Hello world[/en]',
				'de',
				'en',
				array( 'en', 'de' ),
				'Hallo, Welt!',
			),
			'explicitly empty segment'      => array(
				'Before [de][/de][en]Hello[/en] after',
				'de',
				'en',
				array( 'en', 'de' ),
				'Before  after',
			),
			'html preserved'                => array(
				'<p class="intro">[de]<strong>Hallo</strong>[/de][en]<strong>Hello</strong>[/en]</p>',
				'de',
				'en',
				array( 'en', 'de' ),
				'<p class="intro"><strong>Hallo</strong></p>',
			),
			'gutenberg comments preserved'  => array(
				'[de]<!-- wp:paragraph --><p>Hallo</p><!-- /wp:paragraph -->[/de][en]Hello[/en]',
				'de',
				'en',
				array( 'en', 'de' ),
				'<!-- wp:paragraph --><p>Hallo</p><!-- /wp:paragraph -->',
			),
			'multibyte content preserved'   => array(
				'[de]Grüezi 👋[/de][en]你好 🌍[/en]',
				'en',
				'de',
				array( 'de', 'en' ),
				'你好 🌍',
			),
		);
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_returns_invalid_values_unchanged( string $value ): void {
		self::assertSame(
			$value,
			$this->parser->resolve( $value, 'de', 'en', array( 'en', 'de' ) )
		);
	}

	/**
	 * @return array<string,array{string}>
	 */
	public function invalid_values(): array {
		return array(
			'unclosed pair'     => array( '[de]Hallo' ),
			'closing only'      => array( 'Hallo[/de]' ),
			'mismatched close'  => array( '[de]Hallo[/en]' ),
			'overlapping pairs' => array( '[de]Hallo[en]Hello[/de][/en]' ),
			'nested pairs'      => array( '[de]Hallo [en]Hello[/en][/de]' ),
			'uppercase tags'    => array( '[DE]Hallo[/DE]' ),
		);
	}
}
