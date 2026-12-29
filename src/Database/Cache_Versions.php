<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use InvalidArgumentException;
use RuntimeException;

final class Cache_Versions {

	private const GROUP = 'pwmlang_database';

	public function get( string $domain ): int {
		$this->assert_domain( $domain );
		$value = wp_cache_get( "version_{$domain}", self::GROUP );
		return false === $value ? 0 : (int) $value;
	}

	public function bump( string $domain ): int {
		$this->assert_domain( $domain );
		$key = "version_{$domain}";
		for ( $i = 0; $i < 5; ++$i ) {
			if ( wp_cache_add( $key, 1, self::GROUP ) ) {
				return 1;
			}
			$version = wp_cache_incr( $key, 1, self::GROUP );
			if ( false !== $version ) {
				return (int) $version;
			}
		}
		throw new RuntimeException( 'Unable to atomically advance the translation cache version.' );
	}

	private function assert_domain( string $domain ): void {
		if ( 'posts' !== $domain && 'terms' !== $domain ) {
			throw new InvalidArgumentException( 'Unknown translation cache domain.' );
		}
	}
}
