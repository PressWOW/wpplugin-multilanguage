<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

final class Flag_Registry {

	private const IDENTIFIERS = array( 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'zh' );

	private string $base_url;

	public function __construct( ?string $base_url = null ) {
		$this->base_url = rtrim( $base_url ?? ( defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '' ), '/' ) . '/';
	}

	/** @return array<int, string> */
	public function identifiers(): array {
		return self::IDENTIFIERS;
	}

	public function supports( string $identifier ): bool {
		return in_array( $identifier, self::IDENTIFIERS, true );
	}

	public function path( string $identifier ): string {
		return $this->supports( $identifier ) ? $this->base_url . 'assets/flags/' . $identifier . '.svg' : '';
	}
}
