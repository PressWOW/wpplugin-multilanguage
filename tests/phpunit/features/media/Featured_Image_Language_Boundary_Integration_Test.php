<?php
/**
 * Featured-image language-boundary integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Schema;

/** Covers direct metadata writes outside the block editor and REST API. */
final class Featured_Image_Language_Boundary_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$this->configure_modes( true );
	}

	public function tear_down(): void {
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_direct_thumbnail_meta_write_maps_to_the_post_language(): void {
		$post        = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachments = $this->attachment_group();
		$this->set_language( $post, 'en' );

		$result = update_post_meta( $post, '_thumbnail_id', $attachments['de'] );

		self::assertNotFalse( $result );
		self::assertSame( $attachments['en'], (int) get_post_meta( $post, '_thumbnail_id', true ) );
	}

	public function test_update_metadata_by_mid_maps_to_the_post_language(): void {
		$post        = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachments = $this->attachment_group();
		$this->set_language( $post, 'en' );
		$meta_id = add_post_meta( $post, '_thumbnail_id', $attachments['en'], true );

		self::assertIsInt( $meta_id );
		self::assertTrue( update_metadata_by_mid( 'post', $meta_id, $attachments['de'] ) );
		self::assertSame( $attachments['en'], (int) get_post_meta( $post, '_thumbnail_id', true ) );
	}

	public function test_update_metadata_by_mid_maps_value_while_renaming_the_meta_key(): void {
		$post        = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachments = $this->attachment_group();
		$this->set_language( $post, 'en' );
		$meta_id = add_post_meta( $post, '_temporary_thumbnail', $attachments['en'], true );

		self::assertIsInt( $meta_id );
		self::assertTrue( update_metadata_by_mid( 'post', $meta_id, $attachments['de'], '_thumbnail_id' ) );
		self::assertSame( '', get_post_meta( $post, '_temporary_thumbnail', true ) );
		self::assertSame( $attachments['en'], (int) get_post_meta( $post, '_thumbnail_id', true ) );
	}

	public function test_direct_thumbnail_meta_write_rejects_a_trashed_mapped_attachment(): void {
		$post        = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachments = $this->attachment_group();
		$this->set_language( $post, 'en' );
		wp_trash_post( $attachments['en'] );

		self::assertFalse( update_post_meta( $post, '_thumbnail_id', $attachments['de'] ) );
		self::assertSame( '', get_post_meta( $post, '_thumbnail_id', true ) );
	}

	public function test_direct_thumbnail_meta_write_rejects_an_unmapped_attachment(): void {
		$post       = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_language( $post, 'en' );
		$this->set_language( $attachment, 'de' );

		self::assertFalse( update_post_meta( $post, '_thumbnail_id', $attachment ) );
		self::assertSame( '', get_post_meta( $post, '_thumbnail_id', true ) );
	}

	public function test_direct_thumbnail_meta_write_retains_core_behavior_when_attachments_are_not_linked(): void {
		$this->configure_modes( false );
		$post       = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_language( $post, 'en' );
		$this->set_language( $attachment, 'de' );

		self::assertNotFalse( update_post_meta( $post, '_thumbnail_id', $attachment ) );
		self::assertSame( $attachment, (int) get_post_meta( $post, '_thumbnail_id', true ) );
	}

	/** @return array{en:int,de:int} */
	private function attachment_group(): array {
		global $wpdb;

		$english = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$german  = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_language( $english, 'en' );
		$this->set_language( $german, 'de' );
		$group_id = '12345678-1234-4123-8123-123456789abc';
		$table    = $wpdb->prefix . 'pwmlang_post_translations';
		foreach ( array(
			'en' => $english,
			'de' => $german,
		) as $language => $post_id ) {
			$wpdb->insert(
				$table,
				array(
					'group_id'   => $group_id,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				),
				array( '%s', '%d', '%s', '%s' )
			);
		}
		wp_cache_flush_group( 'pwmlang_database' );
		( new Cache_Versions() )->bump( 'posts' );

		return array(
			'en' => $english,
			'de' => $german,
		);
	}

	private function configure_modes( bool $linked_attachments ): void {
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language_record( 'en', 0 ),
					'de' => $this->language_record( 'de', 1 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => $linked_attachments
					? array(
						'post'       => 'linked',
						'attachment' => 'linked',
					)
					: array( 'post' => 'linked' ),
				'taxonomy_modes'   => array(),
			),
			false
		);
		wp_cache_flush();
	}

	/** @return array<string, mixed> */
	private function language_record( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'en' === $code ? 'en_US' : 'de_DE',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	private function set_language( int $post_id, string $language ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}
}
