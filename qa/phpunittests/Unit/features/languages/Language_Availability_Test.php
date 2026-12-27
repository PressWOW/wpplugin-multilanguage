<?php
/**
 * Language availability tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Availability_Test extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['pwmlang_unit_options'] );
	}

	public function test_it_separates_public_inactive_alias_and_write_identity(): void {
		$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = array(
			'languages'              => array(
				'de' => array( 'active' => true ),
				'fr' => array( 'active' => false ),
			),
			'language_mutations'     => array(
				'de' => array(
					'state'       => 'finalizing',
					'target_code' => 'ch',
					'alias'       => 'ch',
				),
			),
			'retired_language_codes' => array( 'it' ),
		);
		$availability = new Language_Availability( pwmlang_unit_settings_repository() );

		self::assertTrue( $availability->is_publicly_readable( 'de' ) );
		self::assertFalse( $availability->is_publicly_readable( 'fr' ) );
		self::assertTrue( $availability->is_registered_storage_readable( 'ch' ) );
		self::assertSame( 'de', $availability->canonical_code( 'ch' ) );
		self::assertSame( array( 'de', 'ch' ), $availability->storage_codes( 'ch' ) );
		self::assertTrue( $availability->is_frozen( 'ch' ) );
		self::assertFalse( $availability->accepts_content_writes( 'de' ) );
	}
}
