<?php
/**
 * Public PHP integration contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Locks the guarded global helper surface and its unavailable-plugin values.
 */
final class Public_Functions_Test extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', __DIR__ );
		}
		require_once dirname( __DIR__, 5 ) . '/src/functions.php';
	}

	public function test_frozen_helper_surface_exists(): void {
		$helpers = array(
			'pwmlang_get_languages',
			'pwmlang_get_language',
			'pwmlang_get_current_language',
			'pwmlang_get_default_language',
			'pwmlang_get_language_home_url',
			'pwmlang_get_post_language',
			'pwmlang_get_term_language',
			'pwmlang_get_comment_language',
			'pwmlang_get_post_type_mode',
			'pwmlang_get_taxonomy_mode',
			'pwmlang_get_projected_post_content',
			'pwmlang_set_post_language',
			'pwmlang_set_term_language',
			'pwmlang_get_post_translations',
			'pwmlang_get_authoritative_post_translations',
			'pwmlang_get_term_translations',
			'pwmlang_get_post_translation',
			'pwmlang_get_term_translation',
			'pwmlang_get_exact_post_url',
			'pwmlang_get_exact_term_url',
			'pwmlang_get_hreflang_entries',
			'pwmlang_get_canonical_url',
			'pwmlang_get_nav_menu_locations',
			'pwmlang_set_nav_menu_location',
			'pwmlang_with_language',
			'pwmlang_with_all_languages',
		);

		foreach ( $helpers as $helper ) {
			self::assertTrue( function_exists( $helper ), $helper );
		}
	}

	public function test_unavailable_plugin_returns_documented_neutral_values(): void {
		$instance = new \ReflectionProperty( \PressWOW\MultiLanguage\Plugin::class, 'instance' );
		$current  = $instance->getValue();
		$instance->setValue( null, null );
		try {
			self::assertSame( array(), pwmlang_get_languages() );
			self::assertNull( pwmlang_get_language( 'de' ) );
			self::assertSame( '', pwmlang_get_current_language() );
			self::assertSame( '', pwmlang_get_default_language() );
			self::assertSame( '', pwmlang_get_language_home_url( 'de' ) );
			self::assertSame( '', pwmlang_get_post_language( 1 ) );
			self::assertSame( '', pwmlang_get_term_language( 1 ) );
			self::assertSame( '', pwmlang_get_comment_language( 1 ) );
			self::assertSame( 'off', pwmlang_get_post_type_mode( 'post' ) );
			self::assertSame( 'off', pwmlang_get_taxonomy_mode( 'category' ) );
			self::assertSame( '', pwmlang_get_projected_post_content( 1 ) );
			self::assertSame( array(), pwmlang_get_post_translations( 1 ) );
			self::assertSame( array(), pwmlang_get_authoritative_post_translations( 1 ) );
			self::assertSame( array(), pwmlang_get_term_translations( 1, 'category' ) );
			self::assertSame( 0, pwmlang_get_post_translation( 1, 'de' ) );
			self::assertSame( 0, pwmlang_get_term_translation( 1, 'category', 'de' ) );
			self::assertFalse( pwmlang_set_post_language( 1, 'de' ) );
			self::assertFalse( pwmlang_set_term_language( 1, 'category', 'de' ) );
			self::assertSame( '', pwmlang_get_exact_post_url( 1 ) );
			self::assertSame( '', pwmlang_get_exact_term_url( 1, 'category' ) );
			self::assertSame( array(), pwmlang_get_hreflang_entries() );
			self::assertSame( '', pwmlang_get_canonical_url() );
			self::assertSame( array(), pwmlang_get_nav_menu_locations() );
			self::assertFalse( pwmlang_set_nav_menu_location( 'primary', 1, 'de' ) );

			self::assertNull( pwmlang_with_language( 'de', static fn(): string => 'must not run' ) );
			self::assertNull( pwmlang_with_all_languages( static fn(): string => 'must not run' ) );
		} finally {
			$instance->setValue( null, $current );
		}
	}
}
