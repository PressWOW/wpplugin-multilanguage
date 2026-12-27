<?php
/**
 * Pure-test substitutes for WordPress URL helpers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * @return array<string, int|string>|int|string|null|false
	 */
	function wp_parse_url( string $url, int $component = -1 ): array|int|string|null|false {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_parse_str' ) ) {
	/**
	 * @param array<string, mixed> $result Parsed values.
	 */
	function wp_parse_str( string $input_string, array &$result ): void {
		parse_str( $input_string, $result );
	}
}
