<?php
/**
 * Gutenberg auto-draft promotion integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Editor\Auto_Draft_Promotion;
use PressWOW\MultiLanguage\Modes\Content_Mode;

final class Auto_Draft_Promotion_Integration_Test extends Integration_Test_Case {

	private Auto_Draft_Promotion $promotion;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->seed_languages( array( 'en' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		$this->promotion = new Auto_Draft_Promotion( Test_Service_Factory::modes(), static fn(): bool => true );
		$this->promotion->register_hooks();
	}

	public function tear_down(): void {
		remove_filter( 'wp_insert_post_empty_content', array( $this->promotion, 'allow_pristine_promotion' ), 10 );
		parent::tear_down();
	}

	public function test_rest_update_promotes_a_linked_auto_draft_without_persisting_the_placeholder_title(): void {
		[ $post_id, $result ] = $this->promote_auto_draft();
		self::assertSame( $post_id, $result );
		self::assertSame( 'draft', get_post_status( $post_id ) );
		self::assertSame( '', get_post( $post_id )->post_title );
	}

	/**
	 * @dataProvider non_linked_modes
	 */
	public function test_empty_post_gate_remains_for_off_and_integrated_modes( ?Content_Mode $mode ): void {
		$this->seed_languages( array( 'en' ), 'en', null === $mode ? array() : array( 'post' => $mode ) );
		[ $post_id, $result ] = $this->promote_auto_draft();
		self::assertWPError( $result );
		self::assertSame( 'empty_content', $result->get_error_code() );
		self::assertSame( 'auto-draft', get_post_status( $post_id ) );
	}

	/** @return array<string, array{?Content_Mode}> */
	public function non_linked_modes(): array {
		return array(
			'off mode'        => array( null ),
			'integrated mode' => array( Content_Mode::INTEGRATED ),
		);
	}

	/** @return array{int, int|WP_Error} */
	private function promote_auto_draft(): array {
		$post_id = self::factory()->post->create( array_combine( array( 'post_status', 'post_title' ), array( 'auto-draft', 'Auto Draft' ) ) );
		$result  = wp_update_post( array_combine( array( 'ID', 'post_status', 'post_title', 'post_content', 'post_excerpt' ), array( $post_id, 'draft', '', '', '' ) ), true );
		return array( $post_id, $result );
	}
}
