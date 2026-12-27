<?php
/**
 * Exact-ID request path and preview validation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/**
 * Recognizes language-root ID paths and validates WordPress preview nonces.
 */
final class Exact_Request_Path {

	public function matches_current(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';

		return $this->matches( $uri, home_url( '/' ) );
	}

	public function matches( string $request_uri, string $home_url ): bool {
		$path      = $this->path( $request_uri );
		$home_path = rtrim( $this->path( $home_url ), '/' );
		if ( '' !== $home_path && str_starts_with( $path, $home_path . '/' ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		return 1 === preg_match( '#^/[a-z]{2}/(?:index\.php)?/?$#', $path );
	}

	/**
	 * Validate the non-public preview credentials WordPress keeps in the request.
	 */
	public function is_valid_preview( int $post_id ): bool {
		if (
			! isset( $_GET['preview_id'], $_GET['preview_nonce'] )
			|| ! is_scalar( $_GET['preview_id'] )
			|| ! is_scalar( $_GET['preview_nonce'] )
		) {
			return false;
		}

		$request_id = absint( wp_unslash( (string) $_GET['preview_id'] ) );
		$nonce      = sanitize_text_field( wp_unslash( (string) $_GET['preview_nonce'] ) );

		return $post_id === $request_id
		&& false !== wp_verify_nonce( $nonce, 'post_preview_' . $post_id );
	}

	private function path( string $url ): string {
		$without_origin = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $url );

		return explode( '?', $without_origin, 2 )[0];
	}
}
