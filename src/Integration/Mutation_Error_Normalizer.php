<?php
/**
 * Stable public errors for content mutation failures.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use WP_Error;

final class Mutation_Error_Normalizer {

	private const FROZEN_CODES = array(
		'pwmlang_invalid_language',
		'pwmlang_forbidden',
		'pwmlang_translation_exists',
		'pwmlang_group_conflict',
		'pwmlang_invalid_assignment',
		'pwmlang_language_remapping_pending',
		'pwmlang_job_locked',
		'pwmlang_job_failed',
	);

	public function normalize( WP_Error $error ): WP_Error {
		$status = (int) ( $error->get_error_data()['status'] ?? 400 );
		$code   = $error->get_error_code();
		if ( in_array( $code, self::FROZEN_CODES, true ) ) {
			return $this->error( $code, $error->get_error_message(), $status );
		}
		if ( in_array( $code, array( 'pwmlang_language_conflict', 'pwmlang_term_language_conflict' ), true ) ) {
			return $this->error( 'pwmlang_group_conflict', $error->get_error_message(), 409 );
		}
		if ( 'pwmlang_language_change_failed' === $code ) {
			return $this->error( 'pwmlang_invalid_assignment', $error->get_error_message(), $status );
		}
		if ( str_contains( $code, 'invalid_language' ) || str_contains( $code, 'invalid_target_language' ) ) {
			return $this->error( 'pwmlang_invalid_language', $error->get_error_message(), $status );
		}
		if ( 'pwmlang_term_replacement_confirmation_required' === $code ) {
			return $this->error( 'pwmlang_translation_exists', $error->get_error_message(), 409 );
		}
		if ( 403 === $status || 404 === $status ) {
			return $this->error( 'pwmlang_forbidden', $error->get_error_message(), $status );
		}
		if ( str_contains( $code, 'conflict' ) ) {
			return $this->error( 'pwmlang_group_conflict', $error->get_error_message(), 409 );
		}

		return $this->error( 'pwmlang_invalid_assignment', $error->get_error_message(), $status );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
