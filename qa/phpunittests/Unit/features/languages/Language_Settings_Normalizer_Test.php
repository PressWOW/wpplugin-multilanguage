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

	public function test_defaults_language_sections_and_repairs_invalid_shapes(): void {
		$defaults = Language_Commands::normalize_settings( array( 'post_type_modes' => array( 'post' => 'linked' ) ) );
		ksort( $defaults );
		self::assertSame(
			array(
				'default_language'       => '',
				'language_mutations'     => array(),
				'languages'              => array(),
				'post_type_modes'        => array( 'post' => 'linked' ),
				'retired_language_codes' => array(),
			),
			$defaults
		);

		$repaired = Language_Commands::normalize_settings(
			array(
				'languages'              => false,
				'default_language'       => null,
				'language_mutations'     => 'invalid',
				'retired_language_codes' => 12,
			)
		);
		ksort( $repaired );
		self::assertSame(
			array(
				'default_language'       => '',
				'language_mutations'     => array(),
				'languages'              => array(),
				'retired_language_codes' => array(),
			),
			$repaired
		);
	}
}
