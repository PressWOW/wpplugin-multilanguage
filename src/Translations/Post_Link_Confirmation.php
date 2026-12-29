<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

/** Issues opaque tokens bound to one locked translation state. */
final class Post_Link_Confirmation {

	private const TRANSIENT_PREFIX = 'pwmlang_link_confirm_';
	private const LIFETIME         = 300;

	/** @param array<int,string> $effects */
	public function issue( int $source_id, int $target_id, string $language, array $effects, string $fingerprint ): string {
		$token = bin2hex( random_bytes( 32 ) );
		set_transient(
			self::TRANSIENT_PREFIX . hash( 'sha256', $token ),
			array(
				'source_id'   => $source_id,
				'target_id'   => $target_id,
				'language'    => $language,
				'effects'     => array_values( $effects ),
				'fingerprint' => $fingerprint,
			),
			self::LIFETIME
		);
		return $token;
	}

	/** @param array<int,string> $effects */
	public function verifies( string $token, int $source_id, int $target_id, string $language, array $effects, string $fingerprint ): bool {
		if ( 64 !== strlen( $token ) || ! ctype_xdigit( $token ) || strtolower( $token ) !== $token ) {
			return false;
		}
		$stored = get_transient( self::TRANSIENT_PREFIX . hash( 'sha256', $token ) );
		return is_array( $stored ) && (int) ( $stored['source_id'] ?? 0 ) === $source_id && (int) ( $stored['target_id'] ?? 0 ) === $target_id && hash_equals( $language, (string) ( $stored['language'] ?? '' ) ) && array_values( $effects ) === ( $stored['effects'] ?? null ) && hash_equals( $fingerprint, (string) ( $stored['fingerprint'] ?? '' ) );
	}
}
