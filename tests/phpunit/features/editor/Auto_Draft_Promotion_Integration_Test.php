<?php
/**
 * Gutenberg auto-draft promotion integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Editor\Auto_Draft_Promotion;

final class Auto_Draft_Promotion_Integration_Test extends WP_UnitTestCase {

	private Auto_Draft_Promotion $promotion;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_linked_post_types( array( 'post' ) );
		$this->promotion = new Auto_Draft_Promotion(
			Test_Service_Factory::modes(),
			static fn(): bool => true
		);
		$this->promotion->register_hooks();
	}

	public function tear_down(): void {
		remove_filter( 'wp_insert_post_empty_content', array( $this->promotion, 'allow_pristine_promotion' ), 10 );
		parent::tear_down();
	}

	public function test_rest_update_promotes_a_linked_auto_draft_without_persisting_the_placeholder_title(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_title'  => 'Auto Draft',
			)
		);

		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_status'  => 'draft',
				'post_title'   => '',
				'post_content' => '',
				'post_excerpt' => '',
			),
			true
		);

		self::assertSame( $post_id, $result );
		self::assertSame( 'draft', get_post_status( $post_id ) );
		self::assertSame( '', get_post( $post_id )->post_title );
	}

	public function test_empty_post_gate_remains_for_posts_outside_the_exact_promotion(): void {
		$this->set_linked_post_types( array() );
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'auto-draft',
				'post_title'  => 'Auto Draft',
			)
		);

		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_status'  => 'draft',
				'post_title'   => '',
				'post_content' => '',
				'post_excerpt' => '',
			),
			true
		);

		self::assertWPError( $result );
		self::assertSame( 'empty_content', $result->get_error_code() );
		self::assertSame( 'auto-draft', get_post_status( $post_id ) );
	}

	/** @param array<int, string> $post_types */
	private function set_linked_post_types( array $post_types ): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array_fill_keys( $post_types, 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
	}
}
