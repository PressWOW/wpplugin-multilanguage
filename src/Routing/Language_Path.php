<?php
/**
 * Language-folder path operations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/**
 * Parses request paths relative to the configured WordPress home path.
 */
final class Language_Path {

	private string $home_path;

	private string $uploads_path;

	public function __construct( string $home_path = '', string $uploads_path = '' ) {
		$this->home_path    = $this->normalize_base( $home_path );
		$this->uploads_path = $this->normalize_base( $uploads_path );
	}

	/**
	 * Return the active folder code, if present.
	 *
	 * @param array<int, string> $codes Active codes.
	 */
	public function language( string $request_uri, array $codes ): ?string {
		$segment = $this->first_segment( $request_uri );

		return in_array( $segment, $codes, true ) ? $segment : null;
	}

	/**
	 * Return the first request segment relative to the configured home path.
	 */
	public function first_segment( string $request_uri ): string {
		$relative = trim( $this->relative( $request_uri ), '/' );

		return explode( '/', $relative, 2 )[0];
	}

	/**
	 * Remove an active language folder.
	 *
	 * @param array<int, string> $codes Active codes.
	 */
	public function unprefixed( string $request_uri, array $codes ): string {
		$relative = $this->relative( $request_uri );
		$code     = $this->language( $request_uri, $codes );
		if ( null === $code ) {
			return $relative;
		}

		$without = substr( $relative, strlen( '/' . $code ) );

		return '' === $without ? '/' : $without;
	}

	/**
	 * Add or replace a language folder.
	 *
	 * @param array<int, string> $codes Active codes.
	 */
	public function prefix( string $request_uri, string $code, array $codes ): string {
		$relative = $this->unprefixed( $request_uri, $codes );
		$suffix   = '/' === $relative ? '/' : $relative;

		return $this->home_path . '/' . $code . $suffix;
	}

	/**
	 * Return a path in the configured public home-path space.
	 */
	public function public_path( string $value ): string {
		$relative = $this->relative( $value );

		return $this->home_path . $relative;
	}

	public function is_excluded( string $request_uri ): bool {
		$path = rawurldecode( $this->path_only( $request_uri ) );
		if ( '' !== $this->uploads_path && ( $path === $this->uploads_path || str_starts_with( $path, $this->uploads_path . '/' ) ) ) {
			return true;
		}
		$relative       = ltrim( $this->relative( $path ), '/' );
		$infrastructure = '#^(?:wp-admin(?:/|$)|wp-login\.php(?:/|$)|wp-json(?:/|$)|wp-cron\.php$|xmlrpc\.php$|robots\.txt$|favicon\.ico$|\.well-known(?:/|$)|llms\.txt$|wp-(?:content|includes)(?:/|$)|(?=[^/]*(?:^|[-_])sitemap(?:[-_.]|$))[^/]+\.(?:xml|xsl)$)#i';
		if ( 1 === preg_match( $infrastructure, $relative ) ) {
			return true;
		}
		$without_language = (string) preg_replace( '#^[a-z]{2}/#', '', $relative );
		if ( $without_language !== $relative && 1 === preg_match( $infrastructure, $without_language ) ) {
			return true;
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters virtual root paths and regex patterns excluded from language-folder routing.
			 *
			 * @param array<int, string> $patterns Exact relative paths (e.g. '/BingSiteAuth.xml') or regex patterns delimited with '#'.
			 * @param string             $relative Request path relative to the WordPress home path without leading slash.
			 * @param string             $path     Normalized request path without query or fragment.
			 */
			$extra_patterns = (array) apply_filters( 'pwmlang_excluded_paths', array(), $relative, $path );

			foreach ( $extra_patterns as $pattern ) {
				if ( ! is_string( $pattern ) ) {
					continue;
				}
				$pattern = trim( $pattern );
				if ( '' === $pattern ) {
					continue;
				}
				if ( str_starts_with( $pattern, '#' ) && false !== strrpos( $pattern, '#', 1 ) ) {
					if (
						1 === preg_match( $pattern, $relative )
						|| ( $without_language !== $relative && 1 === preg_match( $pattern, $without_language ) )
					) {
						return true;
					}
					continue;
				}
				$normalized = ltrim( $pattern, '/' );
				if (
					'' !== $normalized
					&& (
						0 === strcasecmp( $relative, $normalized )
						|| ( $without_language !== $relative && 0 === strcasecmp( $without_language, $normalized ) )
					)
				) {
					return true;
				}
			}
		}

		return false;
	}

	private function relative( string $request_uri ): string {
		$path = $this->path_only( $request_uri );
		$path = '/' . ltrim( $path, '/' );
		if ( '' !== $this->home_path && ( $path === $this->home_path || str_starts_with( $path, $this->home_path . '/' ) ) ) {
			$path = substr( $path, strlen( $this->home_path ) );
		}

		return '' === $path ? '/' : $path;
	}

	private function normalize_base( string $path ): string {
		$path = $this->path_only( $path );

		return '/' === $path ? '' : rtrim( '/' . trim( $path, '/' ), '/' );
	}

	private function path_only( string $value ): string {
		$value  = explode( '#', $value, 2 )[0];
		$value  = explode( '?', $value, 2 )[0];
		$scheme = strpos( $value, '://' );
		if ( false !== $scheme ) {
			$slash = strpos( $value, '/', $scheme + 3 );
			return false === $slash ? '/' : substr( $value, $slash );
		}

		return $value;
	}
}
