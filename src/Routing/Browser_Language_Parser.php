<?php
/**
 * Accept-Language parsing.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Languages\Language;

/**
 * Selects an active language without treating wildcards as consent.
 */
final class Browser_Language_Parser {

	/**
	 * Match an Accept-Language header to active languages.
	 *
	 * @param array<int|string, Language> $languages Active languages.
	 */
	public function match( string $header, array $languages ): ?string {
		$preferences = array();
		foreach ( explode( ',', $header ) as $position => $part ) {
			$pieces  = array_map( 'trim', explode( ';', $part ) );
			$tag     = $this->normalize( (string) array_shift( $pieces ) );
			$quality = 1.0;
			$valid   = true;
			$seen_q  = false;
			if ( '' === $tag || '*' === $tag ) {
				continue;
			}
			foreach ( $pieces as $parameter ) {
				if ( 1 === preg_match( '/^q\\s*=\\s*(.+)$/i', $parameter, $matches ) ) {
					if ( $seen_q || 1 !== preg_match( '/^(?:0(?:\\.\\d{0,3})?|1(?:\\.0{0,3})?)$/', $matches[1] ) ) {
						$valid = false;
						break;
					}
					$seen_q  = true;
					$quality = (float) $matches[1];
					continue;
				}
				$valid = false;
				break;
			}
			if ( $valid && 0.0 < $quality ) {
				$preferences[] = array(
					'tag'      => $tag,
					'quality'  => $quality,
					'position' => $position,
				);
			}
		}

		usort(
			$preferences,
			static function ( array $first, array $second ): int {
				$quality = $second['quality'] <=> $first['quality'];

				return 0 !== $quality ? $quality : $first['position'] <=> $second['position'];
			}
		);

		foreach ( $preferences as $preference ) {
			foreach ( $languages as $language ) {
				if ( $language->active && $preference['tag'] === $this->normalize( $language->locale ) ) {
					return $language->code;
				}
			}
			$base = explode( '-', $preference['tag'], 2 )[0];
			foreach ( $languages as $language ) {
				if ( $language->active && $base === $language->code ) {
					return $language->code;
				}
			}
		}

		return null;
	}

	private function normalize( string $tag ): string {
		return strtolower( str_replace( '_', '-', trim( $tag ) ) );
	}
}
