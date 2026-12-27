<?php
/**
 * Linked hierarchical post-parent integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

/** Verifies the core write boundary keeps each linked page tree language-safe. */
final class Post_Parent_Language_Integration_Test extends PWMLANG_Query_Test_Case {

	public function test_native_quick_edit_marks_parent_options_and_rows_with_their_languages(): void {
		$this->set_language_settings( array( 'page' ), array() );
		$english_parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$german_parent  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $english_parent, 'en' );
		$this->set_post_language( $german_parent, 'de' );
		set_current_screen( 'edit-page' );

		$args = apply_filters(
			'quick_edit_dropdown_pages_args',
			array(
				'post_type' => 'page',
				'selected'  => 0,
			),
			false
		);
		self::assertInstanceOf( \PressWOW\MultiLanguage\Admin\Post_Parent_Dropdown_Walker::class, $args['walker'] ?? null );

		$pages = new WP_Query(
			array(
				'post_type'              => 'page',
				'post__in'               => array( $english_parent, $german_parent ),
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'suppress_filters'       => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$html  = $args['walker']->walk( $pages->posts, 0, $args, 0 );
		self::assertStringContainsString( 'data-pwmlang-language="en"', $html );
		self::assertStringContainsString( 'data-pwmlang-language="de"', $html );
		self::assertContains( 'pwmlang-language-de', get_post_class( '', $german_parent ) );

		$bulk_args = apply_filters( 'quick_edit_dropdown_pages_args', array( 'post_type' => 'page' ), true );
		self::assertArrayNotHasKey( 'walker', $bulk_args );
	}

	public function test_core_updates_remove_cross_language_parents_and_preserve_derived_posts(): void {
		$this->set_language_settings( array( 'page' ), array() );
		$english_parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$german_parent  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$english_child  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $english_parent, 'en' );
		$this->set_post_language( $german_parent, 'de' );
		$this->set_post_language( $english_child, 'en' );

		self::assertSame(
			$english_child,
			wp_update_post(
				array(
					'ID'          => $english_child,
					'post_parent' => $english_parent,
				),
				true
			)
		);
		self::assertSame( $english_parent, get_post( $english_child )->post_parent );

		wp_update_post(
			array(
				'ID'          => $english_child,
				'post_parent' => $german_parent,
			)
		);
		self::assertSame( 0, get_post( $english_child )->post_parent );

		$revision_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $english_child,
				'post_name'   => $english_child . '-revision-v1',
			)
		);
		$autosave_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $english_child,
				'post_name'   => $english_child . '-autosave-v1',
			)
		);
		self::assertSame( $english_child, get_post( $revision_id )->post_parent );
		self::assertSame( $english_child, get_post( $autosave_id )->post_parent );
		self::assertSame( 'en', $this->post_language( $revision_id ) );
		self::assertSame( 'en', $this->post_language( $autosave_id ) );
	}

	public function test_existing_page_with_unknown_stored_language_does_not_use_the_default_for_validation(): void {
		global $wpdb;

		$this->set_language_settings( array( 'page' ), array() );
		$english_parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$unknown_child  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $english_parent, 'en' );
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $unknown_child ) );
		clean_post_cache( $unknown_child );

		wp_update_post(
			array(
				'ID'          => $unknown_child,
				'post_parent' => $english_parent,
			)
		);

		self::assertSame( 0, get_post( $unknown_child )->post_parent );
	}

	private function post_language( int $post_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
		);
	}
}
