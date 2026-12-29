<?php
/**
 * Mutation error normalization contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Integration\Mutation_Error_Normalizer;
use WP_Error;

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-stubs.php';

final class Mutation_Error_Normalizer_Test extends TestCase {
	/** @dataProvider error_cases */
	public function test_internal_mutation_errors_normalize_to_frozen_public_codes_and_statuses( string $internal, int $input_status, string $expected_code, int $expected_status ): void {
		$normalized = ( new Mutation_Error_Normalizer() )->normalize( new WP_Error( $internal, 'Stable helper error', array( 'status' => $input_status ) ) );

		self::assertSame(
			array( $expected_code, 'Stable helper error', $expected_status ),
			array( $normalized->get_error_code(), $normalized->get_error_message(), $normalized->get_error_data()['status'] )
		);
	}

	/** @return array<string, array{string, int, string, int}> */
	public function error_cases(): array {
		return array(
			'invalid language'            => array( 'pwmlang_invalid_language', 418, 'pwmlang_invalid_language', 418 ),
			'invalid target language'     => array( 'pwmlang_invalid_target_language', 418, 'pwmlang_invalid_language', 418 ),
			'forbidden'                   => array( 'pwmlang_forbidden', 418, 'pwmlang_forbidden', 418 ),
			'status 403 maps forbidden'   => array( 'pwmlang_unknown', 403, 'pwmlang_forbidden', 403 ),
			'status 404 maps forbidden'   => array( 'pwmlang_unknown', 404, 'pwmlang_forbidden', 404 ),
			'translation exists'          => array( 'pwmlang_translation_exists', 418, 'pwmlang_translation_exists', 418 ),
			'term replacement confirm'    => array( 'pwmlang_term_replacement_confirmation_required', 418, 'pwmlang_translation_exists', 409 ),
			'group conflict'              => array( 'pwmlang_group_conflict', 418, 'pwmlang_group_conflict', 418 ),
			'language conflict'           => array( 'pwmlang_language_conflict', 418, 'pwmlang_group_conflict', 409 ),
			'term language conflict'      => array( 'pwmlang_term_language_conflict', 418, 'pwmlang_group_conflict', 409 ),
			'invalid assignment'          => array( 'pwmlang_invalid_assignment', 418, 'pwmlang_invalid_assignment', 418 ),
			'remapping pending'           => array( 'pwmlang_language_remapping_pending', 409, 'pwmlang_language_remapping_pending', 409 ),
			'language change failed'      => array( 'pwmlang_language_change_failed', 500, 'pwmlang_invalid_assignment', 500 ),
			'term language in use'        => array( 'pwmlang_term_language_in_use', 418, 'pwmlang_invalid_assignment', 418 ),
			'term language change failed' => array( 'pwmlang_term_language_change_failed', 418, 'pwmlang_invalid_assignment', 418 ),
			'source language missing'     => array( 'pwmlang_source_language_missing', 418, 'pwmlang_invalid_assignment', 418 ),
			'job locked'                  => array( 'pwmlang_job_locked', 418, 'pwmlang_job_locked', 418 ),
			'job failed'                  => array( 'pwmlang_job_failed', 418, 'pwmlang_job_failed', 418 ),
			'unclassified failure'        => array( 'pwmlang_unclassified_mutation_failure', 418, 'pwmlang_invalid_assignment', 418 ),
		);
	}
}
