<?php
/**
 * WordPress function fallback for pure job-store unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'maybe_serialize' ) ) {
	/**
	 * @param mixed $value Value.
	 */
	function maybe_serialize( $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors WordPress option serialization in a pure unit test.
		return serialize( $value );
	}
}
