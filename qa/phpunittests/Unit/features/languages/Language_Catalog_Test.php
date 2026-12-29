<?php
/**
 * Language catalog tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Catalog_Test extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['pwmlang_unit_options'] );
	}

	public function test_orders_filters_active_and_rehydrates_internal_storage_aliases(): void {
		$settings = array(
			'languages'              => array(
				'de' => \pwmlang_unit_language_record( 'de', 20, true, array( 'locale' => 'de_CH' ) ),
				'en' => \pwmlang_unit_language_record( 'en', 10, true, array( 'locale' => 'en_CH' ) ),
				'fr' => \pwmlang_unit_language_record( 'fr', 5, false, array( 'locale' => 'fr_CH' ) ),
			),
			'default_language'       => 'de',
			'language_mutations'     => array(),
			'retired_language_codes' => array( 'it', 'invalid' ),
		);

		$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings;
		$catalog = new Language_Catalog( \pwmlang_unit_language_validator(), pwmlang_unit_settings_repository() );

		self::assertSame( array( 'fr', 'en', 'de' ), array_keys( $catalog->all() ) );
		self::assertSame( array( 'en', 'de' ), array_keys( $catalog->all( true ) ) );
		self::assertSame( 'de', $catalog->default()?->code );
		self::assertFalse( $catalog->get( 'fr' )?->active );

		$settings['language_mutations']['de'] = array(
			'state'       => 'changing',
			'target_code' => 'ch',
		);

		$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings;
		$mutating = new Language_Catalog( \pwmlang_unit_language_validator(), pwmlang_unit_settings_repository() );

		self::assertNull( $mutating->get( 'ch' ) );
		self::assertSame( 'ch', $mutating->get_for_internal_read( 'ch' )?->code );
		self::assertSame( array( 'it' ), $mutating->retired_codes() );
	}
}
