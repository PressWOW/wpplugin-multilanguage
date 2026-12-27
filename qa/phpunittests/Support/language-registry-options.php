<?php
/**
 * Namespaced option seam for pure language-registry tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Options\Settings_Repository;

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Minimal constructor fixture for settings reads that stay on get_option().
	 */
	class wpdb {}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, mixed $default = false ): mixed {
		return $GLOBALS['pwmlang_unit_options'][ $option ] ?? $default;
	}
}

function pwmlang_unit_settings_repository(): Settings_Repository {
	global $wpdb;
	if ( function_exists( 'update_option' ) && isset( $GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] ) ) {
		update_option(
			Settings_Repository::OPTION,
			$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ],
			false
		);
	}

	return new Settings_Repository(
		$wpdb instanceof wpdb ? $wpdb : new wpdb()
	);
}
