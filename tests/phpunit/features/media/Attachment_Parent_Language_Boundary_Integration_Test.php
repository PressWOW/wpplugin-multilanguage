<?php
/**
 * Attachment parent language-boundary integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

/** Verifies every core attachment write keeps the parent in the attachment language. */
final class Attachment_Parent_Language_Boundary_Integration_Test extends PWMLANG_Query_Test_Case {

	public function test_core_parent_writes_accept_same_language_and_map_translations(): void {
		$this->set_language_settings( array( 'post', 'attachment' ), array() );
		$parents    = $this->post_group();
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $attachment, 'de' );

		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $parents['de'],
			)
		);
		self::assertSame( $parents['de'], get_post( $attachment )->post_parent );

		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $parents['en'],
			)
		);
		self::assertSame( $parents['de'], get_post( $attachment )->post_parent );
	}

	public function test_core_parent_write_clears_a_wrong_language_parent_without_translation(): void {
		$this->set_language_settings( array( 'post', 'attachment' ), array() );
		$english    = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $attachment, 'de' );

		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $english,
			)
		);

		self::assertSame( 0, get_post( $attachment )->post_parent );
	}

	public function test_core_parent_write_clears_a_trashed_translation_target(): void {
		$this->set_language_settings( array( 'post', 'attachment' ), array() );
		$parents    = $this->post_group();
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $attachment, 'de' );
		wp_trash_post( $parents['de'] );

		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $parents['en'],
			)
		);

		self::assertSame( 0, get_post( $attachment )->post_parent );
	}

	public function test_rest_parent_write_maps_to_the_attachment_language(): void {
		$this->set_language_settings( array( 'post', 'attachment' ), array() );
		$parents    = $this->post_group();
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $attachment, 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $attachment );
		$request->set_param( 'post', $parents['en'] );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( $parents['de'], get_post( $attachment )->post_parent );
	}

	public function test_core_parent_write_retains_core_behavior_when_attachments_are_not_linked(): void {
		$this->set_language_settings( array( 'post' ), array() );
		$english    = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $attachment, 'de' );

		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $english,
			)
		);

		self::assertSame( $english, get_post( $attachment )->post_parent );
	}

	/** @return array{en:int,de:int} */
	private function post_group(): array {
		global $wpdb;

		$english = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$german  = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$group_id = '12345678-1234-4123-8123-123456789abd';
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
}
