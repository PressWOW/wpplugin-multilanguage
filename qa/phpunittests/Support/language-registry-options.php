<?php
/**
 * Shared option seam and language fixtures for pure unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once __DIR__ . '/wordpress-stubs.php';

if ( ! function_exists( 'get_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Guarded WordPress test double.
	function get_option( string $option, mixed $default_value = false ): mixed {
		return $GLOBALS['pwmlang_unit_options'][ $option ] ?? $default_value;
	}
}

function pwmlang_unit_settings_repository(): Settings_Repository {
	global $wpdb;
	if ( function_exists( 'update_option' ) && isset( $GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] ) ) {
		update_option( Settings_Repository::OPTION, $GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ], false );
	}
	return new Settings_Repository( $wpdb instanceof wpdb ? $wpdb : new wpdb() );
}

/**
 * @param array<string, mixed> $settings Temporary settings payload.
 * @param callable(): void     $callback Callback to execute.
 */
function pwmlang_unit_with_settings( array $settings, callable $callback ): void {
	$option = Settings_Repository::OPTION;
	if ( function_exists( 'update_option' ) ) {
		$original = get_option( $option, null );
		update_option( $option, $settings, false );
		try {
			$callback();
		} finally {
			null === $original ? delete_option( $option ) : update_option( $option, $original, false );
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
		}
		return;
	}

	$had_previous                               = array_key_exists( $option, $GLOBALS['pwmlang_unit_options'] ?? array() );
	$previous                                   = $GLOBALS['pwmlang_unit_options'][ $option ] ?? null;
	$GLOBALS['pwmlang_unit_options'][ $option ] = $settings;
	try {
		$callback();
	} finally {
		if ( $had_previous ) {
			$GLOBALS['pwmlang_unit_options'][ $option ] = $previous;
		} else {
			unset( $GLOBALS['pwmlang_unit_options'][ $option ] );
		}
	}
}

/** @return array<string, mixed> */
function pwmlang_unit_language_record( string $code = 'de', int $position = 0, bool $active = true, array $overrides = array() ): array {
	return array_merge(
		array(
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		),
		$overrides
	);
}

function pwmlang_unit_language_validator(): Language_Validator {
	return new Language_Validator(
		new Flag_Registry(),
		static fn( string $value ): string => trim( (string) preg_replace( '/<[^>]*>/', '', $value ) ),
		static fn( string $value ): string => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value )
	);
}
