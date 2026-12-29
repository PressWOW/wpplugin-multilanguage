<?php
/**
 * Post language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

final class Post_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function tear_down(): void {
		unregister_post_type( 'pwml_book' );
		unregister_taxonomy( 'pwml_genre' );
		parent::tear_down();
	}

	public function test_enabled_posts_are_filtered_and_disabled_types_remain_visible_in_mixed_queries(): void {
		$en_post = $this->seed_post( 'en' );
		$this->seed_post( 'de' );
		$page  = $this->seed_post( 'de', 'page' );
		$query = $this->run_post_query(
			'en',
			array(
				'post_type'   => array( 'post', 'page' ),
				'post_status' => 'publish',
			)
		);
		self::assertSameSets( array( $en_post, $page ), $query->posts );
		self::assertSame( 'en', $query->get( '_pwmlang_language' ) );
	}

	public function test_a_crafted_sticky_post_include_cannot_bypass_the_selected_language(): void {
		$en = $this->seed_post( 'en' );
		$de = $this->seed_post( 'de' );
		update_option( 'sticky_posts', array( $en, $de ) );
		$args = array(
			'post_type' => 'post',
			'post__in'  => (array) get_option( 'sticky_posts' ),
		);
		self::assertSame( array( $de ), $this->query_post_ids( 'de', $args ) );
	}

	public function test_enabled_attachments_and_mixed_media_queries_use_language_columns(): void {
		$this->set_language_settings( array( 'post', 'attachment' ) );
		$en_attachment = $this->seed_post( 'en', 'attachment', array( 'post_status' => 'inherit' ) );
		$de_attachment = $this->seed_post( 'de', 'attachment', array( 'post_status' => 'inherit' ) );
		$en_post       = $this->seed_post( 'en' );
		$ids           = $this->query_post_ids(
			'en',
			array(
				'post_type'   => array( 'post', 'attachment' ),
				'post_status' => array( 'publish', 'inherit' ),
			)
		);
		self::assertContains( $en_attachment, $ids );
		self::assertContains( $en_post, $ids );
		self::assertNotContains( $de_attachment, $ids );
	}

	/** @dataProvider query_boundary_cases */
	public function test_visibility_bypass_and_inactive_archive_boundaries( string $language, ?string $role, string $screen, array $extra_args, array $present, array $absent ): void {
		$seeded = array(
			'en'   => $this->seed_post( 'en' ),
			'de'   => $this->seed_post( 'de' ),
			'fr'   => $this->seed_post( 'fr' ),
			'page' => $this->seed_post( 'fr', 'page' ),
		);
		if ( null !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		set_current_screen( $screen );

		$ids = $this->query_post_ids( $language, $extra_args );
		foreach ( $present as $key ) {
			self::assertContains( $seeded[ $key ], $ids );
		}
		foreach ( $absent as $key ) {
			self::assertNotContains( $seeded[ $key ], $ids );
		}
	}

	/** @return array<string, array{string, ?string, string, array<string, mixed>, array<int, string>, array<int, string>}> */
	public static function query_boundary_cases(): array {
		return array(
			'frontend all stays filtered'          => array( 'all', null, 'front', array(), array( 'en' ), array( 'de' ) ),
			'suppress_filters bypasses'            => array( 'de', null, 'front', array( 'suppress_filters' => true ), array( 'en', 'de' ), array() ),
			'editor admin all bypasses'            => array( 'all', 'editor', 'edit.php', array(), array( 'en', 'de' ), array() ),
			'inactive archive empty anonymously'   => array( 'fr', null, 'front', array(), array(), array( 'fr' ) ),
			'inactive archive visible in admin'    => array( 'fr', 'editor', 'edit.php', array(), array( 'fr' ), array() ),
			'inactive rejection skips disabled pt' => array( 'fr', null, 'front', array( 'post_type' => array( 'post', 'page' ) ), array( 'page' ), array( 'fr' ) ),
		);
	}

	public function test_default_reads_include_null_only_while_the_type_is_backfilling(): void {
		$null = $this->seed_post( null );
		$this->start_backfill( 'post', 'post' );
		self::assertContains( $null, $this->query_post_ids( 'en' ) );

		$settings = get_option( 'pwmlang_settings' );
		unset( $settings['type_backfills']['post']['post'], $settings['type_generations']['post']['post'] );
		update_option( 'pwmlang_settings', $settings, false );
		self::assertNotContains( $null, $this->query_post_ids( 'en' ) );
	}

	public function test_exact_inactive_post_access_and_include_enforce_meta_capability(): void {
		$allowed = $this->seed_post( 'fr' );
		$denied  = $this->seed_post( 'fr' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		self::assertSame( $allowed, $this->singular_id( 'p', $allowed, 'fr' ) );

		$deny_exact = static fn( array $caps, string $cap, int $uid, array $args ): array => 'edit_post' === $cap && $user_id === $uid && (int) ( $args[0] ?? 0 ) === $denied
			? array( 'do_not_allow' )
			: $caps;
		$this->with_filter(
			'map_meta_cap',
			$deny_exact,
			function () use ( $allowed, $denied ): void {
				foreach ( array( array( $allowed, array( $allowed ) ), array( $denied, array() ) ) as list( $id, $expected ) ) {
					$args = array(
						'post__in'      => array( $id ),
						'no_found_rows' => true,
					);
					self::assertSame( $expected, $this->query_post_ids( 'fr', $args ) );
				}
			},
			10,
			4
		);
	}

	public function test_main_exact_id_resolution_defers_folder_mismatch_to_the_secure_router(): void {
		$post  = $this->seed_post( 'de', 'post', array( 'post_status' => 'publish' ) );
		$draft = $this->seed_post( 'de', 'post', array( 'post_status' => 'draft' ) );
		$this->with_main_query_uri(
			'/en/?p=' . $post,
			static function ( WP_Query $query ) use ( $post, $draft ): void {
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
			}
		);
	}

	public function test_main_preview_uses_real_request_nonce_without_private_query_vars(): void {
		$draft = $this->seed_post( 'de', 'post', array( 'post_status' => 'draft' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$nonce                 = wp_create_nonce( 'post_preview_' . $draft );
		$_GET['preview_id']    = (string) $draft;
		$_GET['preview_nonce'] = $nonce;
		try {
			$this->with_main_query_uri(
				'/en/?p=' . $draft . '&preview=true&preview_id=' . $draft . '&preview_nonce=' . $nonce,
				static function ( WP_Query $query ) use ( $draft ): void {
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
				}
			);
		} finally {
			unset( $_GET['preview_id'], $_GET['preview_nonce'] );
		}
	}

	public function test_page_singulars_with_implicit_post_type_are_filtered_and_exact_inactive_pages_require_capability(): void {
		$this->set_language_settings( array( 'post', 'page' ) );
		$de = $this->seed_post( 'de', 'page', array( 'post_name' => 'seite' ) );
		$fr = $this->seed_post( 'fr', 'page', array( 'post_name' => 'privee' ) );

		self::assertNull( $this->singular_id( 'page_id', $de, 'en' ) );
		self::assertSame( $de, $this->singular_id( 'page_id', $de, 'de' ) );
		self::assertNull( $this->singular_id( 'pagename', 'privee', 'fr' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( $fr, $this->singular_id( 'page_id', $fr, 'fr' ) );
	}

	public function test_all_language_bypass_uses_the_queried_post_type_and_query_var_capability(): void {
		$this->register_book_post_type( true );
		$this->set_language_settings( array( 'pwml_book' ) );
		$en      = $this->seed_post( 'en', 'pwml_book' );
		$de      = $this->seed_post( 'de', 'pwml_book', array( 'post_name' => 'german-book' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		set_current_screen( 'edit.php' );

		$denied = $this->query_post_ids( 'all', array( 'post_type' => 'pwml_book' ) );
		self::assertContains( $en, $denied );
		self::assertNotContains( $de, $denied );
		self::assertNull( $this->singular_id( 'library_item', 'german-book', 'all' ) );

		$user = new WP_User( $user_id );
		$user->add_cap( 'edit_books' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
		try {
			$allowed = $this->query_post_ids( 'all', array( 'post_type' => 'pwml_book' ) );
			self::assertContains( $en, $allowed );
			self::assertContains( $de, $allowed );
		} finally {
			$user->remove_cap( 'edit_books' );
		}
	}

	public function test_taxonomy_archives_and_searches_derive_late_mixed_post_types(): void {
		$this->register_book_post_type();
		register_taxonomy( 'pwml_genre', array( 'post', 'pwml_book' ), array( 'public' => true ) );
		$this->set_language_settings( array( 'pwml_book' ) );
		$term    = $this->seed_term( 'pwml_genre', null, array( 'slug' => 'fiction' ) );
		$en_book = $this->seed_post( 'en', 'pwml_book', array( 'post_title' => 'Needle' ) );
		$de_book = $this->seed_post( 'de', 'pwml_book', array( 'post_title' => 'Needle' ) );
		$de_post = $this->seed_post( 'de', 'post', array( 'post_title' => 'Needle' ) );
		foreach ( array( $en_book, $de_book, $de_post ) as $id ) {
			wp_set_object_terms( $id, $term, 'pwml_genre' );
		}

		foreach ( array( array( 'pwml_genre' => 'fiction' ), array( 's' => 'Needle' ) ) as $extra ) {
			$ids = $this->query_post_ids( 'en', $extra );
			self::assertContains( $en_book, $ids );
			self::assertNotContains( $de_book, $ids );
			self::assertContains( $de_post, $ids );
		}
	}

	public function test_search_feed_and_persistent_query_cache_are_language_isolated_and_invalidated(): void {
		$en     = $this->seed_post( 'en', 'post', array( 'post_title' => 'Needle' ) );
		$de     = $this->seed_post( 'de', 'post', array( 'post_title' => 'Needle' ) );
		$search = $this->run_post_query(
			'de',
			array(
				's'             => 'Needle',
				'cache_results' => true,
			)
		);
		self::assertSame( array( $de ), $search->posts );
		self::assertMatchesRegularExpression( '/\.`?language`?/', $search->request );

		$feed = $this->run_post_query( 'en', array( 'feed' => 'rss2' ) );
		self::assertContains( $en, $feed->posts );
		self::assertNotContains( $de, $feed->posts );
		self::assertNotSame( $search->request, $feed->request );

		$this->set_post_language( $en, 'de' );
		self::assertNotContains( $en, $this->query_post_ids( 'en', array( 'cache_results' => true ) ) );
	}

	/** @dataProvider unique_slug_cases */
	public function test_unique_slug_isolation_and_global_attachment_rules( string $existing_type, string $candidate_type, string $candidate_lang, string $target_status, bool $hierarchical, string $slug, string $expected ): void {
		if ( $hierarchical ) {
			$this->set_language_settings( array( 'post', 'page' ) );
		}
		$parent = $hierarchical ? self::factory()->post->create( array( 'post_type' => 'page' ) ) : 0;
		$this->seed_post(
			'en',
			$existing_type,
			array(
				'post_parent' => $parent,
				'post_name'   => $slug,
				'post_status' => 'publish',
			)
		);
		$candidate = $this->seed_post(
			$candidate_lang,
			$candidate_type,
			array(
				'post_parent' => $parent,
				'post_status' => 'draft',
			)
		);
		self::assertSame( $expected, wp_unique_post_slug( $slug, $candidate, $target_status, $candidate_type, $parent ) );
	}

	/** @return array<string, array{string, string, string, string, bool, string, string}> */
	public static function unique_slug_cases(): array {
		return array(
			'flat cross-language allowed'         => array( 'post', 'post', 'de', 'publish', false, 'shared', 'shared' ),
			'flat same-language suffixed'         => array( 'post', 'post', 'en', 'publish', false, 'shared', 'shared-2' ),
			'hierarchical cross-language allowed' => array( 'page', 'page', 'de', 'publish', true, 'child', 'child' ),
			'hierarchical same-language suffixed' => array( 'page', 'page', 'en', 'publish', true, 'child', 'child-2' ),
			'attachment stays globally unique'    => array( 'post', 'attachment', 'de', 'inherit', false, 'asset', 'asset-2' ),
		);
	}

	public function test_post_query_plan_uses_the_language_composite_index_without_taxonomy_joins(): void {
		global $wpdb;

		$this->seed_post( 'en', 'post', array( 'post_status' => 'publish' ) );
		$de    = $this->seed_post( 'de', 'post', array( 'post_status' => 'publish' ) );
		$query = $this->run_post_query(
			'de',
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'no_found_rows'  => true,
			)
		);

		self::assertSame( array( $de ), $query->posts );
		self::assertNotSame( '', trim( $query->request ) );
		self::assertStringNotContainsString( 'term_taxonomy', strtolower( $query->request ) );
		self::assertStringNotContainsString( 'force index', strtolower( $query->request ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Explains the real WP_Query SQL generated above.
		$plan = $wpdb->get_row( 'EXPLAIN ' . $query->request, ARRAY_A );
		self::assertIsArray( $plan );
		self::assertStringContainsString( 'pwmlang_type_language_status_date', (string) ( $plan['possible_keys'] ?? '' ) );
		self::assertNotSame( '', (string) ( $plan['key'] ?? '' ) );
	}

	private function register_book_post_type( bool $restricted = false ): void {
		$args = array(
			'public'       => true,
			'has_archive'  => true,
			'show_in_rest' => true,
			'supports'     => array( 'title', 'editor' ),
		);
		if ( $restricted ) {
			$args['query_var']       = 'library_item';
			$args['capability_type'] = array( 'book', 'books' );
			$args['map_meta_cap']    = true;
		}
		register_post_type( 'pwml_book', $args );
	}

	private function run_post_query( string $language, array $args = array() ): WP_Query {
		$defaults = array(
			'language'       => $language,
			'fields'         => 'ids',
			'posts_per_page' => -1,
		);
		return new WP_Query( array_merge( $defaults, $args ) );
	}

	/** @return array<int, int> */
	private function query_post_ids( string $language, array $args = array() ): array {
		return $this->run_post_query( $language, $args )->posts;
	}

	private function singular_id( string $key, int|string $value, string $language ): ?int {
		$post = ( new WP_Query(
			array(
				$key       => $value,
				'language' => $language,
			)
		) )->post;
		return $post instanceof WP_Post ? $post->ID : null;
	}

	private function with_main_query_uri( string $uri, callable $callback ): void {
		$old_main               = $GLOBALS['wp_the_query'] ?? null;
		$old_uri                = $_SERVER['REQUEST_URI'] ?? '/';
		$_SERVER['REQUEST_URI'] = $uri;
		$query                  = new WP_Query();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates main WP_Query for request routing test.
		$GLOBALS['wp_the_query'] = $query;
		try {
			$callback( $query );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores main WP_Query.
			$GLOBALS['wp_the_query'] = $old_main;
			$_SERVER['REQUEST_URI']  = $old_uri;
		}
	}
}
