<?php
/**
 * WordPress function fallback for pure job-store unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'maybe_serialize' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Guarded WordPress test double.
	function maybe_serialize( mixed $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors WordPress option serialization in a pure unit test.
		return serialize( $value );
	}
}
