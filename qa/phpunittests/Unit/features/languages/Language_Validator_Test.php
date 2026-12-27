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

/**
 * Verifies the immutable language value boundary.
 */
final class Language_Validator_Test extends TestCase {

	private Language_Validator $validator;

	protected function setUp(): void {
		$this->validator = new Language_Validator(
			new Flag_Registry(),
			static fn( string $value ): string => trim( (string) preg_replace( '/<[^>]*>/', '', $value ) ),
			static fn( string $value ): string => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value )
		);
	}

	public function test_it_accepts_and_sanitizes_the_complete_language_shape(): void {
		$language = $this->validator->validate(
			array(
				'code'        => 'de',
				'locale'      => ' de_DE ',
				'name'        => ' <b>German</b> ',
				'native_name' => ' Deutsch ',
				'direction'   => 'rtl',
				'position'    => '4',
				'active'      => '1',
				'flag'        => 'de',
			)
		);

		self::assertInstanceOf( Language::class, $language );
		self::assertSame( 'de', $language->code );
		self::assertSame( 'de_DE', $language->locale );
		self::assertSame( 'German', $language->name );
		self::assertSame( 'Deutsch', $language->native_name );
		self::assertSame( 'rtl', $language->direction );
		self::assertSame( 4, $language->position );
		self::assertTrue( $language->active );
		self::assertSame( 'de', $language->flag );
	}

	public function test_locale_uses_core_style_sanitization_and_accepts_hyphens(): void {
		$language = $this->validator->validate( $this->valid_data( array( 'locale' => ' de-DE! ' ) ) );

		self::assertSame( 'de-DE', $language->locale );
	}

	/**
	 * @dataProvider invalid_codes
	 */
	public function test_it_rejects_codes_outside_exact_lowercase_iso_shape( string $code ): void {
		$this->expectException( DomainException::class );
		$this->validator->validate( $this->valid_data( array( 'code' => $code ) ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function invalid_codes(): array {
		return array(
			'uppercase' => array( 'DE' ),
			'long'      => array( 'deu' ),
			'short'     => array( 'd' ),
			'numeric'   => array( 'd1' ),
			'markup'    => array( '<b' ),
		);
	}

	public function test_it_rejects_unsafe_or_empty_editable_fields(): void {
		foreach (
			array(
				array( 'locale' => '../' ),
				array( 'name' => '<script></script>' ),
				array( 'native_name' => '  ' ),
				array( 'direction' => 'sideways' ),
				array( 'position' => -1 ),
			) as $invalid
		) {
			try {
				$this->validator->validate( $this->valid_data( $invalid ) );
				self::fail( 'Invalid language data was accepted.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_unsupported_flag_is_retained_as_an_empty_value(): void {
		$language = $this->validator->validate( $this->valid_data( array( 'flag' => 'xx' ) ) );

		self::assertSame( '', $language->flag );
		self::assertSame(
			array( 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'zh' ),
			( new Flag_Registry() )->identifiers()
		);
		self::assertSame( '', ( new Flag_Registry() )->path( 'xx' ) );
		self::assertStringEndsWith( '/assets/flags/de.svg', ( new Flag_Registry( '/plugin/' ) )->path( 'de' ) );
	}

	public function test_exact_bundled_assets_are_safe_standalone_svgs(): void {
		$directory = dirname( __DIR__, 5 ) . '/assets/flags';
		$files     = glob( $directory . '/*.svg' );

		self::assertIsArray( $files );
		self::assertSame(
			array( 'de.svg', 'en.svg', 'es.svg', 'fr.svg', 'it.svg', 'ja.svg', 'ko.svg', 'nl.svg', 'pt.svg', 'ru.svg', 'zh.svg' ),
			array_map( 'basename', $files )
		);

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local immutable test fixture.
			$svg = (string) file_get_contents( $file );

			self::assertStringContainsString( '<title', $svg );
			self::assertStringNotContainsString( '<script', strtolower( $svg ) );
			self::assertStringNotContainsString( 'href=', strtolower( $svg ) );
			self::assertStringNotContainsString( 'data:', strtolower( $svg ) );
		}
	}

	/**
	 * @param array<string, mixed> $overrides Overrides.
	 * @return array<string, mixed>
	 */
	private function valid_data( array $overrides = array() ): array {
		return array_merge(
			array(
				'code'        => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
				'direction'   => 'ltr',
				'position'    => 0,
				'active'      => true,
				'flag'        => 'de',
			),
			$overrides
		);
	}
}
