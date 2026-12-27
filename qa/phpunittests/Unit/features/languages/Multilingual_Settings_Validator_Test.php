<?php
/**
 * Multilingual settings invariant tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;

final class Multilingual_Settings_Validator_Test extends TestCase {

	public function test_it_allows_language_setup_without_multilingual_types(): void {
		$this->expectNotToPerformAssertions();
		( new Multilingual_Settings_Validator() )->validate(
			array(
				'languages'        => array(),
				'default_language' => '',
				'post_type_modes'  => array( 'post' => 'off' ),
			)
		);
	}

	/** @dataProvider multilingual_sections */
	public function test_linked_or_integrated_types_require_an_active_available_default( string $section, string $mode ): void {
		$this->expectException( DomainException::class );
		$this->expectExceptionMessage( 'An active default language is required before multilingual content types can be enabled.' );

		( new Multilingual_Settings_Validator() )->validate(
			array(
				'languages'              => array( 'de' => array( 'active' => false ) ),
				'default_language'       => 'de',
				'language_mutations'     => array(),
				'retired_language_codes' => array(),
				$section                 => array( 'example' => $mode ),
			)
		);
	}

	/** @return array<string, array{string, string}> */
	public function multilingual_sections(): array {
		return array(
			'linked post type'    => array( 'post_type_modes', 'linked' ),
			'integrated taxonomy' => array( 'taxonomy_modes', 'integrated' ),
		);
	}
}
