<?php
/**
 * WordPress core XML sitemap multilingual integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Sitemap_Integration_Test extends WP_UnitTestCase {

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
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 'en_US', true, 0 ),
					'de' => $this->language( 'de', 'de_DE', true, 1 ),
					'fr' => $this->language( 'fr', 'fr_FR', false, 2 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array(
					'post'             => 'linked',
					'page'             => 'linked',
					'pwmlang_customer' => 'integrated',
				),
				'taxonomy_modes'   => array(
					'category'      => 'linked',
					'pwmlang_topic' => 'integrated',
				),
			),
			false
		);
		flush_rewrite_rules( false );
		wp_set_current_user( 0 );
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
		delete_option( Test_Language_Runtime::OPTION );
		wp_set_current_user( 0 );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_linked_posts_and_static_front_pages_emit_exact_active_language_urls_and_exclude_inactive(): void {
		$en_front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'home-en',
			)
		);
		$de_front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'startseite-de',
			)
		);
		$en_page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'about',
			)
		);
		$de_page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'ueber-uns',
			)
		);
		$fr_page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'a-propos',
			)
		);
		$this->set_post_language( $en_front, 'en' );
		$this->set_post_language( $de_front, 'de' );
		$this->set_post_language( $en_page, 'en' );
		$this->set_post_language( $de_page, 'de' );
		$this->set_post_language( $fr_page, 'fr' );

		$translations = $this->post_translations();
		$translations->attach( $en_front, 'en' );
		$translations->attach( $de_front, 'de', $en_front );
		$translations->attach( $en_page, 'en' );
		$translations->attach( $de_page, 'de', $en_page );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $en_front );

		$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		self::assertInstanceOf( WP_Sitemaps_Posts::class, $provider );
		$urls = wp_list_pluck( $provider->get_url_list( 1, 'page' ), 'loc' );

		self::assertContains( home_url( '/en/' ), $urls );
		self::assertContains( home_url( '/de/' ), $urls );
		self::assertContains( home_url( '/en/about/' ), $urls );
		self::assertContains( home_url( '/de/ueber-uns/' ), $urls );
		self::assertNotContains( home_url( '/fr/a-propos/' ), $urls );
		foreach ( $urls as $url ) {
			self::assertStringNotContainsString( '/fr/', $url );
		}
	}

	public function test_posts_homepage_emits_all_active_language_home_urls(): void {
		$de_post = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_name'   => 'nur-deutsch',
			)
		);
		$this->set_post_language( $de_post, 'de' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );

		$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		self::assertInstanceOf( WP_Sitemaps_Posts::class, $provider );

		// Post sitemap includes the German-only post even when zero English posts exist.
		self::assertSame( 1, $provider->get_max_num_pages( 'post' ) );
		$post_urls = wp_list_pluck( $provider->get_url_list( 1, 'post' ), 'loc' );
		self::assertSame( array( home_url( '/de/nur-deutsch/' ) ), $post_urls );

		// Page sitemap emits home URLs for every active language (en + de), never inactive (fr).
		$page_urls = wp_list_pluck( $provider->get_url_list( 1, 'page' ), 'loc' );
		self::assertContains( home_url( '/en/' ), $page_urls );
		self::assertContains( home_url( '/de/' ), $page_urls );
		self::assertNotContains( home_url( '/fr/' ), $page_urls );
	}

	public function test_linked_taxonomies_and_integrated_types_emit_active_language_entries_only(): void {
		$en_cat = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-en',
			)
		);
		$de_cat = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-de',
			)
		);
		$fr_cat = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-fr',
			)
		);
		$this->set_term_language( $en_cat, 'en' );
		$this->set_term_language( $de_cat, 'de' );
		$this->set_term_language( $fr_cat, 'fr' );

		foreach ( array(
			'en' => $en_cat,
			'de' => $de_cat,
			'fr' => $fr_cat,
		) as $lang => $cat_id ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
				)
			);
			$this->set_post_language( $post_id, $lang );
			wp_set_object_terms( $post_id, array( $cat_id ), 'category' );
		}

		$customer = self::factory()->post->create(
			array(
				'post_type'   => 'pwmlang_customer',
				'post_status' => 'publish',
				'post_name'   => 'acme',
			)
		);
		$topic    = self::factory()->term->create(
			array(
				'taxonomy' => 'pwmlang_topic',
				'slug'     => 'cloud',
			)
		);
		wp_set_object_terms( $customer, array( $topic ), 'pwmlang_topic' );

		$post_provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		$tax_provider  = wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' );
		self::assertInstanceOf( WP_Sitemaps_Posts::class, $post_provider );
		self::assertInstanceOf( WP_Sitemaps_Taxonomies::class, $tax_provider );

		// Linked category sitemap contains en and de, never fr.
		$cat_urls = wp_list_pluck( $tax_provider->get_url_list( 1, 'category' ), 'loc' );
		self::assertContains( home_url( '/en/category/news-en/' ), $cat_urls );
		self::assertContains( home_url( '/de/category/news-de/' ), $cat_urls );
		self::assertNotContains( home_url( '/fr/category/news-fr/' ), $cat_urls );

		// Integrated CPT emits one URL per active language (en + de), never fr.
		$customer_urls = wp_list_pluck( $post_provider->get_url_list( 1, 'pwmlang_customer' ), 'loc' );
		self::assertSame(
			array(
				home_url( '/en/customers/acme/' ),
				home_url( '/de/customers/acme/' ),
			),
			$customer_urls
		);

		// Integrated taxonomy emits one URL per active language (en + de), never fr.
		$topic_urls = wp_list_pluck( $tax_provider->get_url_list( 1, 'pwmlang_topic' ), 'loc' );
		self::assertSame(
			array(
				home_url( '/en/topics/cloud/' ),
				home_url( '/de/topics/cloud/' ),
			),
			$topic_urls
		);
	}

	public function test_untrusted_queries_cannot_forge_sitemap_active_languages_marker(): void {
		$en = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		$de = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );

		$query = new WP_Query(
			array(
				'post_type'                        => 'post',
				'post_status'                      => 'publish',
				'fields'                           => 'ids',
				'_pwmlang_sitemap_active_languages' => 'forged-token',
			)
		);
		self::assertSame( array( $en ), $query->posts );
	}

	private function post_translations(): Post_Translations {
		$languages = Test_Service_Factory::languages();

		return Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts(),
			$languages->catalog,
			$languages->availability,
			new Cache_Versions()
		);
	}

	private function set_post_language( int $post_id, string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	private function set_term_language( int $term_id, string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term_id ) );
		clean_term_cache( $term_id );
	}

	/** @return array<string, mixed> */
	private function language( string $code, string $locale, bool $active, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $locale,
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => '',
		);
	}

	public function test_taxonomies_entry_filter_receives_wp_term_and_gmt_lastmod_formats_utc_safely(): void {
		$topic = self::factory()->term->create(
			array(
				'taxonomy' => 'pwmlang_topic',
				'slug'     => 'cloud-native',
			)
		);
		$post  = self::factory()->post->create(
			array(
				'post_type'   => 'pwmlang_customer',
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $post, array( $topic ), 'pwmlang_topic' );

		$observed = array();
		$listener = static function ( mixed $entry, mixed $term_id, mixed $taxonomy, mixed $term ) use ( &$observed ): mixed {
			$observed[] = array(
				'entry'    => $entry,
				'term_id'  => $term_id,
				'taxonomy' => $taxonomy,
				'term'     => $term,
			);

			return $entry;
		};
		add_filter( 'wp_sitemaps_taxonomies_entry', $listener, 10, 4 );
		try {
			$tax_provider = wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' );
			self::assertInstanceOf( WP_Sitemaps_Taxonomies::class, $tax_provider );
			$tax_provider->get_url_list( 1, 'pwmlang_topic' );
		} finally {
			remove_filter( 'wp_sitemaps_taxonomies_entry', $listener, 10 );
		}

		self::assertCount( 2, $observed );
		foreach ( $observed as $call ) {
			self::assertIsArray( $call['entry'] );
			self::assertSame( $topic, $call['term_id'] );
			self::assertSame( 'pwmlang_topic', $call['taxonomy'] );
			self::assertInstanceOf( WP_Term::class, $call['term'] );
		}

		$previous_timezone = get_option( 'timezone_string', '' );
		update_option( 'timezone_string', 'Europe/Zurich' );
		try {
			$formatted = \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '2025-05-01 12:34:56' );
			self::assertSame( '2025-05-01T14:34:56+02:00', $formatted );
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}
		self::assertNull( \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '0000-00-00 00:00:00' ) );
		self::assertNull( \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '' ) );
	}
}
