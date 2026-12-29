<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use WP_Error;

final class Mutation_Error_Normalizer {

	private const FROZEN_CODES = array( 'pwmlang_invalid_language', 'pwmlang_forbidden', 'pwmlang_translation_exists', 'pwmlang_group_conflict', 'pwmlang_invalid_assignment', 'pwmlang_language_remapping_pending', 'pwmlang_job_locked', 'pwmlang_job_failed' );

	public function normalize( WP_Error $error ): WP_Error {
		$raw_data = $error->get_error_data();
		$data     = is_array( $raw_data ) ? $raw_data : array();
		$status   = (int) ( $data['status'] ?? 400 );
		$code     = (string) $error->get_error_code();
		$message  = $error->get_error_message();

		if ( 'pwmlang_language_remapping_pending' === $code ) {
			return new WP_Error( $code, $message, array( 'status' => $status ) + array_intersect_key( $data, array_flip( array( 'current_language', 'remapping_pending' ) ) ) );
		}

		[ $normalized, $http_status ] = match ( true ) {
			in_array( $code, self::FROZEN_CODES, true ) => array( $code, $status ),
			in_array( $code, array( 'pwmlang_language_conflict', 'pwmlang_term_language_conflict' ), true ) => array( 'pwmlang_group_conflict', 409 ),
			'pwmlang_language_change_failed' === $code => array( 'pwmlang_invalid_assignment', $status ),
			str_contains( $code, 'invalid_language' ) || str_contains( $code, 'invalid_target_language' ) => array( 'pwmlang_invalid_language', $status ),
			'pwmlang_term_replacement_confirmation_required' === $code => array( 'pwmlang_translation_exists', 409 ),
			403 === $status || 404 === $status => array( 'pwmlang_forbidden', $status ),
			str_contains( $code, 'conflict' ) => array( 'pwmlang_group_conflict', 409 ),
			default => array( 'pwmlang_invalid_assignment', $status ),
		};

		return new WP_Error( $normalized, $message, array( 'status' => $http_status ) );
	}
}
