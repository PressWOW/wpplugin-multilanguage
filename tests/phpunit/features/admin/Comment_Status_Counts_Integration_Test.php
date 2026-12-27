<?php
/**
 * Language-aware comment status count integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Comment_Status_Counts;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

final class Comment_Status_Counts_Integration_Test extends PWMLANG_Query_Test_Case {

	private Content_Mode_Registry $modes;

	private Comment_Status_Counts $counts;

	public function set_up(): void {
		parent::set_up();
		remove_all_actions( 'pre_get_comments' );
		remove_all_filters( 'comments_clauses' );
		$this->modes = Test_Service_Factory::modes();
		$context     = $this->query_context( new Language_Context( 'de', false, 'admin' ) );
		( new Comment_Query_Filter( $context, new Query_Guard(), $GLOBALS['wpdb'], $this->modes ) )->register_hooks();
		$this->counts = new Comment_Status_Counts( $this->modes, $context );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments' );
	}

	public function tear_down(): void {
		unregister_post_type( 'briefing' );
		parent::tear_down();
	}

	public function test_selected_language_filters_linked_comments_and_keeps_off_type_comments_global(): void {
		$english = $this->post( 'post', 'en' );
		$german  = $this->post( 'post', 'de' );
		register_post_type( 'briefing', array( 'show_ui' => true ) );
		$unlinked = $this->post( 'briefing', null );

		$this->comment( $english, '1', 'en' );
		$this->comment( $english, '1', 'en' );
		$this->comment( $german, '1', 'de' );
		$this->comment( $german, '0', 'de' );
		$this->comment( $unlinked, '1', null );

		$filtered = $this->counts->filter( array(), 0 );

		self::assertInstanceOf( stdClass::class, $filtered );
		self::assertSame( 2, $filtered->approved );
		self::assertSame( 1, $filtered->moderated );
		self::assertSame( 3, $filtered->all );
		self::assertSame( 3, $filtered->total_comments );
	}

	public function test_all_languages_preserves_the_core_count_path(): void {
		$this->counts = new Comment_Status_Counts(
			$this->modes,
			$this->query_context( new Language_Context( null, true, 'admin' ) )
		);

		self::assertSame( array(), $this->counts->filter( array(), 0 ) );
	}

	public function test_post_specific_counts_preserve_the_core_count_path(): void {
		self::assertSame( array(), $this->counts->filter( array(), 42 ) );
	}

	public function test_no_linked_post_types_preserve_the_core_count_path(): void {
		$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );

		self::assertSame( array(), $this->counts->filter( array(), 0 ) );
	}

	public function test_other_screens_preserve_the_core_count_path(): void {
		set_current_screen( 'dashboard' );

		self::assertSame( array(), $this->counts->filter( array(), 0 ) );
	}

	public function test_users_without_moderate_comments_capability_preserve_the_core_count_path(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		self::assertSame( array(), $this->counts->filter( array(), 0 ) );
	}

	public function test_existing_filtered_counts_are_not_replaced(): void {
		$existing = (object) array( 'approved' => 17 );

		self::assertSame( $existing, $this->counts->filter( $existing, 0 ) );
	}

	private function post( string $post_type, ?string $language ): int {
		$post_id = self::factory()->post->create( array( 'post_type' => $post_type ) );
		$this->set_post_language( $post_id, $language );

		return $post_id;
	}

	private function comment( int $post_id, string $status, ?string $language ): int {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => $status,
			)
		);
		$this->set_comment_language( $comment_id, $language );

		return $comment_id;
	}
}
