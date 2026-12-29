<?php
/**
 * Translation member state projection tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;

final class Translation_Member_State_Test extends TestCase {
	/** @dataProvider states */
	public function test_it_derives_one_explicit_state( bool $exists, bool $trashed, bool $editable, bool $viewable, string $expected ): void {
		self::assertSame( $expected, Translation_Member_State::project( $exists, $trashed, $editable, $viewable ) );
	}

	/** @return array<string, array{bool, bool, bool, bool, string}> */
	public function states(): array {
		return array(
			'missing object wins' => array( false, false, true, true, 'stale_missing_object' ),
			'trash wins'          => array( true, true, true, true, 'trashed' ),
			'editable active'     => array( true, false, true, false, 'active_editable' ),
			'viewable active'     => array( true, false, false, true, 'active_viewable' ),
			'occupied hidden'     => array( true, false, false, false, 'occupied_hidden' ),
		);
	}

	public function test_only_active_editable_members_allow_mutation(): void {
		self::assertTrue( Translation_Member_State::allows_mutation( 'active_editable' ) );
		foreach ( array( 'active_viewable', 'occupied_hidden', 'trashed', 'stale_missing_object' ) as $state ) {
			self::assertFalse( Translation_Member_State::allows_mutation( $state ), $state );
		}
	}
}
