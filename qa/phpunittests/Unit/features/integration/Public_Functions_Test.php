<?php
/**
 * Public PHP integration contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Public_Functions_Test extends TestCase {
	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', __DIR__ );
		}
		require_once dirname( __DIR__, 5 ) . '/src/functions.php';
	}

	public function test_unavailable_plugin_returns_documented_neutral_values(): void {
		$instance = new \ReflectionProperty( \PressWOW\MultiLanguage\Plugin::class, 'instance' );
		$current  = $instance->getValue();
		$instance->setValue( null, null );
		try {
			$groups = array(
				array( array(), array( pwmlang_get_languages(), pwmlang_get_post_translations( 1 ), pwmlang_get_authoritative_post_translations( 1 ), pwmlang_get_term_translations( 1, 'category' ), pwmlang_get_hreflang_entries(), pwmlang_get_nav_menu_locations() ) ),
				array( '', array( pwmlang_get_current_language(), pwmlang_get_default_language(), pwmlang_get_language_home_url( 'de' ), pwmlang_get_post_language( 1 ), pwmlang_get_term_language( 1 ), pwmlang_get_comment_language( 1 ), pwmlang_get_projected_post_content( 1 ), pwmlang_get_exact_post_url( 1 ), pwmlang_get_exact_term_url( 1, 'category' ), pwmlang_get_canonical_url() ) ),
				array( 'off', array( pwmlang_get_post_type_mode( 'post' ), pwmlang_get_taxonomy_mode( 'category' ) ) ),
				array( 0, array( pwmlang_get_post_translation( 1, 'de' ), pwmlang_get_term_translation( 1, 'category', 'de' ) ) ),
				array( false, array( pwmlang_set_post_language( 1, 'de' ), pwmlang_set_term_language( 1, 'category', 'de' ), pwmlang_set_nav_menu_location( 'primary', 1, 'de' ) ) ),
				array( null, array( pwmlang_get_language( 'de' ), pwmlang_with_language( 'de', static fn(): string => 'must not run' ), pwmlang_with_all_languages( static fn(): string => 'must not run' ) ) ),
			);
			foreach ( $groups as $group ) {
				foreach ( $group[1] as $actual ) {
					self::assertSame( $group[0], $actual );
				}
			}
		} finally {
			$instance->setValue( null, $current );
		}
	}
}
