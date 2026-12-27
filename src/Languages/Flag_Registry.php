<?php
/**
 * Bundled language flags.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

/**
 * Restricts flags to audited local SVG assets.
 */
final class Flag_Registry {

	private const IDENTIFIERS = array( 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'zh' );

	private string $base_url;

	/**
	 * Constructor.
	 */
	public function __construct( ?string $base_url = null ) {
		$default        = defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '';
		$this->base_url = rtrim( $base_url ?? $default, '/' ) . '/';
	}

	/**
	 * Return approved flag identifiers in stable order.
	 *
	 * @return array<int, string>
	 */
	public function identifiers(): array {
		return self::IDENTIFIERS;
	}

	/**
	 * Whether an identifier has a bundled asset.
	 */
	public function supports( string $identifier ): bool {
		return in_array( $identifier, self::IDENTIFIERS, true );
	}

	/**
	 * Return a bundled asset URL or an empty string.
	 */
	public function path( string $identifier ): string {
		if ( ! $this->supports( $identifier ) ) {
			return '';
		}

		return $this->base_url . 'assets/flags/' . $identifier . '.svg';
	}
}
