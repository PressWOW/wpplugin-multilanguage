<?php
/**
 * Cross-section multilingual settings validation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use DomainException;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;

/** Owns invariants shared by language and content-mode settings sections. */
final class Multilingual_Settings_Validator {

	/** @param array<string, mixed> $settings Complete settings candidate. */
	public function validate( array $settings ): void {
		if ( ! $this->has_multilingual_type( $settings ) ) {
			return;
		}

		$default = (string) ( $settings['default_language'] ?? '' );
		if (
			'' === $default
			|| empty( $settings['languages'][ $default ]['active'] )
			|| ( new Language_Mutation_View( $settings ) )->is_deleting( $default )
		) {
			throw new DomainException( 'An active default language is required before multilingual content types can be enabled.' );
		}
	}

	/** @param array<string, mixed> $settings Settings. */
	private function has_multilingual_type( array $settings ): bool {
		foreach ( array( 'post_type_modes', 'taxonomy_modes' ) as $section ) {
			$modes = $settings[ $section ] ?? array();
			if ( ! is_array( $modes ) ) {
				continue;
			}
			foreach ( $modes as $mode ) {
				if ( in_array( $mode, array( 'linked', 'integrated' ), true ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
