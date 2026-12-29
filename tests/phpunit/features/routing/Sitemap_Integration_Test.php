<?php
/**
 * WordPress core XML sitemap multilingual integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Routing\Sitemap_Integration;

final class Sitemap_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private string $old_permalink;
	private string $old_show_on_front;
	private int $old_page_on_front;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_permalink     = (string) get_option( 'permalink_structure', '' );
		$this->old_show_on_front = (string) get_option( 'show_on_front', 'posts' );
		$this->old_page_on_front = (int) get_option( 'page_on_front', 0 );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		register_post_type(
			'pwmlang_customer',
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'multilanguage' ),
				'rewrite'  => array( 'slug' => 'customers' ),
			)
		);
		register_taxonomy(
			'pwmlang_topic',
			array( 'pwmlang_customer' ),
			array(
				'public'        => true,
				'multilanguage' => true,
				'rewrite'       => array( 'slug' => 'topics' ),
			)
		);
		$this->seed_languages(
			array( 'en', 'de', self::language( 'fr', active: false, flag: '' ) ),
			'en',
			array(
				'post'             => 'linked',
				'page'             => 'linked',
				'pwmlang_customer' => 'integrated',
			),
			array(
				'category'      => 'linked',
				'pwmlang_topic' => 'integrated',
			)
		);
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $wp_rewrite;

		unregister_taxonomy( 'pwmlang_topic' );
		unregister_post_type( 'pwmlang_customer' );
		update_option( 'show_on_front', $this->old_show_on_front );
		update_option( 'page_on_front', $this->old_page_on_front );
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_linked_posts_and_static_front_pages_emit_exact_active_language_urls_and_exclude_inactive(): void {
		$en_front = $this->seed_page_pair( 'home-en', 'startseite-de' );
		$this->seed_page_pair( 'about', 'ueber-uns' );
		$this->make_post( 'page', 'a-propos', 'fr' );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $en_front );

		$urls = $this->sitemap_urls( 'posts', 'page' );
		foreach ( array( '/en/', '/de/', '/en/about/', '/de/ueber-uns/' ) as $expected ) {
			self::assertContains( home_url( $expected ), $urls );
		}
		self::assertNotContains( home_url( '/fr/a-propos/' ), $urls );
		foreach ( $urls as $url ) {
			self::assertStringNotContainsString( '/fr/', $url );
		}
	}

	public function test_posts_homepage_emits_all_active_language_home_urls(): void {
		$this->make_post( 'post', 'nur-deutsch', 'de' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );

		self::assertSame( 1, $this->sitemap_provider( 'posts' )->get_max_num_pages( 'post' ) );
		self::assertSame( array( home_url( '/de/nur-deutsch/' ) ), $this->sitemap_urls( 'posts', 'post' ) );

		$page_urls = $this->sitemap_urls( 'posts', 'page' );
		self::assertContains( home_url( '/en/' ), $page_urls );
		self::assertContains( home_url( '/de/' ), $page_urls );
		self::assertNotContains( home_url( '/fr/' ), $page_urls );
	}

	public function test_linked_taxonomies_and_integrated_types_emit_active_language_entries_only(): void {
		foreach ( array( 'en', 'de', 'fr' ) as $lang ) {
			$cat_id = $this->make_term( 'category', 'news-' . $lang, $lang );
			wp_set_object_terms( $this->make_post( 'post', '', $lang ), array( $cat_id ), 'category' );
		}
		wp_set_object_terms( $this->make_post( 'pwmlang_customer', 'acme' ), array( $this->make_term( 'pwmlang_topic', 'cloud' ) ), 'pwmlang_topic' );

		$cat_urls = $this->sitemap_urls( 'taxonomies', 'category' );
		self::assertContains( home_url( '/en/category/news-en/' ), $cat_urls );
		self::assertContains( home_url( '/de/category/news-de/' ), $cat_urls );
		self::assertNotContains( home_url( '/fr/category/news-fr/' ), $cat_urls );
		self::assertSame( array_map( 'home_url', array( '/en/customers/acme/', '/de/customers/acme/' ) ), $this->sitemap_urls( 'posts', 'pwmlang_customer' ) );
		self::assertSame( array_map( 'home_url', array( '/en/topics/cloud/', '/de/topics/cloud/' ) ), $this->sitemap_urls( 'taxonomies', 'pwmlang_topic' ) );
	}

	public function test_integrated_sitemap_pagination_computes_max_pages_and_slices_page_two_entries(): void {
		foreach ( array( 'one', 'two', 'three' ) as $suffix ) {
			wp_set_object_terms( $this->make_post( 'pwmlang_customer', 'customer-' . $suffix ), array( $this->make_term( 'pwmlang_topic', 'topic-' . $suffix ) ), 'pwmlang_topic' );
		}

		// With max_urls=4 and 2 active languages (en, de), each sitemap page holds intdiv(4, 2) = 2 objects (4 URLs).
		$this->with_filter(
			'wp_sitemaps_max_urls',
			static fn(): int => 4,
			function (): void {
				self::assertSame( 2, $this->sitemap_provider( 'posts' )->get_max_num_pages( 'pwmlang_customer' ) );
				self::assertSame( array_map( 'home_url', array( '/en/customers/customer-one/', '/de/customers/customer-one/', '/en/customers/customer-two/', '/de/customers/customer-two/' ) ), $this->sitemap_urls( 'posts', 'pwmlang_customer', 1 ) );
				self::assertSame( array_map( 'home_url', array( '/en/customers/customer-three/', '/de/customers/customer-three/' ) ), $this->sitemap_urls( 'posts', 'pwmlang_customer', 2 ) );

				self::assertSame( 2, $this->sitemap_provider( 'taxonomies' )->get_max_num_pages( 'pwmlang_topic' ) );
				$terms_p1 = $this->sitemap_urls( 'taxonomies', 'pwmlang_topic', 1 );
				$terms_p2 = $this->sitemap_urls( 'taxonomies', 'pwmlang_topic', 2 );
				self::assertCount( 4, $terms_p1 );
				self::assertCount( 2, $terms_p2 );
				self::assertSame( array(), array_intersect( $terms_p1, $terms_p2 ) );
				self::assertEqualsCanonicalizing( array_map( 'home_url', array( '/en/topics/topic-one/', '/de/topics/topic-one/', '/en/topics/topic-two/', '/de/topics/topic-two/', '/en/topics/topic-three/', '/de/topics/topic-three/' ) ), array_merge( $terms_p1, $terms_p2 ) );
			}
		);
	}

	public function test_untrusted_queries_cannot_forge_sitemap_active_languages_marker(): void {
		$en = $this->make_post( 'post', '', 'en' );
		$this->make_post( 'post', '', 'de' );

		$query = new WP_Query( array_combine( array( 'post_type', 'post_status', 'fields', '_pwmlang_sitemap_active_languages' ), array( 'post', 'publish', 'ids', 'forged-token' ) ) );
		self::assertSame( array( $en ), $query->posts );
	}

	public function test_taxonomies_entry_filter_receives_wp_term_and_gmt_lastmod_formats_utc_safely(): void {
		$topic = $this->make_term( 'pwmlang_topic', 'cloud-native' );
		wp_set_object_terms( $this->make_post( 'pwmlang_customer' ), array( $topic ), 'pwmlang_topic' );

		$observed = array();
		$listener = static function ( mixed $entry, mixed $term_id, mixed $taxonomy, mixed $term ) use ( &$observed ): mixed {
			$observed[] = array( $entry, $term_id, $taxonomy, $term );
			return $entry;
		};
		$this->with_filter( 'wp_sitemaps_taxonomies_entry', $listener, fn(): array => $this->sitemap_urls( 'taxonomies', 'pwmlang_topic' ), 10, 4 );

		self::assertCount( 2, $observed );
		foreach ( $observed as list( $entry, $term_id, $taxonomy, $term ) ) {
			self::assertIsArray( $entry );
			self::assertSame( $topic, $term_id );
			self::assertSame( 'pwmlang_topic', $taxonomy );
			self::assertInstanceOf( WP_Term::class, $term );
		}

		$previous_timezone = get_option( 'timezone_string', '' );
		update_option( 'timezone_string', 'Europe/Zurich' );
		try {
			self::assertSame( '2025-05-01T14:34:56+02:00', Sitemap_Integration::format_gmt_lastmod( '2025-05-01 12:34:56' ) );
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}
		self::assertNull( Sitemap_Integration::format_gmt_lastmod( '0000-00-00 00:00:00' ) );
		self::assertNull( Sitemap_Integration::format_gmt_lastmod( '' ) );
	}

	public function test_sitemap_query_args_filters_receive_strict_booleans(): void {
		$post_args = null;
		$term_args = null;

		$this->with_filter(
			'wp_sitemaps_posts_query_args',
			static function ( mixed $args, mixed $post_type ) use ( &$post_args ): mixed {
				if ( 'pwmlang_customer' === $post_type ) {
					$post_args = $args;
				}
				return $args;
			},
			fn(): array => $this->sitemap_urls( 'posts', 'pwmlang_customer' ),
			10,
			2
		);

		$this->with_filter(
			'wp_sitemaps_taxonomies_query_args',
			static function ( mixed $args, mixed $taxonomy ) use ( &$term_args ): mixed {
				if ( 'pwmlang_topic' === $taxonomy ) {
					$term_args = $args;
				}
				return $args;
			},
			fn(): array => $this->sitemap_urls( 'taxonomies', 'pwmlang_topic' ),
			10,
			2
		);

		self::assertIsArray( $post_args );
		self::assertSame( true, $post_args['no_found_rows'] );
		self::assertSame( false, $post_args['update_post_term_cache'] );
		self::assertSame( false, $post_args['update_post_meta_cache'] );
		self::assertSame( true, $post_args['ignore_sticky_posts'] );

		self::assertIsArray( $term_args );
		self::assertSame( true, $term_args['hide_empty'] );
		self::assertSame( false, $term_args['hierarchical'] );
		self::assertSame( false, $term_args['update_term_meta_cache'] );
	}

	private function make_post( string $type, string $slug = '', ?string $language = null ): int {
		$args = array_combine( array( 'post_type', 'post_status' ), array( $type, 'publish' ) );
		if ( '' !== $slug ) {
			$args['post_name'] = $slug;
		}
		$post_id = self::factory()->post->create( $args );
		if ( null !== $language ) {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}

	private function seed_page_pair( string $en_slug, string $de_slug ): int {
		$en = $this->make_post( 'page', $en_slug );
		$this->seed_post_group( array_combine( array( 'en', 'de' ), array( $en, $this->make_post( 'page', $de_slug ) ) ) );
		return $en;
	}

	private function make_term( string $taxonomy, string $slug, ?string $language = null ): int {
		$term_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'slug' ), array( $taxonomy, $slug ) ) );
		if ( null !== $language ) {
			$this->set_term_language( $term_id, $taxonomy, $language );
		}
		return $term_id;
	}

	private function sitemap_provider( string $name ): WP_Sitemaps_Provider {
		$provider = wp_sitemaps_get_server()->registry->get_provider( $name );
		self::assertInstanceOf( 'posts' === $name ? WP_Sitemaps_Posts::class : WP_Sitemaps_Taxonomies::class, $provider );
		return $provider;
	}

	/** @return array<int, string> */
	private function sitemap_urls( string $provider, string $subtype, int $page = 1 ): array {
		return wp_list_pluck( $this->sitemap_provider( $provider )->get_url_list( $page, $subtype ), 'loc' );
	}
}
