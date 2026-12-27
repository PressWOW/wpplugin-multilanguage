<?php
/**
 * Pure parser for integrated language-tagged values.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

final class Language_Tag_Parser {

	/**
	 * Resolve a tagged value for one language.
	 *
	 * @param string            $value            Raw tagged value.
	 * @param string            $current_language Current language code.
	 * @param string            $default_language Default language code.
	 * @param array<int,string> $language_order   Configured language codes in fallback order.
	 * @return string
	 */
	public function resolve(
		string $value,
		string $current_language,
		string $default_language,
		array $language_order
	): string {
		$configured = array();

		foreach ( $language_order as $language ) {
			if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$configured[ $language ] = true;
			}
		}

		$match_count = preg_match_all(
			'/\\[(\\/?)([A-Za-z]{2})\\]/',
			$value,
			$matches,
			PREG_OFFSET_CAPTURE
		);

		if ( false === $match_count || 0 === $match_count ) {
			return $value;
		}

		/** @var array<int,array{language:?string,content:string}> $parts */
		$parts         = array();
		$available     = array();
		$cursor        = 0;
		$open_language = null;
		$content_start = 0;

		for ( $index = 0; $index < $match_count; ++$index ) {
			$token          = $matches[0][ $index ][0];
			$token_offset   = $matches[0][ $index ][1];
			$is_closing     = '/' === $matches[1][ $index ][0];
			$token_language = $matches[2][ $index ][0];

			if ( ! isset( $configured[ $token_language ] ) ) {
				continue;
			}

			if ( ! $is_closing ) {
				if ( null !== $open_language ) {
					return $value;
				}

				$parts[]       = array(
					'language' => null,
					'content'  => substr( $value, $cursor, $token_offset - $cursor ),
				);
				$open_language = $token_language;
				$content_start = $token_offset + strlen( $token );
				continue;
			}

			if ( $open_language !== $token_language ) {
				return $value;
			}

			$parts[] = array(
				'language' => $open_language,
				'content'  => substr( $value, $content_start, $token_offset - $content_start ),
			);

			$available[ $open_language ] = true;
			$open_language               = null;
			$cursor                      = $token_offset + strlen( $token );
		}

		if ( null !== $open_language ) {
			return $value;
		}

		$parts[] = array(
			'language' => null,
			'content'  => substr( $value, $cursor ),
		);

		$selected_language = $this->select_language(
			$current_language,
			$default_language,
			$language_order,
			$available
		);

		if ( null === $selected_language ) {
			return $value;
		}

		$resolved = '';

		foreach ( $parts as $part ) {
			if ( null === $part['language'] || $selected_language === $part['language'] ) {
				$resolved .= $part['content'];
			}
		}

		return $resolved;
	}

	/**
	 * Choose the first available language according to the resolution order.
	 *
	 * @param string             $current_language Current language code.
	 * @param string             $default_language Default language code.
	 * @param array<int,string>  $language_order   Configured language codes in fallback order.
	 * @param array<string,bool> $available        Languages with at least one paired segment.
	 * @return string|null
	 */
	private function select_language(
		string $current_language,
		string $default_language,
		array $language_order,
		array $available
	): ?string {
		foreach ( array_merge( array( $current_language, $default_language ), $language_order ) as $language ) {
			if ( isset( $available[ $language ] ) ) {
				return $language;
			}
		}

		return null;
	}
}
