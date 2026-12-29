<?php
/**
 * Canonical redirect URL policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/** Normalizes canonical redirect URLs against the configured public site. */
final class Canonical_Redirect_Policy {

	public function __construct( private Language_Path $paths ) {}

	public function is_public_origin( string $candidate_url, string $public_home_url ): bool {
		$candidate = wp_parse_url( $candidate_url );
		$home      = wp_parse_url( $public_home_url );
		return is_array( $candidate ) && is_array( $home ) && $this->same_public_origin( $candidate, $home );
	}

	/** @param array<int, string> $codes Configured language codes. */
	public function repair_public_path( string|false $redirect_url, string $public_home_url, array $codes ): string|false {
		if ( ! is_string( $redirect_url ) ) {
			return false;
		}
		$redirect = wp_parse_url( $redirect_url );
		$home     = wp_parse_url( $public_home_url );
		$path     = is_array( $redirect ) ? (string) ( $redirect['path'] ?? '/' ) : '';
		if ( ! is_array( $redirect ) || ! is_array( $home ) || ! $this->same_public_origin( $redirect, $home ) || null === $this->paths->language( $path, $codes ) ) {
			return $redirect_url;
		}
		$redirect['path'] = $this->paths->public_path( $path );
		return Language_Path::build_url( $redirect );
	}

	public function is_self_redirect( string|false $redirect_url, string $request_uri ): bool {
		if ( ! is_string( $redirect_url ) ) {
			return false;
		}
		$request_path  = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$redirect_raw  = (string) wp_parse_url( $redirect_url, PHP_URL_PATH );
		$path          = $this->paths->public_path( $request_path );
		$redirect_path = $this->paths->public_path( $redirect_raw );
		return ( ( $redirect_path === $path && ( str_ends_with( $request_path, '/' ) || ! str_ends_with( $redirect_raw, '/' ) ) ) || ( str_ends_with( $request_path, '/' ) && rtrim( $redirect_path, '/\\' ) === rtrim( $path, '/\\' ) ) ) && $this->canonical_query( $redirect_url ) === $this->canonical_query( $request_uri );
	}

	/**
	 * @param array<string, mixed> $candidate Parsed canonical destination.
	 * @param array<string, mixed> $home      Parsed configured home URL.
	 */
	private function same_public_origin( array $candidate, array $home ): bool {
		if ( isset( $candidate['user'] ) || isset( $candidate['pass'] ) || isset( $home['user'] ) || isset( $home['pass'] ) ) {
			return false;
		}
		$home_scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
		$home_host   = strtolower( (string) ( $home['host'] ?? '' ) );
		$port        = static fn( array $p ): ?int => isset( $p['port'] ) ? (int) $p['port'] : match ( strtolower( (string) ( $p['scheme'] ?? '' ) ) ) {
			'http'  => 80,
			'https' => 443,
			default => null,
		};
		return in_array( $home_scheme, array( 'http', 'https' ), true ) && strtolower( (string) ( $candidate['scheme'] ?? '' ) ) === $home_scheme && '' !== $home_host && strtolower( (string) ( $candidate['host'] ?? '' ) ) === $home_host && $port( $candidate ) === $port( $home );
	}

	/** @return array<string|int, mixed> */
	private function canonical_query( string $url ): array {
		$values = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $values );
		return $this->sort_query_values( $values );
	}

	/**
	 * @param array<string|int, mixed> $values Parsed query values.
	 * @return array<string|int, mixed>
	 */
	private function sort_query_values( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) ) {
				$values[ $key ] = $this->sort_query_values( $value );
			}
		}
		if ( ! array_is_list( $values ) ) {
			ksort( $values, SORT_STRING );
		}
		return $values;
	}
}
