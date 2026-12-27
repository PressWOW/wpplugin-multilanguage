<?php
/**
 * Cache version atomicity tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database {
	/**
	 * In-memory cache state for namespace-local WordPress function seams.
	 *
	 * @var array<string, mixed>
	 */
	$GLOBALS['pwmlang_test_cache'] = array();

	/**
	 * Simulated concurrent cache operation sequence.
	 *
	 * @var array<int, string>
	 */
	$GLOBALS['pwmlang_test_cache_sequence'] = array();

	$GLOBALS['pwmlang_test_cache_enabled'] = false;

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
		$event     = array_shift( $GLOBALS['pwmlang_test_cache_sequence'] );

		if ( 'contender_wins_add' === $event ) {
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
		$event     = array_shift( $GLOBALS['pwmlang_test_cache_sequence'] );

		if ( 'evicted_before_incr' === $event ) {
			unset( $GLOBALS['pwmlang_test_cache'][ $cache_key ] );
			return false;
		}

		if ( ! array_key_exists( $cache_key, $GLOBALS['pwmlang_test_cache'] ) ) {
			return false;
		}

		$GLOBALS['pwmlang_test_cache'][ $cache_key ] += $offset;
		return (int) $GLOBALS['pwmlang_test_cache'][ $cache_key ];
	}
}

namespace PressWOW\MultiLanguage\Tests\Unit {
	use PHPUnit\Framework\TestCase;
	use PressWOW\MultiLanguage\Database\Cache_Versions;

	/**
	 * Verifies atomic add/increment behavior under eviction and contention.
	 */
	final class Cache_Versions_Test extends TestCase {

		protected function setUp(): void {
			$GLOBALS['pwmlang_test_cache']          = array();
			$GLOBALS['pwmlang_test_cache_sequence'] = array();
			$GLOBALS['pwmlang_test_cache_enabled']  = true;
		}

		protected function tearDown(): void {
			$GLOBALS['pwmlang_test_cache_enabled'] = false;
		}

		public function test_bump_recovers_when_key_is_evicted_and_a_contender_recreates_it(): void {
			$GLOBALS['pwmlang_test_cache']['pwmlang_database:version_posts'] = 7;
			$GLOBALS['pwmlang_test_cache_sequence']                          = array(
				'existing',
				'evicted_before_incr',
				'contender_wins_add',
				'increment',
			);

			self::assertSame( 2, ( new Cache_Versions() )->bump( 'posts' ) );
			self::assertSame( 2, $GLOBALS['pwmlang_test_cache']['pwmlang_database:version_posts'] );
		}
	}
}
