<?php
/**
 * Complete language-settings candidate tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Settings_Updater;
use PressWOW\MultiLanguage\Languages\Language_Validator;

/**
 * Verifies complete-form construction without persistence concerns.
 */
final class Language_Settings_Updater_Test extends TestCase {

	private Language_Settings_Updater $updater;

	protected function setUp(): void {
		$this->updater = new Language_Settings_Updater(
			new Language_Validator(
				new Flag_Registry(),
				static fn( string $value ): string => trim( (string) preg_replace( '/<[^>]*>/', '', $value ) ),
				static fn( string $value ): string => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value )
			)
		);
	}

	public function test_it_builds_one_complete_candidate_without_staging_mutations(): void {
		$settings = $this->settings();
		$candidate = $this->updater->build_candidate(
			$settings,
			array(
				'de' => array( 'locale' => 'de_DE', 'name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'flag' => 'de' ),
				'en' => array( 'locale' => 'en_GB', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'flag' => 'en' ),
			),
			array( 'en', 'de' ),
			array( 'de', 'en' ),
			'en',
			array(
				'de' => array(
					'target_code' => 'fr',
					'job_id'      => 'language-code-de-fr',
				),
			)
		);

		self::assertSame( array( 'de', 'en' ), array_keys( $candidate['languages'] ) );
		self::assertSame( 1, $candidate['languages']['de']['position'] );
		self::assertSame( 0, $candidate['languages']['en']['position'] );
		self::assertTrue( $candidate['languages']['en']['active'] );
		self::assertSame( 'en', $candidate['default_language'] );
		self::assertSame( array(), $candidate['language_mutations'] );
	}

	/**
	 * @dataProvider invalid_complete_forms
	 *
	 * @param callable(array<string, mixed>): array<int, mixed> $form Complete-form arguments.
	 */
	public function test_it_preserves_complete_form_validation_messages( string $message, callable $form ): void {
		$this->expectException( DomainException::class );
		$this->expectExceptionMessage( $message );

		$this->updater->build_candidate( $this->settings(), ...$form( $this->settings() ) );
	}

	/**
	 * @return array<string, array{string, callable(array<string, mixed>): array<int, mixed>}>
	 */
	public function invalid_complete_forms(): array {
		$records = fn(): array => array(
			'de' => array( 'locale' => 'de_DE', 'name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'flag' => 'de' ),
			'en' => array( 'locale' => 'en_US', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'flag' => 'en' ),
		);

		return array(
			'missing metadata' => array(
				'Language metadata must contain every registered language exactly once.',
				static fn(): array => array( array( 'de' => $records()['de'] ), array( 'de', 'en' ), array( 'de', 'en' ), 'de', array() ),
			),
			'duplicate order' => array(
				'The language order must contain every registered language exactly once.',
				static fn(): array => array( $records(), array( 'de', 'de' ), array( 'de', 'en' ), 'de', array() ),
			),
			'unknown active code' => array(
				'The active language selection contains an unknown or duplicate language.',
				static fn(): array => array( $records(), array( 'de', 'en' ), array( 'de', 'fr' ), 'de', array() ),
			),
			'inactive default' => array(
				'The default language must be active and available for writes.',
				static fn(): array => array( $records(), array( 'de', 'en' ), array( 'de' ), 'en', array() ),
			),
			'duplicate code target' => array(
				'The target language code is already in use or invalid.',
				static fn(): array => array(
					$records(),
					array( 'de', 'en' ),
					array( 'de', 'en' ),
					'de',
					array(
						'de' => array( 'target_code' => 'fr', 'job_id' => 'first' ),
						'en' => array( 'target_code' => 'fr', 'job_id' => 'second' ),
					),
				),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		return array(
			'languages'              => array(
				'de' => array( 'locale' => 'de_DE', 'name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'position' => 0, 'active' => true, 'flag' => 'de' ),
				'en' => array( 'locale' => 'en_US', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'position' => 1, 'active' => false, 'flag' => 'en' ),
			),
			'default_language'       => 'de',
			'language_mutations'     => array(),
			'retired_language_codes' => array(),
		);
	}
}
