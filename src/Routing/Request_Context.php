<?php
/**
 * Frontend request context.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Languages\Language_Catalog;

/**
 * Reads and classifies the current frontend request.
 */
final class Request_Context {

	public function __construct(
		private Language_Catalog $languages,
		private Rewrite_Manager $rewrites,
		private Language_Path $paths
	) {}

	public function eligible(): bool {
		if ( ! $this->rewrites->routing_enabled() || $this->paths->is_excluded( $this->uri() ) || $this->has_excluded_query() ) {
			return false;
		}

		return ! is_admin()
		&& ! wp_doing_cron()
		&& ! wp_doing_ajax()
		&& ! $this->is_rest_request()
		&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	public function uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? wp_unslash( $_SERVER['REQUEST_URI'] )
		: '/';

		return str_replace( array( "\r", "\n" ), '', $uri );
	}

	public function accept_language(): string {
		return isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) && is_string( $_SERVER['HTTP_ACCEPT_LANGUAGE'] )
		? substr( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ), 0, 8192 )
		: '';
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
		if ( '' === $url ) {
			return null;
		}

		return $this->paths->language( (string) wp_parse_url( $url, PHP_URL_PATH ), $this->all_codes() );
	}

	public function absolute_url( string $path ): string {
		$home   = wp_parse_url( home_url( '/' ) );
		$scheme = is_string( $home['scheme'] ?? null ) ? $home['scheme'] : ( is_ssl() ? 'https' : 'http' );
		$host   = is_string( $home['host'] ?? null ) ? $home['host'] : '';
		$port   = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$query  = (string) wp_parse_url( $this->uri(), PHP_URL_QUERY );

		return $scheme . '://' . $host . $port . $path . ( '' === $query ? '' : '?' . $query );
	}

	private function is_rest_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification before core defines REST_REQUEST.
		$raw_rest_route = $_GET['rest_route'] ?? '';
		$rest_route     = is_string( $raw_rest_route ) ? sanitize_text_field( wp_unslash( $raw_rest_route ) ) : '';
		if ( '' !== trim( $rest_route ) ) {
			return true;
		}
		$request_path = (string) wp_parse_url( $this->uri(), PHP_URL_PATH );
		$home_path    = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
		$rest_prefix  = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
		$rest_path    = '/' . trim( $home_path . '/' . $rest_prefix, '/' );

		return $request_path === $rest_path || str_starts_with( $request_path, $rest_path . '/' );
	}

	private function has_excluded_query(): bool {
		$query = (string) wp_parse_url( $this->uri(), PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		$variables = array();
		wp_parse_str( $query, $variables );
		foreach ( array_keys( $variables ) as $key ) {
			if (
				'rest_route' === $key
				|| in_array( $key, array( 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet' ), true )
				|| 1 === preg_match( '/(?:^|[_-])sitemap(?:[_-]|$)/', $key )
			) {
				return true;
			}
		}

		return false;
	}
}
