<?php
declare( strict_types=1 );

final class Featured_Image_Language_Boundary_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	/** @dataProvider provide_direct_thumbnail_write_cases */
	public function test_direct_thumbnail_meta_write_language_boundary( bool $linked, bool $grouped, bool $trash_en, bool $expect_written, string $expected_key ): void {
		$this->seed_languages( array( 'en', 'de' ), 'en', $linked ? array_combine( array( 'post', 'attachment' ), array( 'linked', 'linked' ) ) : array( 'post' => 'linked' ) );
		$post        = $this->create_typed_post( 'post', 'en' );
		$attachments = $grouped ? $this->attachment_group() : array( 'de' => $this->create_typed_post( 'attachment', 'de' ) );
		if ( $trash_en ) {
			wp_trash_post( $attachments['en'] );
		}
		$result = update_post_meta( $post, '_thumbnail_id', $attachments['de'] );
		self::assertSame( $expect_written, false !== $result );
		$stored = get_post_meta( $post, '_thumbnail_id', true );
		self::assertSame( '' === $expected_key ? '' : $attachments[ $expected_key ], '' === $expected_key ? $stored : (int) $stored );
	}

	/** @return array<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: string}> */
	public static function provide_direct_thumbnail_write_cases(): array {
		return array(
			'maps_to_post_language'       => array( true, true, false, true, 'en' ),
			'rejects_trashed_mapped'      => array( true, true, true, false, '' ),
			'rejects_unmapped_attachment' => array( true, false, false, false, '' ),
			'retains_core_when_unlinked'  => array( false, false, false, true, 'de' ),
		);
	}

	/** @dataProvider provide_mid_update_cases */
	public function test_update_metadata_by_mid_maps_to_the_post_language( string $initial_key, string $new_key ): void {
		$this->seed_languages( array( 'en', 'de' ), 'en', array_combine( array( 'post', 'attachment' ), array( 'linked', 'linked' ) ) );
		$post        = $this->create_typed_post( 'post', 'en' );
		$attachments = $this->attachment_group();
		$meta_id     = add_post_meta( $post, $initial_key, $attachments['en'], true );
		self::assertIsInt( $meta_id );
		self::assertTrue( '' === $new_key ? update_metadata_by_mid( 'post', $meta_id, $attachments['de'] ) : update_metadata_by_mid( 'post', $meta_id, $attachments['de'], $new_key ) );
		if ( '' !== $new_key ) {
			self::assertSame( '', get_post_meta( $post, $initial_key, true ) );
		}
		self::assertSame( $attachments['en'], (int) get_post_meta( $post, '_thumbnail_id', true ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function provide_mid_update_cases(): array {
		return array(
			'same_key'    => array( '_thumbnail_id', '' ),
			'renamed_key' => array( '_temporary_thumbnail', '_thumbnail_id' ),
		);
	}

	private function create_typed_post( string $post_type, string $language ): int {
		$id = self::factory()->post->create( array( 'post_type' => $post_type ) );
		$this->set_post_language( $id, $language );
		return $id;
	}

	/** @return array{en: int, de: int} */
	private function attachment_group(): array {
		$group = array_combine( array( 'en', 'de' ), array( self::factory()->post->create( array( 'post_type' => 'attachment' ) ), self::factory()->post->create( array( 'post_type' => 'attachment' ) ) ) );
		$this->seed_post_group( $group );
		return $group;
	}
}
