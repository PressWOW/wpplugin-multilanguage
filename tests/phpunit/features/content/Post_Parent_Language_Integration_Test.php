<?php
/**
 * Linked hierarchical post-parent integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Post_Parent_Dropdown_Walker;
use PressWOW\MultiLanguage\Modes\Content_Mode;

final class Post_Parent_Language_Integration_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'en', 'de' ), 'en', array( 'page' => Content_Mode::LINKED ) );
	}

	public function test_native_quick_edit_marks_parent_options_and_rows_with_their_languages(): void {
		$english_parent = $this->page( 'en' );
		$german_parent  = $this->page( 'de' );
		set_current_screen( 'edit-page' );
		try {
			$args = apply_filters(
				'quick_edit_dropdown_pages_args',
				array(
					'post_type' => 'page',
					'selected'  => 0,
				),
				false
			);
			self::assertInstanceOf( Post_Parent_Dropdown_Walker::class, $args['walker'] ?? null );
			$html = $args['walker']->walk( array( get_post( $english_parent ), get_post( $german_parent ) ), 0, $args, 0 );
			self::assertStringContainsString( 'data-pwmlang-language="en"', $html );
			self::assertStringContainsString( 'data-pwmlang-language="de"', $html );
			self::assertContains( 'pwmlang-language-de', get_post_class( '', $german_parent ) );
			self::assertArrayNotHasKey( 'walker', apply_filters( 'quick_edit_dropdown_pages_args', array( 'post_type' => 'page' ), true ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_core_updates_enforce_parent_language_and_preserve_derived_posts(): void {
		$english_parent = $this->page( 'en' );
		$german_parent  = $this->page( 'de' );
		$english_child  = $this->page( 'en' );
		$unknown_child  = $this->page( null );

		self::assertSame( $english_child, $this->set_parent( $english_child, $english_parent ) );
		self::assertSame( $english_parent, get_post( $english_child )->post_parent );

		$this->set_parent( $english_child, $german_parent );
		$this->set_parent( $unknown_child, $english_parent );
		self::assertSame( array( 0, 0 ), array( get_post( $english_child )->post_parent, get_post( $unknown_child )->post_parent ) );

		foreach ( array( 'revision', 'autosave' ) as $kind ) {
			$derived_id = self::factory()->post->create(
				array(
					'post_type'   => 'revision',
					'post_parent' => $english_child,
					'post_name'   => "{$english_child}-{$kind}-v1",
				)
			);
			self::assertSame( array( $english_child, 'en' ), array( get_post( $derived_id )->post_parent, $this->post_language( $derived_id ) ) );
		}
	}

	private function page( ?string $language ): int {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $page_id, $language );
		return $page_id;
	}

	private function set_parent( int $post_id, int $parent_id ): int|WP_Error {
		return wp_update_post(
			array(
				'ID'          => $post_id,
				'post_parent' => $parent_id,
			),
			true
		);
	}

	private function post_language( int $post_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
	}
}
