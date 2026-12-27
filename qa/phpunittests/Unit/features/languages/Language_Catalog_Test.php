<?php
/**
 * Language catalog tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Catalog_Test extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['pwmlang_unit_options'] );
	}

	public function test_it_orders_validated_records_and_filters_only_publicly_active_languages(): void {
		$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $this->settings();
		$catalog = $this->catalog();

		self::assertSame( array( 'fr', 'en', 'de' ), array_keys( $catalog->all() ) );
		self::assertSame( array( 'en', 'de' ), array_keys( $catalog->all( true ) ) );
		self::assertSame( 'de', $catalog->default()?->code );
		self::assertFalse( $catalog->get( 'fr' )?->active );
	}

	public function test_internal_read_rehydrates_a_temporary_storage_alias_without_publishing_it(): void {
		$settings                             = $this->settings();
		$settings['language_mutations']['de'] = array(
			'state'       => 'changing',
			'target_code' => 'ch',
			'alias'       => 'ch',
		);
		$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings;
		$catalog = $this->catalog();

		self::assertNull( $catalog->get( 'ch' ) );
		self::assertSame( 'ch', $catalog->get_for_internal_read( 'ch' )?->code );
		self::assertSame( array( 'it' ), $catalog->retired_codes() );
	}

	private function catalog(): Language_Catalog {
		$validator = new Language_Validator(
			new Flag_Registry(),
			static fn( string $value ): string => trim( $value ),
			static fn( string $value ): string => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value )
		);

		return new Language_Catalog( $validator, pwmlang_unit_settings_repository() );
	}

	/** @return array<string, mixed> */
	private function settings(): array {
		$record = static fn( string $code, int $position, bool $active ): array => array(
			'locale'      => $code . '_CH',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		);

		return array(
			'languages'              => array(
				'de' => $record( 'de', 20, true ),
				'en' => $record( 'en', 10, true ),
				'fr' => $record( 'fr', 5, false ),
			),
			'default_language'       => 'de',
			'language_mutations'     => array(),
			'retired_language_codes' => array( 'it', 'invalid' ),
		);
	}
}
