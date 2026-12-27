<?php
/**
 * Redirect and preference security tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Router;

final class Redirect_Integration_Test extends WP_UnitTestCase {

	public function test_cookie_contract_is_one_year_lax_http_only_and_root_scoped(): void {
		$options = ( new Preference_Cookie() )->options( 100 );

		self::assertSame( 100 + YEAR_IN_SECONDS, $options['expires'] );
		self::assertSame( '/', $options['path'] );
		self::assertSame( 'Lax', $options['samesite'] );
		self::assertTrue( $options['httponly'] );
	}

	public function test_cookie_reader_accepts_only_active_two_character_values(): void {
		$cookie                             = new Preference_Cookie();
		$_COOKIE[ Preference_Cookie::NAME ] = 'de';
		self::assertSame( 'de', $cookie->read( array( 'de', 'en' ) ) );
		$_COOKIE[ Preference_Cookie::NAME ] = "de\r\nInjected";
		self::assertNull( $cookie->read( array( 'de', 'en' ) ) );
		unset( $_COOKIE[ Preference_Cookie::NAME ] );
	}

	public function test_preference_redirect_headers_are_private_and_vary_on_both_inputs(): void {
		self::assertSame(
			array(
				'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
				'Vary'          => 'Cookie, Accept-Language',
			),
			Request_Router::preference_headers()
		);
	}

	public function test_cookie_store_rejects_trailing_newline_and_skips_matching_value(): void {
		$cookie = new Preference_Cookie();
		self::assertFalse( $cookie->store( "en\n" ) );

		$_COOKIE[ Preference_Cookie::NAME ] = 'en';
		try {
			self::assertFalse( $cookie->store( 'en' ) );
		} finally {
			unset( $_COOKIE[ Preference_Cookie::NAME ] );
		}
	}
}
