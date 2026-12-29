<?php
/**
 * Language-folder path operations and shared URL helpers.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/** Parses request paths relative to the configured WordPress home path. */
final class Language_Path {

	private const INFRASTRUCTURE_REGEX = '#^(?:wp-admin(?:/|$)|wp-login\.php(?:/|$)|wp-json(?:/|$)|wp-cron\.php$|xmlrpc\.php$|robots\.txt$|favicon\.ico$|\.well-known(?:/|$)|llms\.txt$|wp-(?:content|includes)(?:/|$)|(?=[^/]*(?:^|[-_])sitemap(?:[-_.]|$))[^/]+\.(?:xml|xsl)$)#i';

	private string $home_path;
	private string $uploads_path;

	public function __construct( string $home_path = '', string $uploads_path = '' ) {
		$normalize          = function ( string $p ): string {
			$p = $this->path_only( $p );
			return '/' === $p ? '' : rtrim( '/' . trim( $p, '/' ), '/' );
		};
		$this->home_path    = $normalize( $home_path );
		$this->uploads_path = $normalize( $uploads_path );
	}

	/** @param array<string, mixed> $parts Parsed URL components. */
	public static function build_url( array $parts ): string {
		$user = (string) ( $parts['user'] ?? '' );
		$auth = '' === $user ? '' : $user . ( isset( $parts['pass'] ) ? ':' . $parts['pass'] : '' ) . '@';
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' ) . $auth . (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . (string) ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	public static function with_pagination( string $url, ?int $page = null ): string {
		$raw  = null === $page ? get_query_var( 'paged' ) : $page;
		$page = max( 1, is_numeric( $raw ) ? (int) $raw : 0 );
		if ( 1 === $page || '' === $url ) {
			return $url;
		}
		global $wp_rewrite;
		$base = isset( $wp_rewrite->pagination_base ) && is_string( $wp_rewrite->pagination_base ) && '' !== $wp_rewrite->pagination_base ? $wp_rewrite->pagination_base : 'page';
		if ( 1 === preg_match( '#/' . preg_quote( $base, '#' ) . '/' . $page . '/?$#', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return $url;
		}
		$parts = explode( '?', $url, 2 );
		return trailingslashit( $parts[0] ) . user_trailingslashit( $base . '/' . $page, 'paged' ) . ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}

	/** @param array<int, string> $codes Active codes. */
	public function language( string $request_uri, array $codes ): ?string {
		$segment = $this->first_segment( $request_uri );
		return in_array( $segment, $codes, true ) ? $segment : null;
	}

	public function first_segment( string $request_uri ): string {
		return explode( '/', trim( $this->relative( $request_uri ), '/' ), 2 )[0];
	}

	/** @param array<int, string> $codes Active codes. */
	public function unprefixed( string $request_uri, array $codes ): string {
		$relative = $this->relative( $request_uri );
		$code     = $this->language( $request_uri, $codes );
		$without  = null === $code ? $relative : substr( $relative, strlen( '/' . $code ) );
		return '' === $without ? '/' : $without;
	}

	/** @param array<int, string> $codes Active codes. */
	public function prefix( string $request_uri, string $code, array $codes ): string {
		return $this->home_path . '/' . $code . $this->unprefixed( $request_uri, $codes );
	}

	public function public_path( string $value ): string {
		return $this->home_path . $this->relative( $value );
	}

	public function is_excluded( string $request_uri ): bool {
		$path = rawurldecode( $this->path_only( $request_uri ) );
		if ( '' !== $this->uploads_path && ( $path === $this->uploads_path || str_starts_with( $path, $this->uploads_path . '/' ) ) ) {
			return true;
		}
		$relative   = ltrim( $this->relative( $path ), '/' );
		$stripped   = (string) preg_replace( '#^[a-z]{2}/#', '', $relative );
		$candidates = $stripped !== $relative ? array( $relative, $stripped ) : array( $relative );
		if ( array_any( $candidates, static fn( string $c ): bool => 1 === preg_match( self::INFRASTRUCTURE_REGEX, $c ) ) ) {
			return true;
		}
		if ( ! function_exists( 'apply_filters' ) ) {
			return false;
		}
		foreach ( (array) apply_filters( 'pwmlang_excluded_paths', array(), $relative, $path ) as $pattern ) {
			$pattern  = is_string( $pattern ) ? trim( $pattern ) : '';
			$is_regex = '' !== $pattern && str_starts_with( $pattern, '#' ) && false !== strrpos( $pattern, '#', 1 );
			$target   = $is_regex ? $pattern : ltrim( $pattern, '/' );
			if ( '' !== $target && array_any( $candidates, static fn( string $c ): bool => $is_regex ? 1 === preg_match( $target, $c ) : 0 === strcasecmp( $c, $target ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function relative( string $request_uri ): string {
		$path = '/' . ltrim( $this->path_only( $request_uri ), '/' );
		if ( '' !== $this->home_path && ( $path === $this->home_path || str_starts_with( $path, $this->home_path . '/' ) ) ) {
			$path = substr( $path, strlen( $this->home_path ) );
		}
		return '' === $path ? '/' : $path;
	}

	private function path_only( string $value ): string {
		$value  = explode( '?', explode( '#', $value, 2 )[0], 2 )[0];
		$scheme = strpos( $value, '://' );
		$slash  = false !== $scheme ? strpos( $value, '/', $scheme + 3 ) : false;
		return false !== $scheme ? ( false === $slash ? '/' : substr( $value, $slash ) ) : $value;
	}
}
