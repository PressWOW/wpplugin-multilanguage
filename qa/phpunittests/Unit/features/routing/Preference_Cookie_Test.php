<?php
/**
 * Preference cookie and redirect header security tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Router;

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-stubs.php';

final class Preference_Cookie_Test extends TestCase {
	public function test_cookie_contract_and_redirect_headers(): void {
		$options = ( new Preference_Cookie() )->options( 100 );

		self::assertSame( array( 100 + Preference_Cookie::LIFETIME, '/', 'Lax', true ), array( $options['expires'], $options['path'], $options['samesite'], $options['httponly'] ) );
		self::assertSame( array_combine( array( 'Cache-Control', 'Vary' ), array( 'private, no-cache, no-store, must-revalidate', 'Cookie, Accept-Language' ) ), Request_Router::preference_headers() );
	}

	public function test_cookie_reader_accepts_only_active_two_character_values(): void {
		$cookie = new Preference_Cookie();
		try {
			$_COOKIE[ Preference_Cookie::NAME ] = 'de';
			self::assertSame( 'de', $cookie->read( array( 'de', 'en' ) ) );
			$_COOKIE[ Preference_Cookie::NAME ] = "de\r\nInjected";
			self::assertNull( $cookie->read( array( 'de', 'en' ) ) );
		} finally {
			unset( $_COOKIE[ Preference_Cookie::NAME ] );
		}
	}

	public function test_cookie_store_enforces_strict_end_anchor_and_skips_matching_cookie(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Isolated CLI subprocess path literal.
		$autoload = var_export( dirname( __DIR__, 5 ) . '/vendor/autoload.php', true );
		$probe    = \pwmlang_run_php_probe(
			<<<PHP
function is_ssl(): bool { return false; }
require_once {$autoload};
\$cookie = new \\PressWOW\\MultiLanguage\\Routing\\Preference_Cookie();
unset( \$_COOKIE[ \\PressWOW\\MultiLanguage\\Routing\\Preference_Cookie::NAME ] );
\$newline = \$cookie->store( "en\\n" );
\$fresh   = \$cookie->store( 'en' );
\$_COOKIE[ \\PressWOW\\MultiLanguage\\Routing\\Preference_Cookie::NAME ] = 'en';
echo json_encode( array( headers_sent(), \$newline, \$fresh, \$cookie->store( 'en' ) ), JSON_THROW_ON_ERROR );
PHP
		);

		self::assertSame( 0, $probe['status'], $probe['output'] );
		self::assertSame( array( false, false, true, false ), json_decode( trim( $probe['output'] ), true, 512, JSON_THROW_ON_ERROR ) );
	}
}
