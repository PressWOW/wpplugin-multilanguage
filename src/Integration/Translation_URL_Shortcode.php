<?php
/**
 * Translation URL shortcode token emitter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Contracts\Hookable;

/**
 * Emits a translation URL token for later frontend resolution.
 */
final class Translation_URL_Shortcode implements Hookable {

	public function register_hooks(): void {
		add_shortcode( 'translation-url', array( $this, 'render' ) );
	}

	/**
	 * Convert shortcode attributes into a normalized translation URL token.
	 *
	 * @param array<string|int,mixed>|string $attributes Shortcode attributes.
	 */
	public function render( array|string $attributes ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$language   = isset( $attributes['lang'] )
		? (string) $attributes['lang']
		: (string) ( $attributes[0] ?? '' );
		$language   = sanitize_key( $language );

		return '' === $language ? '' : '//translation-url-' . $language;
	}
}
