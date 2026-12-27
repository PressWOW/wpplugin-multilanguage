<?php
/**
 * Integrated shared-comment integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;

/**
 * Verifies integrated posts expose one language-neutral comment thread.
 */
final class Integrated_Comment_Integration_Test extends PWMLANG_Query_Test_Case {

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'pwml_integrated',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_post_type(
			'pwml_off',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		$settings                    = get_option( 'pwmlang_settings', array() );
		$settings['post_type_modes'] = array(
			'post'            => 'linked',
			'pwml_integrated' => 'integrated',
		);
		update_option( 'pwmlang_settings', $settings, false );
		wp_cache_flush();
	}

	public function tear_down(): void {
		unregister_post_type( 'pwml_integrated' );
		unregister_post_type( 'pwml_off' );
		parent::tear_down();
	}

	public function test_integrated_comment_lifecycle_keeps_language_null_after_insert_and_move(): void {
		global $wpdb;

		$integrated = $this->post( 'pwml_integrated', 'de' );
		$linked     = $this->post( 'post', 'de' );
		$comment    = self::factory()->comment->create( array( 'comment_post_ID' => $integrated ) );
		$lifecycle  = new Comment_Language_Lifecycle( $wpdb, Test_Service_Factory::modes(), new Language_Mutation_Barrier( $wpdb ) );

		self::assertNull( $this->comment_language( $comment ) );

		$wpdb->update(
			$wpdb->comments,
			array(
				'comment_post_ID' => $linked,
				'language'        => null,
			),
			array( 'comment_ID' => $comment )
		);
		self::assertTrue( $lifecycle->repair_comment( $comment ) );
		self::assertSame( 'de', $this->comment_language( $comment ) );

		$wpdb->update(
			$wpdb->comments,
			array(
				'comment_post_ID' => $integrated,
				'language'        => 'de',
			),
			array( 'comment_ID' => $comment )
		);
		self::assertTrue( $lifecycle->repair_comment( $comment ) );
		self::assertNull( $this->comment_language( $comment ) );
	}

	public function test_exact_integrated_thread_is_shared_across_active_languages(): void {
		$integrated = $this->post( 'pwml_integrated', null );
		$comment    = self::factory()->comment->create( array( 'comment_post_ID' => $integrated ) );

		foreach ( array( 'en', 'de' ) as $language ) {
			self::assertSame(
				array( $comment ),
				get_comments(
					array(
						'post_id'  => $integrated,
						'language' => $language,
						'fields'   => 'ids',
					)
				)
			);
		}
	}

