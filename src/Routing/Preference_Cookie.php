<?php
/**
 * Preferred-language cookie.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

/**
 * Reads and writes the last valid frontend folder language.
 */
final class Preference_Cookie {

	public const NAME = 'pwmlang_language';

	public const LIFETIME = 31536000;

	/**
	 * Return a valid active preference.
	 *
	 * @param array<int, string> $active_codes Active codes.
	 */
	public function read( array $active_codes ): ?string {
		$value = isset( $_COOKIE[ self::NAME ] ) && is_string( $_COOKIE[ self::NAME ] )
		? sanitize_key( wp_unslash( $_COOKIE[ self::NAME ] ) )
		: '';

		return in_array( $value, $active_codes, true ) ? $value : null;
	}

	/**
	 * Persist a validated preference for one year.
	 */
	public function store( string $code ): bool {
		if ( headers_sent() || 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return false;
		}
		if ( isset( $_COOKIE[ self::NAME ] ) && is_string( $_COOKIE[ self::NAME ] ) && $_COOKIE[ self::NAME ] === $code ) {
			return false;
		}

		$_COOKIE[ self::NAME ] = $code;

		return setcookie( self::NAME, $code, $this->options() );
	}

	/**
	 * Exposed for deterministic security verification.
	 *
	 * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
	 */
	public function options( ?int $now = null ): array {
		return array(
			'expires'  => ( $now ?? time() ) + self::LIFETIME,
			'path'     => '/',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}
}
