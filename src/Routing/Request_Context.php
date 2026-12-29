<?php
/**
 * Frontend request context, exact-ID path recognition, and preview validation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Reads and classifies the current frontend request. */
final class Request_Context {

	private ?string $eligible_cache_key = null;
	private bool $eligible_cache_value  = false;

	public function __construct( private Language_Catalog $languages, private Rewrite_Manager $rewrites, private Language_Path $paths, private ?Settings_Repository $settings = null ) {}

	public function eligible(): bool {
		$permalink = (string) get_option( 'permalink_structure', '' );
		if ( '' === $permalink ) {
			return false;
		}
		$uri = $this->uri();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cache key for read-only request classification.
		$rest_route      = is_string( $_GET['rest_route'] ?? null ) ? $_GET['rest_route'] : '';
		$has_path_filter = false !== has_filter( 'pwmlang_excluded_paths' );
		$key             = $uri . '|' . $permalink . '|' . ( $this->settings?->read_generation() ?? ( $this->rewrites->routing_enabled() ? 1 : 0 ) ) . '|' . ( is_admin() ? '1' : '0' ) . '|' . ( wp_doing_ajax() ? '1' : '0' ) . '|' . ( wp_doing_cron() ? '1' : '0' ) . '|' . ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ? '1' : '0' ) . '|' . ( wp_is_serving_rest_request() || wp_is_rest_endpoint() ? '1' : '0' ) . '|' . $rest_route;
		if ( ! $has_path_filter && $key === $this->eligible_cache_key ) {
			return $this->eligible_cache_value;
		}
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$vars  = array();
		if ( '' !== $query ) {
			wp_parse_str( $query, $vars );
		}
		$excluded_query = array_any( array_keys( $vars ), static fn( int|string $k ): bool => in_array( $k, array( 'rest_route', 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet' ), true ) || 1 === preg_match( '/(?:^|[_-])sitemap(?:[_-]|$)/', (string) $k ) );
		$eligible       = $this->rewrites->routing_enabled() && ! $this->paths->is_excluded( $uri ) && ! $excluded_query && $this->is_frontend_request();
		if ( ! $has_path_filter ) {
			$this->eligible_cache_key   = $key;
			$this->eligible_cache_value = $eligible;
		}
		return $eligible;
	}

	public function is_frontend_request(): bool {
		return self::is_frontend_environment( $this->uri() );
	}

	public static function is_current_frontend_request(): bool {
		return self::is_frontend_environment( self::current_uri() );
	}

	public static function current_uri(): string {
		return str_replace( array( "\r", "\n" ), '', isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' );
	}

	public function uri(): string {
		return self::current_uri();
	}

	public function accept_language(): string {
		return isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) && is_string( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? substr( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ), 0, 8192 ) : '';
	}

	/** @return array<int,string> */
	public function all_codes(): array {
		return array_keys( $this->languages->all() );
	}

	/** @return array<int,string> */
	public function active_codes(): array {
		return array_keys( $this->languages->all( true ) );
	}

	public function folder(): ?string {
		return $this->paths->language( $this->uri(), $this->all_codes() );
	}

	public function active_folder(): ?string {
		return $this->paths->language( $this->uri(), $this->active_codes() );
	}

	public function first_segment(): string {
		return $this->paths->first_segment( $this->uri() );
	}

	public function unprefixed_path(): string {
		return $this->paths->unprefixed( $this->uri(), $this->all_codes() );
	}

	public function prefix( string $language ): string {
		return $this->paths->prefix( $this->uri(), $language, $this->all_codes() );
	}

	public function url_language( string $url ): ?string {
		return '' === $url ? null : $this->paths->language( (string) wp_parse_url( $url, PHP_URL_PATH ), $this->all_codes() );
	}

	public function absolute_url( string $path ): string {
		$home  = wp_parse_url( home_url( '/' ) );
		$query = (string) wp_parse_url( $this->uri(), PHP_URL_QUERY );
		return ( is_string( $home['scheme'] ?? null ) ? $home['scheme'] : ( is_ssl() ? 'https' : 'http' ) ) . '://' . ( is_string( $home['host'] ?? null ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) . $path . ( '' === $query ? '' : '?' . $query );
	}

	public function matches_exact_id_path(): bool {
		return self::is_exact_id_path( $this->uri(), home_url( '/' ) );
	}

	public static function matches_current_exact_id_path(): bool {
		return self::is_exact_id_path( self::current_uri(), home_url( '/' ) );
	}

	public static function is_exact_id_path( string $request_uri, string $home_url ): bool {
		$strip     = static fn( string $u ): string => explode( '?', (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $u ), 2 )[0];
		$path      = $strip( $request_uri );
		$home_path = rtrim( $strip( $home_url ), '/' );
		if ( '' !== $home_path && str_starts_with( $path, $home_path . '/' ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}
		return 1 === preg_match( '#^/[a-z]{2}/(?:index\.php)?/?$#', $path );
	}

	public static function is_valid_preview( int $post_id ): bool {
		if ( ! isset( $_GET['preview_id'], $_GET['preview_nonce'] ) || ! is_scalar( $_GET['preview_id'] ) || ! is_scalar( $_GET['preview_nonce'] ) ) {
			return false;
		}
		$request_id = absint( wp_unslash( (string) $_GET['preview_id'] ) );
		return $post_id === $request_id && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['preview_nonce'] ) ), 'post_preview_' . $post_id );
	}

	private static function is_frontend_environment( string $uri ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification before core defines REST_REQUEST.
		$raw_rest_route = $_GET['rest_route'] ?? '';
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || wp_is_serving_rest_request() || wp_is_rest_endpoint() || ( is_string( $raw_rest_route ) && '' !== trim( sanitize_text_field( wp_unslash( $raw_rest_route ) ) ) ) ) {
			return false;
		}
		if ( '' === $uri ) {
			return true;
		}
		$request_path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$rest_path    = '/' . trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) . '/' . rest_get_url_prefix(), '/' );
		return $request_path !== $rest_path && ! str_starts_with( $request_path, $rest_path . '/' );
	}
}
