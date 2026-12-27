<?php
/**
 * Translation repository cache versions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use InvalidArgumentException;

/**
 * Invalidates prefetched translation maps after every committed mutation.
 */
final class Cache_Versions {

	private const GROUP = 'pwmlang_database';

	/**
	 * Return the current mutation version.
	 */
	public function get( string $domain ): int {
		$this->assert_domain( $domain );

		$value = wp_cache_get( "version_{$domain}", self::GROUP );

		return false === $value ? 0 : (int) $value;
	}

	/**
	 * Increment and return a mutation version.
	 */
	public function bump( string $domain ): int {
		$this->assert_domain( $domain );
		$key = "version_{$domain}";

		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			if ( wp_cache_add( $key, 1, self::GROUP ) ) {
				return 1;
			}

			$version = wp_cache_incr( $key, 1, self::GROUP );
			if ( false !== $version ) {
				return (int) $version;
			}
		}

		throw new \RuntimeException( 'Unable to atomically advance the translation cache version.' );
	}

	/**
	 * Restrict cache keys to fixed domains.
	 */
	private function assert_domain( string $domain ): void {
		if ( ! in_array( $domain, array( 'posts', 'terms' ), true ) ) {
			throw new InvalidArgumentException( 'Unknown translation cache domain.' );
		}
	}
}
