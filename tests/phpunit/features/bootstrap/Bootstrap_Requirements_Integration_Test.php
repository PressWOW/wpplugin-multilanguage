<?php
/**
 * Runtime requirements integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/**
 * Verifies supported and unsupported bootstrap behavior.
 */
final class Bootstrap_Requirements_Integration_Test extends WP_UnitTestCase {

	/**
	 * Exact minimum and newer runtimes are accepted.
	 */
	public function test_supported_runtime_is_accepted_without_notice(): void {
		$notices_before = has_action( 'admin_notices' );

		self::assertTrue( pwmlang_check_requirements( '8.5.0', '7.2' ) );
		self::assertTrue( pwmlang_check_requirements( '8.6.0', '7.2-RC5' ) );
		self::assertSame( $notices_before, has_action( 'admin_notices' ) );
	}

	/**
	 * Unsupported runtimes fail closed and render escaped localized notices.
	 */
	public function test_unsupported_runtime_is_disabled_with_safe_notices(): void {
		global $wp_filter, $wp_version;

		self::assertFalse( pwmlang_check_requirements( '8.4.29', '7.1.4' ) );
		self::assertNotFalse( has_action( 'admin_notices' ) );

		ob_start();
		do_action( 'admin_notices' );
		$output = (string) ob_get_clean();

		self::assertStringContainsString( 'PressWOW Multi-Language requires PHP 8.5 or higher.', $output );
		self::assertStringContainsString( 'PressWOW Multi-Language requires WordPress 7.2 or higher.', $output );
		self::assertStringNotContainsString( '<script', $output );

		$init_callbacks_before = isset( $wp_filter['init'] )
			? array_sum( array_map( 'count', $wp_filter['init']->callbacks ) )
			: 0;
		$runtime_version       = $wp_version;

		try {
			$wp_version = '7.1.4';
			pwmlang_init();
		} finally {
			$wp_version = $runtime_version;
		}

		$init_callbacks_after = isset( $wp_filter['init'] )
			? array_sum( array_map( 'count', $wp_filter['init']->callbacks ) )
			: 0;

		self::assertSame( $init_callbacks_before, $init_callbacks_after );
	}
}
