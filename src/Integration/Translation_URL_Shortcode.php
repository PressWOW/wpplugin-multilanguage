<?php
/**
 * Translation URL shortcode token emitter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Contracts\Hookable;

final class Translation_URL_Shortcode implements Hookable {

	public function register_hooks(): void {
		add_shortcode( 'translation-url', array( $this, 'render' ) );
	}

	/** @param array<string|int, mixed>|string $attributes */
	public function render( array|string $attributes ): string {
		$language = is_array( $attributes ) ? sanitize_key( (string) ( $attributes['lang'] ?? $attributes[0] ?? '' ) ) : '';

		return '' === $language ? '' : '//translation-url-' . $language;
	}
}
