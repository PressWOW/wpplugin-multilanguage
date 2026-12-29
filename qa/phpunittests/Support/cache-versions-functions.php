<?php
/**
 * Namespace-local cache function doubles for Cache_Versions unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Namespace-local WordPress cache test doubles.

$GLOBALS['pwmlang_test_cache']          = array();
$GLOBALS['pwmlang_test_cache_sequence'] = array();
$GLOBALS['pwmlang_test_cache_enabled']  = false;

function wp_cache_get( string $key, string $group ): mixed {
	if ( ! $GLOBALS['pwmlang_test_cache_enabled'] && function_exists( '\wp_cache_get' ) ) {
		return \wp_cache_get( $key, $group );
	}
	return $GLOBALS['pwmlang_test_cache'][ "{$group}:{$key}" ] ?? false;
}

function wp_cache_add( string $key, mixed $value, string $group ): bool {
	if ( ! $GLOBALS['pwmlang_test_cache_enabled'] && function_exists( '\wp_cache_add' ) ) {
		return \wp_cache_add( $key, $value, $group );
	}
	$cache_key = "{$group}:{$key}";
	if ( 'contender_wins_add' === array_shift( $GLOBALS['pwmlang_test_cache_sequence'] ) ) {
		$GLOBALS['pwmlang_test_cache'][ $cache_key ] = 1;
		return false;
	}
	if ( array_key_exists( $cache_key, $GLOBALS['pwmlang_test_cache'] ) ) {
		return false;
	}
	$GLOBALS['pwmlang_test_cache'][ $cache_key ] = $value;
	return true;
}

function wp_cache_incr( string $key, int $offset, string $group ): int|false {
	if ( ! $GLOBALS['pwmlang_test_cache_enabled'] && function_exists( '\wp_cache_incr' ) ) {
		return \wp_cache_incr( $key, $offset, $group );
	}
	$cache_key = "{$group}:{$key}";
	if ( 'evicted_before_incr' === array_shift( $GLOBALS['pwmlang_test_cache_sequence'] ) ) {
		unset( $GLOBALS['pwmlang_test_cache'][ $cache_key ] );
		return false;
	}
	if ( ! array_key_exists( $cache_key, $GLOBALS['pwmlang_test_cache'] ) ) {
		return false;
	}
	$GLOBALS['pwmlang_test_cache'][ $cache_key ] += $offset;
	return (int) $GLOBALS['pwmlang_test_cache'][ $cache_key ];
}
// phpcs:enable
