<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

final class Language_Tag_Parser {

	/** @param array<int, string> $language_order Configured language codes in fallback order. */
	public function resolve( string $value, string $current_language, string $default_language, array $language_order ): string {
		if ( ! str_contains( $value, '[/' ) ) {
			return $value;
		}
		$configured = array_fill_keys( array_filter( $language_order, static fn( string $lang ): bool => 1 === preg_match( '/^[a-z]{2}$/D', $lang ) ), true );
		if ( array() === $configured ) {
			return $value;
		}
		$match_count = preg_match_all( '/\[(\/?)([A-Za-z]{2})\]/', $value, $matches, PREG_OFFSET_CAPTURE );
		if ( ! $match_count ) {
			return $value;
		}

		/** @var array<int, array{?string, string}> $parts */
		$parts         = array();
		$available     = array();
		$cursor        = 0;
		$open_language = null;
		$content_start = 0;

		for ( $i = 0; $i < $match_count; ++$i ) {
			$token_language = $matches[2][ $i ][0];
			if ( ! isset( $configured[ $token_language ] ) ) {
				continue;
			}
			$token_offset = $matches[0][ $i ][1];
			$token_length = strlen( $matches[0][ $i ][0] );
			if ( '/' !== $matches[1][ $i ][0] ) {
				if ( null !== $open_language ) {
					return $value;
				}
				$parts[]       = array( null, substr( $value, $cursor, $token_offset - $cursor ) );
				$open_language = $token_language;
				$content_start = $token_offset + $token_length;
				continue;
			}
			if ( $open_language !== $token_language ) {
				return $value;
			}
			$parts[]                     = array( $open_language, substr( $value, $content_start, $token_offset - $content_start ) );
			$available[ $open_language ] = true;
			$open_language               = null;
			$cursor                      = $token_offset + $token_length;
		}

		if ( null !== $open_language ) {
			return $value;
		}
		$parts[]  = array( null, substr( $value, $cursor ) );
		$selected = array_find( array( $current_language, $default_language, ...$language_order ), static fn( string $lang ): bool => isset( $available[ $lang ] ) );
		if ( null === $selected ) {
			return $value;
		}
		$resolved = '';
		foreach ( $parts as $part ) {
			if ( null === $part[0] || $selected === $part[0] ) {
				$resolved .= $part[1];
			}
		}
		return $resolved;
	}
}
