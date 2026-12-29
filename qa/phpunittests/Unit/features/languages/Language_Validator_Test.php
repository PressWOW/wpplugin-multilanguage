<?php
/**
 * Language validation contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Validator;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Validator_Test extends TestCase {

	private Language_Validator $validator;

	protected function setUp(): void {
		$this->validator = \pwmlang_unit_language_validator();
	}

	public function test_it_accepts_and_sanitizes_complete_and_hyphenated_language_shapes(): void {
		$language = $this->validator->validate(
			$this->valid_data(
				array(
					'locale'      => ' de_DE ',
					'name'        => ' <b>German</b> ',
					'native_name' => ' Deutsch ',
					'direction'   => 'rtl',
					'position'    => '4',
					'active'      => '1',
				)
			)
		);
		self::assertInstanceOf( Language::class, $language );
		self::assertSame( array( 'de', 'de_DE', 'German', 'Deutsch', 'rtl', 4, true, 'de' ), array( $language->code, $language->locale, $language->name, $language->native_name, $language->direction, $language->position, $language->active, $language->flag ) );
		self::assertSame( 'de-DE', $this->validator->validate( $this->valid_data( array( 'locale' => ' de-DE! ' ) ) )->locale );
	}

	/** @dataProvider invalid_overrides */
	public function test_it_rejects_invalid_codes_and_editable_fields( string $field, mixed $value ): void {
		$this->expectException( DomainException::class );
		$this->validator->validate( $this->valid_data( array( $field => $value ) ) );
	}

	/** @return array<string, array{string, mixed}> */
	public function invalid_overrides(): array {
		return array(
			'uppercase code' => array( 'code', 'DE' ),
			'long code'      => array( 'code', 'deu' ),
			'short code'     => array( 'code', 'd' ),
			'numeric code'   => array( 'code', 'd1' ),
			'markup code'    => array( 'code', '<b' ),
			'traversal'      => array( 'locale', '../' ),
			'empty name'     => array( 'name', '<script></script>' ),
			'blank native'   => array( 'native_name', '  ' ),
			'bad direction'  => array( 'direction', 'sideways' ),
			'negative pos'   => array( 'position', -1 ),
		);
	}

	public function test_unsupported_flag_is_retained_empty_and_bundled_svgs_are_safe(): void {
		$registry = new Flag_Registry();
		$expected = array( 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'zh' );
		self::assertSame( '', $this->validator->validate( $this->valid_data( array( 'flag' => 'xx' ) ) )->flag );
		self::assertSame( $expected, $registry->identifiers() );
		self::assertSame( '', $registry->path( 'xx' ) );
		self::assertStringEndsWith( '/assets/flags/de.svg', ( new Flag_Registry( '/plugin/' ) )->path( 'de' ) );

		$files = glob( dirname( __DIR__, 5 ) . '/assets/flags/*.svg' );
		self::assertIsArray( $files );
		self::assertSame( array_map( static fn( string $code ): string => $code . '.svg', $expected ), array_map( 'basename', $files ) );
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local immutable test fixture.
			$svg = (string) file_get_contents( $file );
			self::assertStringContainsString( '<title', $svg );
			foreach ( array( '<script', 'href=', 'data:' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, strtolower( $svg ) );
			}
		}
	}

	/** @return array<string, mixed> */
	private function valid_data( array $overrides = array() ): array {
		return array_merge( array( 'code' => 'de' ), \pwmlang_unit_language_record( 'de' ), $overrides );
	}
}