	public function test_global_mixed_queries_include_integrated_and_off_comments_once_while_linked_stays_isolated(): void {
		$linked_en          = $this->post( 'post', 'en' );
		$linked_de          = $this->post( 'post', 'de' );
		$integrated         = $this->post( 'pwml_integrated', null );
		$off                = $this->post( 'pwml_off', 'de' );
		$linked_en_comment  = $this->comment( $linked_en, 'en' );
		$linked_de_comment  = $this->comment( $linked_de, 'de' );
		$integrated_comment = $this->comment( $integrated, 'de' );
		$off_comment        = $this->comment( $off, null );

		$english = get_comments(
			array(
				'language' => 'en',
				'fields'   => 'ids',
				'orderby'  => 'comment_ID',
				'order'    => 'ASC',
			)
		);
		self::assertSameSets( array( $linked_en_comment, $integrated_comment, $off_comment ), $english );
		self::assertNotContains( $linked_de_comment, $english );
		self::assertSame( count( $english ), count( array_unique( $english ) ) );

		$german = get_comments(
			array(
				'language' => 'de',
				'fields'   => 'ids',
				'orderby'  => 'comment_ID',
				'order'    => 'ASC',
			)
		);
		self::assertSameSets( array( $linked_de_comment, $integrated_comment, $off_comment ), $german );
		self::assertNotContains( $linked_en_comment, $german );

		$english_cached = get_comments(
			array(
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertContains( $linked_en_comment, $english_cached );
		self::assertNotContains( $linked_de_comment, $english_cached );

		$settings                                       = get_option( 'pwmlang_settings', array() );
		$settings['post_type_modes']['pwml_integrated'] = 'linked';
		update_option( 'pwmlang_settings', $settings, false );
		$after_mode_change = get_comments(
			array(
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertNotContains( $integrated_comment, $after_mode_change );
	}

	public function test_global_comment_query_adds_one_primary_key_post_join_only_when_required(): void {
		global $wpdb;

		$integrated = $this->post( 'pwml_integrated', null );
		$this->comment( $integrated, null );
		$global = new WP_Comment_Query();
		$global->query(
			array(
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertStringContainsString( 'pwmlang_comment_posts', $global->request );
		self::assertSame( 1, substr_count( $global->request, 'LEFT JOIN' ) );

		$exact = new WP_Comment_Query();
		$exact->query(
			array(
				'post_id'  => $integrated,
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertStringNotContainsString( 'pwmlang_comment_posts', $exact->request );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Inspect the exact query generated by WP_Comment_Query.
		$plan      = $wpdb->get_results( 'EXPLAIN ' . $global->request, ARRAY_A );
		$post_step = current(
			array_filter(
				$plan,
				static fn( array $step ): bool => 'pwmlang_comment_posts' === ( $step['table'] ?? '' )
			)
		);
		self::assertIsArray( $post_step );
		self::assertSame( 'eq_ref', $post_step['type'] );
		self::assertSame( 'PRIMARY', $post_step['key'] );
	}

	public function test_existing_core_post_join_returns_mixed_comments_once_without_an_extra_join(): void {
		$linked             = $this->post( 'post', 'en' );
		$integrated         = $this->post( 'pwml_integrated', null );
		$linked_comment     = $this->comment( $linked, 'en' );
		$integrated_comment = $this->comment( $integrated, 'de' );
		$query              = new WP_Comment_Query();
		$ids                = $query->query(
			array(
				'post_type' => array( 'post', 'pwml_integrated' ),
				'language'  => 'en',
				'fields'    => 'ids',
			)
		);

		self::assertSameSets( array( $linked_comment, $integrated_comment ), $ids );
		self::assertSame( count( $ids ), count( array_unique( $ids ) ) );
		self::assertStringNotContainsString( 'pwmlang_comment_posts', $query->request );
		self::assertSame( 1, substr_count( $query->request, 'JOIN wp_posts ON' ) );
	}

	public function test_global_search_and_singular_comment_feeds_apply_mode_aware_visibility(): void {
		$linked_en     = $this->post( 'post', 'en', 'Needle linked English' );
		$linked_de     = $this->post( 'post', 'de', 'Needle linked German' );
		$integrated    = $this->post( 'pwml_integrated', null, 'Needle integrated' );
		$linked_en_id  = $this->comment( $linked_en, 'en' );
		$linked_de_id  = $this->comment( $linked_de, 'de' );
		$integrated_id = $this->comment( $integrated, null );

		$global     = new WP_Query(
			array(
				'feed'         => 'comments-rss2',
				'withcomments' => 1,
				'language'     => 'en',
			)
		);
		$global_ids = array_map( 'intval', wp_list_pluck( $global->comments, 'comment_ID' ) );
		self::assertContains( $linked_en_id, $global_ids );
		self::assertContains( $integrated_id, $global_ids );
		self::assertNotContains( $linked_de_id, $global_ids );

		$search     = new WP_Query(
			array(
				'feed'         => 'comments-rss2',
				'withcomments' => 1,
				'language'     => 'de',
				's'            => 'Needle',
			)
		);
		$search_ids = array_map( 'intval', wp_list_pluck( $search->comments, 'comment_ID' ) );
		self::assertContains( $linked_de_id, $search_ids );
		self::assertContains( $integrated_id, $search_ids );
		self::assertNotContains( $linked_en_id, $search_ids );

		foreach ( array( 'en', 'de' ) as $language ) {
			$singular = new WP_Query(
				array(
					'p'            => $integrated,
					'post_type'    => 'pwml_integrated',
					'feed'         => 'comments-rss2',
					'withcomments' => 1,
					'language'     => $language,
				)
			);
			self::assertContains(
				$integrated_id,
				array_map( 'intval', wp_list_pluck( $singular->comments, 'comment_ID' ) )
			);
		}
	}

	private function post( string $post_type, ?string $language, string $title = 'Comment post' ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$this->set_post_language( $post_id, $language );

		return $post_id;
	}

	private function comment( int $post_id, ?string $language ): int {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->set_comment_language( $comment_id, $language );

		return $comment_id;
	}

	private function comment_language( int $comment_id ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id )
		);

		return is_string( $value ) ? $value : null;
	}
}
