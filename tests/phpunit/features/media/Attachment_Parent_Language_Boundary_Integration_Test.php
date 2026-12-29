<?php
declare( strict_types=1 );

final class Attachment_Parent_Language_Boundary_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	/**
	 * @dataProvider provide_parent_write_cases
	 * @param array<int, string> $write_keys
	 */
	public function test_attachment_parent_writes_obey_language_boundary( bool $linked, bool $grouped, bool $trash_de, array $write_keys, string $expected_key, bool $via_rest ): void {
		$this->seed_languages( array( 'en', 'de' ), 'en', $linked ? array_combine( array( 'post', 'attachment' ), array( 'linked', 'linked' ) ) : array( 'post' => 'linked' ) );
		$parents = array( 'en' => self::factory()->post->create( array( 'post_type' => 'post' ) ) );
		if ( $grouped ) {
			$parents['de'] = self::factory()->post->create( array( 'post_type' => 'post' ) );
			$this->seed_post_group( $parents );
			if ( $trash_de ) {
				wp_trash_post( $parents['de'] );
			}
		} else {
			$this->set_post_language( $parents['en'], 'en' );
		}

		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $attachment, 'de' );
		$expected = 'zero' === $expected_key ? 0 : $parents[ $expected_key ];

		foreach ( $write_keys as $key ) {
			if ( $via_rest ) {
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
				self::assertSame( 200, $this->rest_json( 'POST', '/wp/v2/media/' . $attachment, array( 'post' => $parents[ $key ] ) )->get_status() );
			} else {
				wp_update_post( array_combine( array( 'ID', 'post_parent' ), array( $attachment, $parents[ $key ] ) ) );
			}
			self::assertSame( $expected, get_post( $attachment )->post_parent );
		}
	}

	/** @return array<string, array{0: bool, 1: bool, 2: bool, 3: array<int, string>, 4: string, 5: bool}> */
	public static function provide_parent_write_cases(): array {
		return array(
			'core_same_language_and_mapped_translation' => array( true, true, false, array( 'de', 'en' ), 'de', false ),
			'core_wrong_language_without_translation'   => array( true, false, false, array( 'en' ), 'zero', false ),
			'core_trashed_translation_target'           => array( true, true, true, array( 'en' ), 'zero', false ),
			'rest_mapped_translation'                   => array( true, true, false, array( 'en' ), 'de', true ),
			'core_unlinked_retains_core_behavior'       => array( false, false, false, array( 'en' ), 'en', false ),
		);
	}
}
