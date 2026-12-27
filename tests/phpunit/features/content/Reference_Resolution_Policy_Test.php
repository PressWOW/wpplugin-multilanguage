<?php
/**
 * Shared cross-language reference resolution tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Languages\Language_Mutation;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Covers the pairwise kind, operation, member-state, and alias-state contract. */
final class Reference_Resolution_Policy_Test extends WP_UnitTestCase {

	/**
	 * @dataProvider resolution_cases
	 */
	public function test_pairwise_reference_resolution_contract(
		Reference_Kind $kind,
		Reference_Failure_Mode $failure_mode,
		Reference_Candidate $requested,
		?Reference_Candidate $mapped,
		Reference_Outcome $expected,
		int $expected_id
	): void {
		$policy = new Reference_Resolution_Policy(
			static fn( string $code ): string => 'it' === $code ? 'de' : $code,
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en', 'it' ), true )
		);

		$result = $policy->resolve( $kind, 'de', $requested, $mapped, $failure_mode );

		self::assertSame( $expected, $result->outcome() );
		self::assertSame( $expected_id, $result->object_id() );
	}

	/** @return array<string,array{Reference_Kind,Reference_Failure_Mode,Reference_Candidate,Reference_Candidate|null,Reference_Outcome,int}> */
	public function resolution_cases(): array {
		return array(
			'page parent accepts canonical member'         => array( Reference_Kind::POST_PARENT, Reference_Failure_Mode::CLEAR, new Reference_Candidate( 11, 'de', true ), null, Reference_Outcome::ACCEPTED, 11 ),
			'term parent accepts staged alias'             => array( Reference_Kind::TERM_PARENT, Reference_Failure_Mode::REJECT, new Reference_Candidate( 12, 'it', true ), null, Reference_Outcome::ACCEPTED, 12 ),
			'attachment parent maps canonical member'      => array( Reference_Kind::ATTACHMENT_PARENT, Reference_Failure_Mode::CLEAR, new Reference_Candidate( 13, 'en', true ), new Reference_Candidate( 14, 'de', true ), Reference_Outcome::MAPPED, 14 ),
			'featured image rejects trashed mapped member' => array( Reference_Kind::FEATURED_IMAGE, Reference_Failure_Mode::REJECT, new Reference_Candidate( 15, 'en', true ), new Reference_Candidate( 16, 'de', false ), Reference_Outcome::REJECTED, 0 ),
			'taxonomy relationship rejects unavailable member' => array( Reference_Kind::TAXONOMY_RELATIONSHIP, Reference_Failure_Mode::REJECT, new Reference_Candidate( 17, 'de', false ), null, Reference_Outcome::REJECTED, 0 ),
			'page parent clears missing mapping'           => array( Reference_Kind::POST_PARENT, Reference_Failure_Mode::CLEAR, new Reference_Candidate( 18, 'en', true ), null, Reference_Outcome::CLEARED, 0 ),
			'attachment parent maps staged alias member'   => array( Reference_Kind::ATTACHMENT_PARENT, Reference_Failure_Mode::CLEAR, new Reference_Candidate( 19, 'en', true ), new Reference_Candidate( 20, 'it', true ), Reference_Outcome::MAPPED, 20 ),
		);
	}

	public function test_missing_or_trashed_targets_are_reported_as_unavailable(): void {
		$policy = new Reference_Resolution_Policy(
			static fn( string $code ): string => $code,
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en' ), true )
		);

		$missing = $policy->resolve(
			Reference_Kind::FEATURED_IMAGE,
			'de',
			new Reference_Candidate( 21, 'en', true ),
			null,
			Reference_Failure_Mode::REJECT
		);
		$trashed = $policy->resolve(
			Reference_Kind::ATTACHMENT_PARENT,
			'de',
			new Reference_Candidate( 22, 'en', true ),
			new Reference_Candidate( 23, 'de', false ),
			Reference_Failure_Mode::CLEAR
		);

		self::assertTrue( $missing->unavailable() );
		self::assertTrue( $trashed->unavailable() );
	}

	public function test_unknown_language_codes_fail_closed_even_when_they_match(): void {
		$policy = new Reference_Resolution_Policy(
			static fn( string $code ): string => $code,
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en' ), true )
		);

		$result = $policy->resolve(
			Reference_Kind::FEATURED_IMAGE,
			'zz',
			new Reference_Candidate( 24, 'zz', true ),
			null,
			Reference_Failure_Mode::REJECT
		);

		self::assertSame( Reference_Outcome::REJECTED, $result->outcome() );
		self::assertSame( 0, $result->object_id() );
	}

	public function test_default_policy_accepts_a_real_staged_storage_alias(): void {
		$original = get_option( Settings_Repository::OPTION, null );
		try {
			update_option(
				Settings_Repository::OPTION,
				array(
					'languages'          => array( 'de' => array( 'active' => true ) ),
					'language_mutations' => array( 'de' => Language_Mutation::code_change( 'it' )->to_array() ),
				),
				false
			);
			$policy = new Reference_Resolution_Policy();

			$result = $policy->resolve(
				Reference_Kind::TERM_PARENT,
				'de',
				new Reference_Candidate( 25, 'it', true ),
				null,
				Reference_Failure_Mode::REJECT
			);

			self::assertSame( Reference_Outcome::ACCEPTED, $result->outcome() );
			self::assertSame( 25, $result->object_id() );
		} finally {
			if ( null === $original ) {
				delete_option( Settings_Repository::OPTION );
			} else {
				update_option( Settings_Repository::OPTION, $original, false );
			}
			wp_cache_flush();
		}
	}
}
