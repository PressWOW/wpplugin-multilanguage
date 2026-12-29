<?php
/**
 * Shared cross-language reference resolution tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Reference_Resolution_Policy_Test extends TestCase {
	/** @dataProvider resolution_cases */
	public function test_pairwise_reference_resolution_contract( Reference_Kind $kind, string $target_lang, Reference_Failure_Mode $failure_mode, Reference_Candidate $requested, ?Reference_Candidate $mapped, Reference_Outcome $expected, int $expected_id, bool $expected_unavailable = false ): void {
		$policy = new Reference_Resolution_Policy(
			static fn( string $code ): string => 'it' === $code ? 'de' : $code,
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en', 'it' ), true )
		);
		$result = $policy->resolve( $kind, $target_lang, $requested, $mapped, $failure_mode );

		self::assertSame( array( $expected, $expected_id ), array( $result->outcome(), $result->object_id() ) );
		if ( $expected_unavailable ) {
			self::assertTrue( $result->unavailable() );
		}
	}

	/** @return array<string,array{Reference_Kind,string,Reference_Failure_Mode,Reference_Candidate,Reference_Candidate|null,Reference_Outcome,int,bool}> */
	public function resolution_cases(): array {
		return array(
			'page parent accepts canonical member'         => array( Reference_Kind::POST_PARENT, 'de', Reference_Failure_Mode::CLEAR, new Reference_Candidate( 11, 'de', true ), null, Reference_Outcome::ACCEPTED, 11, false ),
			'term parent accepts staged alias'             => array( Reference_Kind::TERM_PARENT, 'de', Reference_Failure_Mode::REJECT, new Reference_Candidate( 12, 'it', true ), null, Reference_Outcome::ACCEPTED, 12, false ),
			'attachment parent maps canonical member'      => array( Reference_Kind::ATTACHMENT_PARENT, 'de', Reference_Failure_Mode::CLEAR, new Reference_Candidate( 13, 'en', true ), new Reference_Candidate( 14, 'de', true ), Reference_Outcome::MAPPED, 14, false ),
			'featured image rejects trashed mapped member' => array( Reference_Kind::FEATURED_IMAGE, 'de', Reference_Failure_Mode::REJECT, new Reference_Candidate( 15, 'en', true ), new Reference_Candidate( 16, 'de', false ), Reference_Outcome::REJECTED, 0, true ),
			'taxonomy relationship rejects unavailable'    => array( Reference_Kind::TAXONOMY_RELATIONSHIP, 'de', Reference_Failure_Mode::REJECT, new Reference_Candidate( 17, 'de', false ), null, Reference_Outcome::REJECTED, 0, true ),
			'page parent clears missing mapping'           => array( Reference_Kind::POST_PARENT, 'de', Reference_Failure_Mode::CLEAR, new Reference_Candidate( 18, 'en', true ), null, Reference_Outcome::CLEARED, 0, true ),
			'attachment parent maps staged alias member'   => array( Reference_Kind::ATTACHMENT_PARENT, 'de', Reference_Failure_Mode::CLEAR, new Reference_Candidate( 19, 'en', true ), new Reference_Candidate( 20, 'it', true ), Reference_Outcome::MAPPED, 20, false ),
			'missing featured image is unavailable'        => array( Reference_Kind::FEATURED_IMAGE, 'de', Reference_Failure_Mode::REJECT, new Reference_Candidate( 21, 'en', true ), null, Reference_Outcome::REJECTED, 0, true ),
			'trashed attachment parent is unavailable'     => array( Reference_Kind::ATTACHMENT_PARENT, 'de', Reference_Failure_Mode::CLEAR, new Reference_Candidate( 22, 'en', true ), new Reference_Candidate( 23, 'de', false ), Reference_Outcome::CLEARED, 0, true ),
			'unknown language fails closed'                => array( Reference_Kind::FEATURED_IMAGE, 'zz', Reference_Failure_Mode::REJECT, new Reference_Candidate( 24, 'zz', true ), null, Reference_Outcome::REJECTED, 0, false ),
		);
	}

	public function test_unwired_policy_fails_closed_without_language_callbacks(): void {
		$result = ( new Reference_Resolution_Policy() )->resolve( Reference_Kind::TERM_PARENT, 'de', new Reference_Candidate( 25, 'de', true ), null, Reference_Failure_Mode::REJECT );

		self::assertSame( array( Reference_Outcome::REJECTED, 0 ), array( $result->outcome(), $result->object_id() ) );
	}

	public function test_language_availability_policy_accepts_a_real_staged_storage_alias(): void {
		\pwmlang_unit_with_settings(
			array_combine(
				array( 'languages', 'language_mutations' ),
				array( array( 'de' => array( 'active' => true ) ), array( 'de' => Language_Mutation::code_change( 'it' )->to_array() ) )
			),
			static function (): void {
				$availability = new Language_Availability( \pwmlang_unit_settings_repository() );
				$policy       = new Reference_Resolution_Policy( array( $availability, 'canonical_code' ), array( $availability, 'is_registered_storage_readable' ) );
				$result       = $policy->resolve( Reference_Kind::TERM_PARENT, 'de', new Reference_Candidate( 25, 'it', true ), null, Reference_Failure_Mode::REJECT );

				self::assertSame( array( Reference_Outcome::ACCEPTED, 25 ), array( $result->outcome(), $result->object_id() ) );
			}
		);
	}
}
