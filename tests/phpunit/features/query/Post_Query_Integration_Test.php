<?php
/**
 * Post language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

use PressWOW\MultiLanguage\Context\Language_Context;

/**
 * Verifies post query language isolation and cache-key inputs.
 */
final class Post_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function tear_down(): void {
		unregister_post_type( 'pwml_book' );
		unregister_taxonomy( 'pwml_genre' );
		parent::tear_down();
	}

	public function test_enabled_posts_are_filtered_and_disabled_types_remain_visible_in_mixed_queries(): void {
		$en_post = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$de_post = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $en_post, 'en' );
		$this->set_post_language( $de_post, 'de' );
		$this->set_post_language( $page, 'de' );

		$query = new WP_Query(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'language'       => 'en',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		self::assertSameSets( array( $en_post, $page ), $query->posts );
		self::assertSame( 'en', $query->get( '_pwmlang_language' ) );
	}

	public function test_a_crafted_sticky_post_include_cannot_bypass_the_selected_language(): void {
		$english_sticky = self::factory()->post->create();
		$german_sticky  = self::factory()->post->create();
		$this->set_post_language( $english_sticky, 'en' );
		$this->set_post_language( $german_sticky, 'de' );
		update_option( 'sticky_posts', array( $english_sticky, $german_sticky ) );

		$query = new WP_Query(
			array(
				'post_type'      => 'post',
				'post__in'       => (array) get_option( 'sticky_posts' ),
				'language'       => 'de',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		self::assertSame( array( $german_sticky ), $query->posts );
	}

	public function test_secondary_resolution_inherits_folder_and_nested_scoped_contexts(): void {
		$context = $this->query_context( new Language_Context( 'de', false, 'folder' ) );
		self::assertSame( 'de', $context->resolve( false, null, false, false )->code );
		self::assertSame( 'en', $context->resolve( true, 'en', false, false )->code );

		$context->scoped()->with_language(
			'en',
			static function () use ( $context ): void {
				$resolved = $context->resolve( false, null, false, false );
				self::assertSame( 'en', $resolved->code );
				self::assertSame( 'scoped', $resolved->source );
			}
		);
		self::assertSame( 'de', $context->resolve( false, null, false, false )->code );

		$admin = $this->query_context( new Language_Context( 'de', false, 'admin' ) );
		self::assertSame( 'de', $admin->resolve( false, null, false, true )->code );
	}

	public function test_enabled_attachments_and_mixed_media_queries_use_language_columns(): void {
		$this->set_language_settings( array( 'post', 'attachment' ) );
		$en_attachment = self::factory()->post->create( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
		$de_attachment = self::factory()->post->create( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
		$en_post       = self::factory()->post->create();
		$this->set_post_language( $en_attachment, 'en' );
		$this->set_post_language( $de_attachment, 'de' );
		$this->set_post_language( $en_post, 'en' );

		$query = new WP_Query(
			array(
				'post_type'      => array( 'post', 'attachment' ),
				'post_status'    => array( 'publish', 'inherit' ),
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en_attachment, $query->posts );
		self::assertContains( $en_post, $query->posts );
		self::assertNotContains( $de_attachment, $query->posts );
	}

	public function test_suppressed_and_privileged_all_queries_bypass_but_frontend_all_stays_filtered(): void {
		$en = self::factory()->post->create();
		$de = self::factory()->post->create();
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );

		$frontend = new WP_Query(
			array(
				'language'       => 'all',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en, $frontend->posts );
		self::assertNotContains( $de, $frontend->posts );

		$suppressed = new WP_Query(
			array(
				'language'         => 'de',
				'suppress_filters' => true,
				'fields'           => 'ids',
				'posts_per_page'   => -1,
			)
		);
		self::assertContains( $en, $suppressed->posts );
		self::assertContains( $de, $suppressed->posts );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit.php' );
		$admin = new WP_Query(
			array(
				'language'       => 'all',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en, $admin->posts );
		self::assertContains( $de, $admin->posts );
	}

	public function test_default_reads_include_null_only_while_the_type_is_backfilling(): void {
		$null = self::factory()->post->create();
		$this->set_post_language( $null, null );
		$this->start_backfill( 'post', 'post' );

		$during = new WP_Query(
			array(
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $null, $during->posts );

		$settings = get_option( 'pwmlang_settings' );
		unset( $settings['type_backfills']['post']['post'], $settings['type_generations']['post']['post'] );
		update_option( 'pwmlang_settings', $settings, false );
		$after = new WP_Query(
			array(
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertNotContains( $null, $after->posts );
	}

	public function test_inactive_archives_are_empty_but_an_exact_editable_object_is_available(): void {
		$post = self::factory()->post->create();
		$this->set_post_language( $post, 'fr' );

		$archive = new WP_Query(
			array(
				'language' => 'fr',
				'fields'   => 'ids',
			)
		);
		self::assertEmpty( $archive->posts );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$exact = new WP_Query(
			array(
				'p'        => $post,
				'language' => 'fr',
			)
		);
		self::assertSame( $post, $exact->post->ID );

		set_current_screen( 'edit.php' );
		$admin = new WP_Query(
			array(
				'language'       => 'fr',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $post, $admin->posts );
	}

	public function test_exact_inactive_post_include_uses_the_requested_objects_meta_capability(): void {
		$allowed = self::factory()->post->create();
		$denied  = self::factory()->post->create();
		$this->set_post_language( $allowed, 'fr' );
		$this->set_post_language( $denied, 'fr' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $denied, $user_id ): array {
			if ( 'edit_post' === $cap && $user_id === $mapped_user_id && (int) ( $args[0] ?? 0 ) === $denied ) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		try {
			$allowed_query = new WP_Query(
				array(
					'post__in'      => array( $allowed ),
					'language'      => 'fr',
					'fields'        => 'ids',
					'no_found_rows' => true,
				)
			);
			$denied_query  = new WP_Query(
				array(
					'post__in'      => array( $denied ),
					'language'      => 'fr',
					'fields'        => 'ids',
					'no_found_rows' => true,
				)
			);
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}

		self::assertSame( array( $allowed ), $allowed_query->posts );
		self::assertSame( array(), $denied_query->posts );
	}

	public function test_main_exact_id_resolution_defers_folder_mismatch_to_the_secure_router(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $post, 'de' );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $draft, 'de' );

		$old_main                = $GLOBALS['wp_the_query'] ?? null;
		$old_uri                 = $_SERVER['REQUEST_URI'] ?? '/';
		$_SERVER['REQUEST_URI']  = '/en/?p=' . $post;
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		try {
			$query->query(
				array(
					'p'        => $post,
					'language' => 'en',
				)
			);
			self::assertInstanceOf( WP_Post::class, $query->post );
			self::assertSame( $post, $query->post->ID );

			$query->query(
				array(
					'p'        => $draft,
					'language' => 'en',
				)
			);
			self::assertNull( $query->post );
		} finally {
			$GLOBALS['wp_the_query'] = $old_main;
			$_SERVER['REQUEST_URI']  = $old_uri;
		}
	}

	public function test_main_preview_uses_real_request_nonce_without_private_query_vars(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $draft, 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$nonce                 = wp_create_nonce( 'post_preview_' . $draft );
		$_GET['preview_id']    = (string) $draft;
		$_GET['preview_nonce'] = $nonce;

		$old_main                = $GLOBALS['wp_the_query'] ?? null;
		$old_uri                 = $_SERVER['REQUEST_URI'] ?? '/';
		$_SERVER['REQUEST_URI']  = '/en/?p=' . $draft . '&preview=true&preview_id=' . $draft . '&preview_nonce=' . $nonce;
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		try {
			$query->query(
				array(
					'p'        => $draft,
					'preview'  => 'true',
					'language' => 'en',
				)
			);
			self::assertFalse( array_key_exists( 'preview_id', $query->query_vars ) );
			self::assertFalse( array_key_exists( 'preview_nonce', $query->query_vars ) );
			self::assertInstanceOf( WP_Post::class, $query->post );
			self::assertSame( $draft, $query->post->ID );
		} finally {
			unset( $_GET['preview_id'], $_GET['preview_nonce'] );
			$GLOBALS['wp_the_query'] = $old_main;
			$_SERVER['REQUEST_URI']  = $old_uri;
		}
	}

	public function test_page_singulars_with_implicit_post_type_are_filtered_and_exact_inactive_pages_require_capability(): void {
		$this->set_language_settings( array( 'post', 'page' ) );
		$de = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'seite' ) );
		$fr = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'privee' ) );
		$this->set_post_language( $de, 'de' );
		$this->set_post_language( $fr, 'fr' );

		self::assertEmpty( ( new WP_Query( array( 'page_id' => $de, 'language' => 'en' ) ) )->posts );
		self::assertSame( $de, ( new WP_Query( array( 'page_id' => $de, 'language' => 'de' ) ) )->post->ID );
		self::assertEmpty( ( new WP_Query( array( 'pagename' => 'privee', 'language' => 'fr' ) ) )->posts );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( $fr, ( new WP_Query( array( 'page_id' => $fr, 'language' => 'fr' ) ) )->post->ID );
	}

	public function test_all_language_bypass_uses_the_queried_post_type_capability(): void {
		register_post_type(
			'pwml_book',
			array(
				'public'          => true,
				'show_in_rest'    => true,
				'capability_type' => array( 'book', 'books' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor' ),
			)
		);
		$this->set_language_settings( array( 'pwml_book' ) );
		$en = self::factory()->post->create( array( 'post_type' => 'pwml_book' ) );
		$de = self::factory()->post->create( array( 'post_type' => 'pwml_book' ) );
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		set_current_screen( 'edit.php' );

		$denied = new WP_Query(
			array(
				'post_type'      => 'pwml_book',
				'language'       => 'all',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en, $denied->posts );
		self::assertNotContains( $de, $denied->posts );

		$user = new WP_User( $user_id );
		$user->add_cap( 'edit_books' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
		try {
			$allowed = new WP_Query(
				array(
					'post_type'      => 'pwml_book',
					'language'       => 'all',
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			);
			self::assertContains( $en, $allowed->posts );
			self::assertContains( $de, $allowed->posts );
		} finally {
			$user->remove_cap( 'edit_books' );
		}
	}

	public function test_taxonomy_archives_and_searches_derive_late_mixed_post_types(): void {
		register_post_type(
			'pwml_book',
			array(
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		register_taxonomy( 'pwml_genre', array( 'post', 'pwml_book' ), array( 'public' => true ) );
		$this->set_language_settings( array( 'pwml_book' ) );
		$term    = self::factory()->term->create( array( 'taxonomy' => 'pwml_genre', 'slug' => 'fiction' ) );
		$en_book = self::factory()->post->create( array( 'post_type' => 'pwml_book', 'post_title' => 'Needle' ) );
		$de_book = self::factory()->post->create( array( 'post_type' => 'pwml_book', 'post_title' => 'Needle' ) );
		$de_post = self::factory()->post->create( array( 'post_title' => 'Needle' ) );
		$this->set_post_language( $en_book, 'en' );
		$this->set_post_language( $de_book, 'de' );
		$this->set_post_language( $de_post, 'de' );
		wp_set_object_terms( $en_book, $term, 'pwml_genre' );
		wp_set_object_terms( $de_book, $term, 'pwml_genre' );
		wp_set_object_terms( $de_post, $term, 'pwml_genre' );

		$archive = new WP_Query(
			array(
				'pwml_genre'    => 'fiction',
				'language'      => 'en',
				'fields'        => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en_book, $archive->posts );
		self::assertNotContains( $de_book, $archive->posts );
		self::assertContains( $de_post, $archive->posts );

		$search = new WP_Query(
			array(
				's'              => 'Needle',
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en_book, $search->posts );
		self::assertNotContains( $de_book, $search->posts );
		self::assertContains( $de_post, $search->posts );
	}

	public function test_cpt_query_var_all_requires_that_types_edit_capability(): void {
		register_post_type(
			'pwml_book',
			array(
				'public'          => true,
				'query_var'       => 'library_item',
				'capability_type' => array( 'book', 'books' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor' ),
			)
		);
		$this->set_language_settings( array( 'pwml_book' ) );
		$de = self::factory()->post->create(
			array(
				'post_type' => 'pwml_book',
				'post_name' => 'german-book',
			)
		);
		$this->set_post_language( $de, 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit.php' );

		$query = new WP_Query(
			array(
				'library_item' => 'german-book',
				'language'     => 'all',
			)
		);
		self::assertEmpty( $query->posts );
	}

	public function test_inactive_language_rejection_applies_only_to_enabled_post_types(): void {
		$enabled  = self::factory()->post->create();
		$disabled = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $enabled, 'fr' );
		$this->set_post_language( $disabled, 'fr' );

		$query = new WP_Query(
			array(
				'post_type'      => array( 'post', 'page' ),
				'language'       => 'fr',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertNotContains( $enabled, $query->posts );
		self::assertContains( $disabled, $query->posts );
	}

	public function test_search_feed_and_persistent_query_cache_are_language_isolated_and_invalidated(): void {
		$en = self::factory()->post->create( array( 'post_title' => 'Needle' ) );
		$de = self::factory()->post->create( array( 'post_title' => 'Needle' ) );
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );

		$search = new WP_Query(
			array(
				's'              => 'Needle',
				'language'       => 'de',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'cache_results'  => true,
			)
		);
		self::assertSame( array( $de ), $search->posts );
		self::assertStringContainsString( '.language', $search->request );

		$feed = new WP_Query(
			array(
				'feed'           => 'rss2',
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		self::assertContains( $en, $feed->posts );
		self::assertNotContains( $de, $feed->posts );
		self::assertNotSame( $search->request, $feed->request );

		$this->set_post_language( $en, 'de' );
		$after = new WP_Query(
			array(
				'language'       => 'en',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'cache_results'  => true,
			)
		);
		self::assertNotContains( $en, $after->posts );
	}

	public function test_hierarchical_slugs_share_a_parent_only_across_languages(): void {
		$this->set_language_settings( array( 'post', 'page' ) );
		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$en     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
				'post_name'   => 'child',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $en, 'en' );
		$de = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
				'post_status' => 'draft',
			)
		);
		$this->set_post_language( $de, 'de' );
		self::assertSame( 'child', wp_unique_post_slug( 'child', $de, 'publish', 'page', $parent ) );

		$en_second = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
				'post_status' => 'draft',
			)
		);
		$this->set_post_language( $en_second, 'en' );
		self::assertSame( 'child-2', wp_unique_post_slug( 'child', $en_second, 'publish', 'page', $parent ) );
	}

	public function test_duplicate_slugs_are_allowed_only_across_languages_and_attachment_rules_remain_global(): void {
		$en = self::factory()->post->create(
			array(
				'post_name'   => 'shared',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $en, 'en' );

		$de = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $de, 'de' );
		self::assertSame( 'shared', wp_unique_post_slug( 'shared', $de, 'publish', 'post', 0 ) );

		$en_second = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $en_second, 'en' );
		self::assertSame( 'shared-2', wp_unique_post_slug( 'shared', $en_second, 'publish', 'post', 0 ) );

		$ordinary = self::factory()->post->create(
			array(
				'post_name'   => 'asset',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $ordinary, 'en' );
		$attachment = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'draft',
			)
		);
		$this->set_post_language( $attachment, 'de' );
		self::assertSame( 'asset-2', wp_unique_post_slug( 'asset', $attachment, 'inherit', 'attachment', 0 ) );
	}

	public function test_post_query_plan_uses_the_language_composite_index_without_taxonomy_joins(): void {
		global $wpdb;
		$sql  = $wpdb->prepare(
			'EXPLAIN SELECT ID FROM %i WHERE post_type = %s AND language = %s AND post_status = %s ORDER BY post_date DESC, ID DESC LIMIT 10',
			$wpdb->posts,
			'post',
			'en',
			'publish'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$plan = $wpdb->get_row( $sql, ARRAY_A );
		self::assertStringContainsString( 'pwmlang_type_language_status_date', (string) $plan['key'] );
		self::assertStringNotContainsString( 'term_', strtolower( $sql ) );
	}
}
