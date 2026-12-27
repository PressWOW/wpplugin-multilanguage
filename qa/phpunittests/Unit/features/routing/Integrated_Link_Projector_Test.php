<?php
/**
 * Integrated object link projection tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Routing\Language_Path;

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-url-functions.php';
require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Integrated_Link_Projector_Test extends TestCase {

	public function test_projects_one_shared_path_into_the_current_language_folder(): void {
		list( $catalog, $availability ) = $this->languages();
		$projector = new Integrated_Link_Projector(
			$catalog,
			$availability,
			new Scoped_Context( new Language_Context( 'de', false, 'folder' ) ),
			new Language_Path( '/site' )
		);

		self::assertSame(
			'https://example.test/site/de/shared-slug/?preview=true#content',
			$projector->url( 'https://example.test/site/shared-slug/?preview=true#content' )
		);
	}

	public function test_explicit_active_language_overrides_context_without_changing_the_object_path(): void {
		list( $catalog, $availability ) = $this->languages();
		$projector = new Integrated_Link_Projector(
			$catalog,
			$availability,
			new Scoped_Context( new Language_Context( 'de', false, 'folder' ) ),
			new Language_Path()
		);

		self::assertSame(
			'https://example.test/en/shared-slug/',
			$projector->url( 'https://example.test/shared-slug/', 'en' )
		);
	}

	public function test_implicit_inactive_context_falls_back_to_default_but_explicit_inactive_language_is_rejected(): void {
		list( $catalog, $availability ) = $this->languages();
		$projector = new Integrated_Link_Projector(
			$catalog,
			$availability,
			new Scoped_Context( new Language_Context( 'fr', false, 'folder' ) ),
			new Language_Path()
		);

		self::assertSame(
			'https://example.test/en/shared-slug/',
			$projector->url( 'https://example.test/shared-slug/' )
		);
		self::assertSame( '', $projector->url( 'https://example.test/shared-slug/', 'fr' ) );
	}

	public function test_all_language_scope_uses_the_default_language(): void {
		list( $catalog, $availability ) = $this->languages();
		$projector = new Integrated_Link_Projector(
			$catalog,
			$availability,
			new Scoped_Context( new Language_Context( null, true, 'admin' ) ),
			new Language_Path()
		);

		self::assertSame(
			'https://example.test/en/shared-slug/',
			$projector->url( 'https://example.test/shared-slug/' )
		);
	}

	/** @return array{Language_Catalog, Language_Availability} */
	private function languages(): array {
		$settings_value = array(
			'languages'        => array(
				'en' => $this->language( 'en', 0 ),
				'de' => $this->language( 'de', 1 ),
			),
			'default_language' => 'en',
		);
		if ( function_exists( 'update_option' ) ) {
			update_option( Settings_Repository::OPTION, $settings_value, false );
		} else {
			$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings_value;
		}
		$settings  = pwmlang_unit_settings_repository();
		$validator = new Language_Validator(
			new Flag_Registry(),
			static fn( string $value ): string => $value,
			static fn( string $value ): string => $value
		);

		return array(
			new Language_Catalog( $validator, $settings ),
			new Language_Availability( $settings ),
		);
	}

	/** @return array<string,mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
