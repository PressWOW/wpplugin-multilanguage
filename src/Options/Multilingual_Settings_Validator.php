<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use DomainException;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;

final class Multilingual_Settings_Validator {

	/** @param array<string, mixed> $settings Complete settings candidate. */
	public function validate( array $settings ): void {
		$has_multilingual = false;
		foreach ( array( 'post_type_modes', 'taxonomy_modes' ) as $section ) {
			$modes = $settings[ $section ] ?? null;
			if ( is_array( $modes ) && ( in_array( 'linked', $modes, true ) || in_array( 'integrated', $modes, true ) ) ) {
				$has_multilingual = true;
				break;
			}
		}
		if ( ! $has_multilingual ) {
			return;
		}
		$default = (string) ( $settings['default_language'] ?? '' );
		if ( '' === $default || empty( $settings['languages'][ $default ]['active'] ) || ( new Language_Mutation_View( $settings ) )->is_deleting( $default ) ) {
			throw new DomainException( 'An active default language is required before multilingual content types can be enabled.' );
		}
	}
}
