<?php
/**
 * Language settings normalizer tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Commands;

final class Language_Settings_Normalizer_Test extends TestCase {

	public function test_it_defaults_only_language_owned_sections_and_preserves_other_settings(): void {
		self::assertSame(
			array(
				'post_type_modes'        => array( 'post' => 'linked' ),
				'languages'              => array(),
				'default_language'       => '',
				'language_mutations'     => array(),
				'retired_language_codes' => array(),
			),
			Language_Commands::normalize_settings( array( 'post_type_modes' => array( 'post' => 'linked' ) ) )
		);
	}

	public function test_it_repairs_invalid_section_shapes_without_selecting_defaults(): void {
		$settings = Language_Commands::normalize_settings(
			array(
				'languages'              => false,
				'default_language'       => null,
				'language_mutations'     => 'invalid',
				'retired_language_codes' => 12,
			)
		);

		self::assertSame( array(), $settings['languages'] );
		self::assertSame( '', $settings['default_language'] );
		self::assertSame( array(), $settings['language_mutations'] );
		self::assertSame( array(), $settings['retired_language_codes'] );
	}
}
