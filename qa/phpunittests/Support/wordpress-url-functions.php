<?php
/**
 * Pure-test substitutes for WordPress URL helpers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): array|int|string|null|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure PHP test fallback for wp_parse_url().
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_parse_str' ) ) {
	function wp_parse_str( string $input_string, array &$result ): void {
		parse_str( $input_string, $result );
	}
}
