<?php
/**
 * Settings input normalization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

/**
 * Keeps browser-submitted settings inside registered allowlists.
 */
final class Settings_Validator {

	/**
	 * @param array<string, mixed> $input     Submitted selections.
	 * @param array<string, array{copy: bool, link: bool}> $available Available capabilities.
	 * @return array{copy: array<int, string>, link: array<int, string>}
	 */
	public function field_selections( array $input, array $available ): array {
		$result = array(
			'copy' => array(),
			'link' => array(),
		);
		foreach ( array_keys( $result ) as $mode ) {
			$selected = isset( $input[ $mode ] ) && is_array( $input[ $mode ] ) ? $input[ $mode ] : array();
			foreach ( array_values( array_unique( array_map( 'sanitize_key', $selected ) ) ) as $key ) {
				if ( isset( $available[ $key ] ) && true === $available[ $key ][ $mode ] ) {
					$result[ $mode ][] = $key;
				}
			}
		}

		return $result;
	}

	/**
	 * @param mixed $input Submitted identifiers.
	 * @param array<int, string> $allowed Registered identifiers.
	 * @return array<int, string>
	 */
	public function identifiers( mixed $input, array $allowed ): array {
		$values = is_array( $input ) ? array_map( 'sanitize_key', $input ) : array();
		$values = array_values( array_unique( array_intersect( $values, $allowed ) ) );
		sort( $values );

		return $values;
	}

	/**
	 * @param array<string, mixed> $input Submitted language.
	 * @return array<string, mixed>
	 */
	public function language( array $input ): array {
		return array(
			'code'        => sanitize_key( (string) ( $input['code'] ?? '' ) ),
			'locale'      => sanitize_text_field( (string) ( $input['locale'] ?? '' ) ),
			'name'        => sanitize_text_field( (string) ( $input['name'] ?? '' ) ),
			'native_name' => sanitize_text_field( (string) ( $input['native_name'] ?? '' ) ),
			'direction'   => 'rtl' === ( $input['direction'] ?? '' ) ? 'rtl' : 'ltr',
			'position'    => absint( $input['position'] ?? 0 ),
			'active'      => ! empty( $input['active'] ),
			'flag'        => sanitize_key( (string) ( $input['flag'] ?? '' ) ),
		);
	}
}
