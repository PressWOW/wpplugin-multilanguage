<?php
/**
 * Stable REST errors shared by translation controllers.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Integration\Mutation_Error_Normalizer;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use Throwable;
use WP_Error;

/**
 * Creates stable errors and validates writable language records.
 */
final class Translation_REST_Errors {

	public function __construct(
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Mutation_Error_Normalizer $normalizer
	) {}

	/** @param array<string,mixed> $data */
	public function create( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) + $data );
	}

	public function normalize( WP_Error $error ): WP_Error {
		return $this->normalizer->normalize( $error );
	}

	public function require_language( string $language ): true|WP_Error {
		try {
			$record = $this->languages->get( $language );
		} catch ( Throwable ) {
			$record = null;
		}
		if ( null === $record || ! $record->active || ! $this->availability->accepts_content_writes( $language ) ) {
			return $this->create( 'pwmlang_invalid_language', __( 'The requested language is unavailable.', 'presswow-multilanguage' ), 400 );
		}

		return true;
	}
}
