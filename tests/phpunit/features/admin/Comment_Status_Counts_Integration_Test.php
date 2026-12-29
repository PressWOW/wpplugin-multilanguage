<?php
/**
 * Language-aware comment status count integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Comment_Status_Counts;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;
use PressWOW\MultiLanguage\Query\Language_Query_Context;

final class Comment_Status_Counts_Integration_Test extends Integration_Test_Case {

	private Content_Mode_Registry $modes;
	private Comment_Status_Counts $counts;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'en', 'de' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		remove_all_actions( 'pre_get_comments' );
		remove_all_filters( 'comments_clauses' );
		$this->modes = Test_Service_Factory::modes();
		$context     = $this->query_context( new Language_Context( 'de', false, 'admin' ) );
		( new Comment_Query_Filter( $context, new Query_Guard(), Test_Service_Factory::database(), $this->modes ) )->register_hooks();
		$this->counts = new Comment_Status_Counts( $this->modes, $context );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments' );
	}

	public function tear_down(): void {
		unregister_post_type( 'briefing' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_selected_language_filters_linked_comments_and_keeps_off_type_comments_global(): void {
		global $wpdb;
		register_post_type( 'briefing', array( 'show_ui' => true ) );
		$english  = $this->post( 'post', 'en' );
		$german   = $this->post( 'post', 'de' );
		$unlinked = $this->post( 'briefing', null );
		foreach ( array( array( $english, '1', 'en' ), array( $english, '1', 'en' ), array( $german, '1', 'de' ), array( $german, '0', 'de' ), array( $unlinked, '1', null ) ) as [ $post_id, $status, $lang ] ) {
			$comment_id = self::factory()->comment->create( array_combine( array( 'comment_post_ID', 'comment_approved' ), array( $post_id, $status ) ) );
			$wpdb->update( $wpdb->comments, array( 'language' => $lang ), array( 'comment_ID' => $comment_id ) );
			clean_comment_cache( $comment_id );
		}

		$filtered = $this->counts->filter( array(), 0 );
		self::assertInstanceOf( stdClass::class, $filtered );
		self::assertSame( array( 2, 1, 3, 3 ), array( $filtered->approved, $filtered->moderated, $filtered->all, $filtered->total_comments ) );
	}

	/** @dataProvider bypass_scenarios */
	public function test_bypass_conditions_preserve_the_core_count_path( string $scenario ): void {
		$existing = 'existing_counts' === $scenario ? (object) array( 'approved' => 17 ) : array();
		$post_id  = 'post_specific' === $scenario ? 42 : 0;
		if ( 'all_languages' === $scenario ) {
			$this->counts = new Comment_Status_Counts( $this->modes, $this->query_context( new Language_Context( null, true, 'admin' ) ) );
		} elseif ( 'no_linked_types' === $scenario ) {
			$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		} elseif ( 'other_screen' === $scenario ) {
			set_current_screen( 'dashboard' );
		} elseif ( 'no_capability' === $scenario ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		}
		self::assertSame( $existing, $this->counts->filter( $existing, $post_id ) );
	}

	/** @return array<int, array{string}> */
	public function bypass_scenarios(): array {
		return array_map( static fn( string $scenario ): array => array( $scenario ), array( 'all_languages', 'post_specific', 'no_linked_types', 'other_screen', 'no_capability', 'existing_counts' ) );
	}

	private function query_context( Language_Context $initial ): Language_Query_Context {
		$languages = Test_Service_Factory::languages();
		return new Language_Query_Context( $languages->catalog, $languages->availability, new Context_Resolver( static fn( string $code ): bool => null !== $languages->catalog->get( $code ), static fn(): string => $languages->catalog->default()?->code ?? '', new Query_Guard() ), new Scoped_Context( $initial ) );
	}

	private function post( string $post_type, ?string $language ): int {
		global $wpdb;
		$post_id = self::factory()->post->create( array( 'post_type' => $post_type ) );
		if ( null === $language ) {
			$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
		} else {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}
}
