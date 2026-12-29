<?php
/**
 * Accept-Language parsing.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Languages\Language;

/** Selects an active language without treating wildcards as consent. */
final class Browser_Language_Parser {

	/** @param array<int|string, Language> $languages Active languages. */
	public function match( string $header, array $languages ): ?string {
		$preferences = array();
		foreach ( explode( ',', $header ) as $position => $part ) {
			$pieces  = array_map( 'trim', explode( ';', $part ) );
			$tag     = strtolower( str_replace( '_', '-', trim( (string) array_shift( $pieces ) ) ) );
			$quality = 1.0;
			$valid   = '' !== $tag && '*' !== $tag;
			$seen_q  = false;
			foreach ( $valid ? $pieces : array() as $param ) {
				if ( ! $seen_q && 1 === preg_match( '/^q\\s*=\\s*(0(?:\\.\\d{0,3})?|1(?:\\.0{0,3})?)$/i', $param, $m ) ) {
					$seen_q  = true;
					$quality = (float) $m[1];
					continue;
				}
				$valid = false;
				break;
			}
			if ( $valid && 0.0 < $quality ) {
				$preferences[] = array( $tag, $quality, $position );
			}
		}
		usort( $preferences, static fn( array $a, array $b ): int => 0 !== ( $b[1] <=> $a[1] ) ? ( $b[1] <=> $a[1] ) : ( $a[2] <=> $b[2] ) );
		$by_locale = array();
		$by_code   = array();
		foreach ( $languages as $lang ) {
			if ( $lang->active ) {
				$by_locale[ strtolower( str_replace( '_', '-', trim( $lang->locale ) ) ) ] ??= $lang->code;
				$by_code[ $lang->code ] ??= $lang->code;
			}
		}
		foreach ( $preferences as $pref ) {
			$matched = $by_locale[ $pref[0] ] ?? $by_code[ explode( '-', $pref[0], 2 )[0] ] ?? null;
			if ( null !== $matched ) {
				return $matched;
			}
		}
		return null;
	}
}
