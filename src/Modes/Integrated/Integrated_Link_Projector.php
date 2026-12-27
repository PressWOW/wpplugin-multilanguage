<?php
/**
 * Language-folder projection for integrated objects.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Routing\Language_Path;

/**
 * Projects one language-neutral object URL into an active language folder.
 */
final class Integrated_Link_Projector {

	public function __construct(
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Scoped_Context $context,
		private Language_Path $paths
	) {}

	/**
	 * Project a language-neutral URL without changing its object path.
	 */
	public function url( string $url, ?string $language = null ): string {
		if ( '' === $url ) {
			return '';
		}
		$code = $this->language( $language );
		if ( '' === $code ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$parts['path'] = $this->paths->prefix(
			(string) ( $parts['path'] ?? '/' ),
			$code,
			array_keys( $this->languages->all( true ) )
		);

		return $this->build_url( $parts );
	}

	private function language( ?string $explicit ): string {
		$active_languages = array_keys( $this->languages->all( true ) );
		if ( null !== $explicit ) {
			try {
				$explicit = $this->availability->canonical_code( $explicit );
			} catch ( \DomainException ) {
				return '';
			}

			return in_array( $explicit, $active_languages, true ) ? $explicit : '';
		}
		$current = $this->context->current()->code;
		if ( null !== $current && in_array( $current, $active_languages, true ) ) {
			return $current;
		}
		$default = $this->languages->default()->code ?? '';

		return in_array( $default, $active_languages, true )
		? $default
		: '';
	}

	/**
	 * @param array<string, mixed> $parts Parsed URL.
	 */
	private function build_url( array $parts ): string {
		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$user     = (string) ( $parts['user'] ?? '' );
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
