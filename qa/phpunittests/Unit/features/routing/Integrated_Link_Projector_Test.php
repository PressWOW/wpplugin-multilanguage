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
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-url-functions.php';
require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Integrated_Link_Projector_Test extends TestCase {
	/** @dataProvider projection_cases */
	public function test_integrated_url_projection_contract( string $home, string $base_path, ?string $context_lang, bool $all_languages, string $source, string $input_url, ?string $explicit_lang, string $expected ): void {
		$this->with_routing_options(
			$home,
			function () use ( $base_path, $context_lang, $all_languages, $source, $input_url, $explicit_lang, $expected ): void {
				$resolver = $this->resolver( new Scoped_Context( new Language_Context( $context_lang, $all_languages, $source ) ), new Language_Path( $base_path ) );
				self::assertSame( $expected, $resolver->project_integrated_url( $input_url, $explicit_lang ) );
			}
		);
	}

	/** @return array<string, array{string, string, ?string, bool, string, string, ?string, string}> */
	public function projection_cases(): array {
		return array(
			'current folder with query and hash' => array( 'https://example.test/site', '/site', 'de', false, 'folder', 'https://example.test/site/shared-slug/?preview=true#content', null, 'https://example.test/site/de/shared-slug/?preview=true#content' ),
			'explicit active overrides context'  => array( 'https://example.test', '', 'de', false, 'folder', 'https://example.test/shared-slug/', 'en', 'https://example.test/en/shared-slug/' ),
			'implicit inactive falls back'       => array( 'https://example.test', '', 'fr', false, 'folder', 'https://example.test/shared-slug/', null, 'https://example.test/en/shared-slug/' ),
			'explicit inactive is rejected'      => array( 'https://example.test', '', 'fr', false, 'folder', 'https://example.test/shared-slug/', 'fr', '' ),
			'all-language scope uses default'    => array( 'https://example.test', '', null, true, 'admin', 'https://example.test/shared-slug/', null, 'https://example.test/en/shared-slug/' ),
		);
	}

	private function resolver( Scoped_Context $context, Language_Path $paths ): Link_Resolver {
		global $wpdb;
		$database     = $wpdb instanceof wpdb ? $wpdb : new wpdb();
		$settings     = pwmlang_unit_settings_repository();
		$catalog      = new Language_Catalog( pwmlang_unit_language_validator(), $settings );
		$availability = new Language_Availability( $settings );
		$versions     = new Cache_Versions();
		$group_lock   = new Group_Lock( $database, new Transaction( $database ) );

		return new Link_Resolver(
			$catalog,
			$availability,
			new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), $settings ),
			new Post_Translations( new Post_Translation_Repository( $database, $group_lock, $versions ), $catalog, $availability, $versions, $database ),
			new Term_Translations( new Term_Translation_Repository( $database, $group_lock, $versions ), $catalog, $availability, $versions, $database ),
			$context,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Term_Language_Reader( $database ),
			new Term_Identity_Reader( $database ),
			$versions
		);
	}

	/** @param callable(): void $callback Test callback. */
	private function with_routing_options( string $home, callable $callback ): void {
		$settings = array_combine(
			array( 'languages', 'default_language' ),
			array(
				array_combine(
					array( 'en', 'de' ),
					array( pwmlang_unit_language_record( 'en', 0, true, array( 'code' => 'en' ) ), pwmlang_unit_language_record( 'de', 1, true, array( 'code' => 'de' ) ) )
				),
				'en',
			)
		);

		$this->with_option( 'home', $home, fn() => $this->with_option( 'permalink_structure', '/%postname%/', static fn() => pwmlang_unit_with_settings( $settings, $callback ) ) );
	}

	/** @param callable(): void $callback Test callback. */
	private function with_option( string $option, mixed $value, callable $callback ): void {
		if ( function_exists( 'update_option' ) ) {
			$original = get_option( $option, null );
			update_option( $option, $value, false );
			try {
				$callback();
			} finally {
				null === $original ? delete_option( $option ) : update_option( $option, $original, false );
			}
			return;
		}
		$had                                        = array_key_exists( $option, $GLOBALS['pwmlang_unit_options'] ?? array() );
		$prev                                       = $GLOBALS['pwmlang_unit_options'][ $option ] ?? null;
		$GLOBALS['pwmlang_unit_options'][ $option ] = $value;
		try {
			$callback();
		} finally {
			if ( $had ) {
				$GLOBALS['pwmlang_unit_options'][ $option ] = $prev;
			} else {
				unset( $GLOBALS['pwmlang_unit_options'][ $option ] );
			}
		}
	}
}
