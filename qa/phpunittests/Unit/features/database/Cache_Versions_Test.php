<?php
/**
 * Cache version atomicity tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Cache_Versions;

require_once dirname( __DIR__, 3 ) . '/Support/cache-versions-functions.php';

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
		$GLOBALS['pwmlang_test_cache_sequence']                          = array( 'existing', 'evicted_before_incr', 'contender_wins_add', 'increment' );

		self::assertSame( 2, ( new Cache_Versions() )->bump( 'posts' ) );
		self::assertSame( 2, $GLOBALS['pwmlang_test_cache']['pwmlang_database:version_posts'] );
	}
}
