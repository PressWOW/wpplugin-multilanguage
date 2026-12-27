<?php
/**
 * Canonical redirect URL policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/**
 * Normalizes canonical redirect URLs against the configured public site.
 */
final class Canonical_Redirect_Policy {

	public function __construct( private Language_Path $paths ) {}

	/**
	 * Whether a URL belongs to the configured public origin.
	 */
	public function is_public_origin( string $candidate_url, string $public_home_url ): bool {
		$candidate = wp_parse_url( $candidate_url );
		$home      = wp_parse_url( $public_home_url );

		return is_array( $candidate )
		&& is_array( $home )
		&& $this->same_public_origin( $candidate, $home );
	}

	/**
	 * Keep same-origin core canonical destinations under the public home path.
	 *
	 * Reverse proxies may remove that path before PHP receives REQUEST_URI.
	 * The configured home URL is the trusted public origin: request headers do
	 * not authorize a rewrite.
	 *
	 * @param array<int, string> $codes Configured language codes.
	 */
	public function repair_public_path(
		string|false $redirect_url,
		string $public_home_url,
		array $codes
	): string|false {
		if ( ! is_string( $redirect_url ) ) {
			return false;
		}
		$redirect = wp_parse_url( $redirect_url );
		$home     = wp_parse_url( $public_home_url );
		if (
			! is_array( $redirect )
			|| ! is_array( $home )
			|| ! $this->same_public_origin( $redirect, $home )
		) {
			return $redirect_url;
		}
		$path = (string) ( $redirect['path'] ?? '/' );
		if ( null === $this->paths->language( $path, $codes ) ) {
			return $redirect_url;
		}
		$redirect['path'] = $this->paths->public_path( $path );

		return $this->build_url( $redirect );
	}

	/**
	 * Whether a trailing-slash redirect describes the current public request.
	 */
	public function is_self_redirect( string|false $redirect_url, string $request_uri ): bool {
		if ( ! is_string( $redirect_url ) ) {
			return false;
		}
		$request_path  = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$path          = $this->paths->public_path( $request_path );
		$redirect_path = $this->paths->public_path( (string) wp_parse_url( $redirect_url, PHP_URL_PATH ) );

		return str_ends_with( $request_path, '/' )
		&& rtrim( $redirect_path, '/\\' ) === rtrim( $path, '/\\' )
		&& $this->canonical_query( $redirect_url ) === $this->canonical_query( $request_uri );
	}

	/**
	 * Compare a parsed URL with the configured public origin.
	 *
	 * @param array<string, mixed> $candidate Parsed canonical destination.
	 * @param array<string, mixed> $home Parsed configured home URL.
	 */
	private function same_public_origin( array $candidate, array $home ): bool {
		if (
			isset( $candidate['user'] )
			|| isset( $candidate['pass'] )
			|| isset( $home['user'] )
			|| isset( $home['pass'] )
		) {
			return false;
		}
		$candidate_scheme = strtolower( (string) ( $candidate['scheme'] ?? '' ) );
		$home_scheme      = strtolower( (string) ( $home['scheme'] ?? '' ) );
		$candidate_host   = strtolower( (string) ( $candidate['host'] ?? '' ) );
		$home_host        = strtolower( (string) ( $home['host'] ?? '' ) );
		if (
			! in_array( $home_scheme, array( 'http', 'https' ), true )
			|| $candidate_scheme !== $home_scheme
			|| '' === $home_host
			|| $candidate_host !== $home_host
		) {
			return false;
		}

		return $this->effective_port( $candidate ) === $this->effective_port( $home );
	}

	/**
	 * Resolve an explicit or scheme-default URL port.
	 *
	 * @param array<string, mixed> $parts Parsed URL.
	 */
	private function effective_port( array $parts ): ?int {
		if ( isset( $parts['port'] ) ) {
			return (int) $parts['port'];
		}

		return match ( strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			'http' => 80,
			'https' => 443,
			default => null,
		};
	}

	/**
	 * Parse and order a query as request variables.
	 *
	 * Equivalent key order and encoding do not create a redirect. List value
	 * order remains significant. URL fragments are intentionally absent.
	 *
	 * @return array<string|int, mixed>
	 */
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

	/**
	 * Rebuild a parsed URL without consulting request headers.
	 *
	 * @param array<string, mixed> $parts Parsed URL.
	 */
	private function build_url( array $parts ): string {
		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$user     = $parts['user'] ?? '';
		$pass     = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$auth     = '' === $user ? '' : $user . $pass . '@';
		$host     = (string) ( $parts['host'] ?? '' );
		$port     = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path     = (string) ( $parts['path'] ?? '/' );
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $scheme . $auth . $host . $port . $path . $query . $fragment;
	}
}
