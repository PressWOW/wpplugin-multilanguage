<?php
/**
 * Integrated routing and public-contract integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

final class Integrated_Routing_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Scoped_Context $context;

	private Link_Resolver $links;

	private Post_Translations $posts;

	private Term_Translations $terms;

	private Content_Mode_Registry $modes;

	private string $old_permalink;

	private string $old_request_uri;

	private string $old_show_on_front;

	private int $old_page_on_front;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_permalink     = (string) get_option( 'permalink_structure', '' );
		$this->old_request_uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? $_SERVER['REQUEST_URI']
		: '/';
		$this->old_show_on_front = (string) get_option( 'show_on_front', 'posts' );
		$this->old_page_on_front = (int) get_option( 'page_on_front', 0 );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 'en_US', true, 0 ),
					'de' => $this->language( 'de', 'de_DE', true, 1 ),
					'fr' => $this->language( 'fr', 'fr_FR', false, 2 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array( 'post' => 'integrated' ),
				'taxonomy_modes'   => array( 'category' => 'integrated' ),
			),
			false
		);
		wp_cache_flush();
		$this->languages          = Test_Service_Factory::languages();
		$this->modes              = Test_Service_Factory::modes();
		$this->context            = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->posts              = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$this->terms              = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$paths                    = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$this->links              = Link_Resolver_Test_Factory::create(
			$this->languages->catalog,
			$this->languages->availability,
			$this->modes,
			$this->posts,
			$this->terms,
			$this->context,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Integrated_Link_Projector( $this->languages->catalog, $this->languages->availability, $this->context, $paths ),
			Test_Service_Factory::database()
		);
	}

	public function tear_down(): void {
		global $wp_rewrite;

		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		update_option( 'show_on_front', $this->old_show_on_front );
		update_option( 'page_on_front', $this->old_page_on_front );
		delete_option( Test_Language_Runtime::OPTION );
		wp_set_current_user( 0 );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_same_integrated_post_id_uses_current_and_explicit_active_folders_with_one_slug(): void {
		global $wpdb;

		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'shared-slug',
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );

		self::assertStringContainsString( '/de/shared-slug', $this->links->exact_post_url( $post_id ) );
		self::assertStringContainsString( '/en/shared-slug', $this->links->exact_post_url( $post_id, 'en' ) );
		self::assertSame( '', $this->links->exact_post_url( $post_id, 'fr' ) );
	}

	public function test_integrated_exact_id_request_never_redirects_to_the_stored_object_language(): void {
		global $wpdb;

		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'shared-route',
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_single         = true;
		$query->is_singular       = true;
		$query->set( 'p', $post_id );
		$_SERVER['REQUEST_URI'] = '/de/?p=' . $post_id;
		$paths                  = new Language_Path();
		$router                 = Request_Router_Test_Factory::create(
			$this->languages->catalog,
			new Rewrite_Manager( $this->languages->catalog, Test_Service_Factory::modes(), Test_Service_Factory::database() ),
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Browser_Language_Parser(),
			new Preference_Cookie(),
			$this->posts,
			$this->modes,
			$this->context,
			fn( WP_Post $post ): string => $this->links->exact_post_url( $post )
		);

		self::assertNull( $router->decision( $query ) );
	}

	public function test_integrated_posts_page_ignores_stale_linked_membership_rows(): void {
		global $wpdb;

		$settings                            = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['page'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		$source = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'shared-posts-page',
				'post_status' => 'publish',
			)
		);
		$stale  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'stale-linked-page',
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $stale ) );
		$this->posts->attach( $source, 'en' );
		$this->posts->attach( $stale, 'de', $source );
		$_SERVER['REQUEST_URI'] = '/de/';
		$paths                  = new Language_Path();
		$router                 = Request_Router_Test_Factory::create(
			$this->languages->catalog,
			new Rewrite_Manager( $this->languages->catalog, Test_Service_Factory::modes(), Test_Service_Factory::database() ),
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Browser_Language_Parser(),
			new Preference_Cookie(),
			$this->posts,
			$this->modes,
			$this->context,
			fn( WP_Post $post ): string => $this->links->exact_post_url( $post )
		);

		self::assertSame( $source, $router->filter_posts_page_id( $source ) );
	}

	public function test_integrated_non_front_page_ignores_stale_front_page_membership(): void {
		$settings                            = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['page'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		$front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'integrated-front',
				'post_status' => 'publish',
			)
		);
		$other = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'integrated-non-front',
				'post_status' => 'publish',
			)
		);
		$this->posts->attach( $front, 'en' );
		$this->posts->attach( $other, 'de', $front );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		self::assertSame( home_url( '/de/' ), trailingslashit( $this->links->exact_post_url( $front ) ) );
		self::assertStringContainsString( '/de/integrated-non-front', $this->links->exact_post_url( $other ) );
		self::assertStringContainsString( '/en/integrated-non-front', $this->links->exact_post_url( $other, 'en' ) );
	}

	public function test_off_non_front_page_ignores_stale_front_page_membership(): void {
		$front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'ordinary-front',
				'post_status' => 'publish',
			)
		);
		$other = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'ordinary-non-front',
				'post_status' => 'publish',
			)
		);
		$this->posts->attach( $front, 'en' );
		$this->posts->attach( $other, 'de', $front );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$url = $this->links->exact_post_url( $other );
		self::assertStringContainsString( '/ordinary-non-front', $url );
		self::assertStringNotContainsString( '/de/', $url );
	}

	public function test_off_front_and_posts_pages_ignore_stale_membership(): void {
		$source = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$stale  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$this->posts->attach( $source, 'en' );
		$this->posts->attach( $stale, 'de', $source );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $source );
		$_SERVER['REQUEST_URI']  = '/de/';
		$query                   = new WP_Query();
		$old_main_query          = $GLOBALS['wp_the_query'] ?? null;
		$GLOBALS['wp_the_query'] = $query;
		$router                  = $this->router();

		$router->route_front_page( $query );

		self::assertSame( $source, $query->get( 'page_id' ) );
		self::assertSame( $source, $router->filter_posts_page_id( $source ) );
		self::assertNull( $router->decision( $query ) );
		self::assertFalse( $query->is_404() );
		$GLOBALS['wp_the_query'] = $old_main_query;
	}

	public function test_off_front_and_posts_pages_work_without_membership(): void {
		$source = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $source );
		$_SERVER['REQUEST_URI']  = '/de/';
		$query                   = new WP_Query();
		$old_main_query          = $GLOBALS['wp_the_query'] ?? null;
		$GLOBALS['wp_the_query'] = $query;
		$router                  = $this->router();

		$router->route_front_page( $query );

		self::assertSame( $source, $query->get( 'page_id' ) );
		self::assertSame( $source, $router->filter_posts_page_id( $source ) );
		self::assertNull( $router->decision( $query ) );
		self::assertFalse( $query->is_404() );
		$GLOBALS['wp_the_query'] = $old_main_query;
	}

	public function test_integrated_canonical_and_hreflang_keep_same_object_and_current_folder(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'shared-metadata',
				'post_status' => 'publish',
			)
		);

		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		$canonical = new Canonical( $this->links );
		$base      = $this->links->exact_post_url( $post_id );
		self::assertStringContainsString( '/de/shared-metadata', $canonical->url() );
		self::assertSame(
			trailingslashit( $base ) . '2/',
			$canonical->filter_singular( trailingslashit( $base ) . '2/', get_post( $post_id ) )
		);

		$entries = $this->hreflang()->entries();
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertStringContainsString( '/en/shared-metadata', $entries['en-US'] );
		self::assertStringContainsString( '/de/shared-metadata', $entries['de-DE'] );
	}

	public function test_integrated_term_canonical_and_hreflang_use_one_term_in_every_active_folder(): void {
		global $wpdb;

		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'shared-topic',
			)
		);
		$wpdb->update( $wpdb->terms, array( 'language' => 'en' ), array( 'term_id' => $term->term_id ) );
		$query                    = new WP_Query();
		$query->queried_object    = get_term( $term->term_id, 'category' );
		$query->queried_object_id = $term->term_id;
		$query->is_category       = true;
		$query->is_archive        = true;
		$GLOBALS['wp_query']      = $query;

		$german_url  = $this->links->exact_term_url( $term );
		$english_url = $this->links->exact_term_url( $term, '', 'en' );
		self::assertStringContainsString( '/de/', $german_url );
		self::assertStringContainsString( 'cat=' . $term->term_id, $german_url );
		self::assertStringContainsString( '/en/', $english_url );
		self::assertStringContainsString( 'cat=' . $term->term_id, $english_url );
		self::assertSame( $german_url, ( new Canonical( $this->links ) )->url() );

		$entries = $this->hreflang()->entries();
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertSame( $english_url, $entries['en-US'] );
		self::assertSame( $german_url, $entries['de-DE'] );
	}

	public function test_public_contracts_hide_integrated_language_and_memberships_and_reject_mutation(): void {
		global $wpdb;

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$term    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term->term_id ) );
		$this->posts->attach( $post_id, 'de' );
		$this->terms->attach( (int) $term->term_taxonomy_id, $term->term_id, 'category', 'de' );
		wp_set_current_user( $admin );

		self::assertSame( '', pwmlang_get_post_language( $post_id ) );
		self::assertSame( '', pwmlang_get_term_language( $term->term_id ) );
		self::assertSame( array(), pwmlang_get_post_translations( $post_id ) );
		self::assertSame( array(), pwmlang_get_term_translations( $term->term_id, 'category' ) );

		$post_result = pwmlang_set_post_language( $post_id, 'en' );
		$term_result = pwmlang_set_term_language( $term->term_id, 'category', 'en' );
		self::assertWPError( $post_result );
		self::assertWPError( $term_result );
		self::assertSame( 'pwmlang_invalid_content_mode', $post_result->get_error_code() );
		self::assertSame( 'pwmlang_invalid_content_mode', $term_result->get_error_code() );
	}

	public function test_off_objects_keep_normal_wordpress_urls(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array();
		$settings['taxonomy_modes']  = array();
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		$post_id    = self::factory()->post->create(
			array(
				'post_name'   => 'ordinary-object',
				'post_status' => 'publish',
			)
		);
		$term       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term->term_id ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment_id ) );

		self::assertStringNotContainsString( '/de/', $this->links->exact_post_url( $post_id ) );
		self::assertSame( get_permalink( $post_id ), $this->links->exact_post_url( $post_id ) );
		self::assertSame( '', pwmlang_get_post_language( $post_id ) );
		self::assertSame( '', pwmlang_get_term_language( $term->term_id ) );
		self::assertSame( '', pwmlang_get_comment_language( $comment_id ) );
	}

	public function test_integrated_links_preserve_a_subdirectory_install_before_the_language_folder(): void {
		$old_home = (string) get_option( 'home' );
		$origin   = preg_replace( '#/+$#', '', $old_home );
		self::assertIsString( $origin );
		update_option( 'home', $origin . '/site' );
		$paths = new Language_Path( '/site' );
		$links = Link_Resolver_Test_Factory::create(
			$this->languages->catalog,
			$this->languages->availability,
			$this->modes,
			$this->posts,
			$this->terms,
			$this->context,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Integrated_Link_Projector( $this->languages->catalog, $this->languages->availability, $this->context, $paths ),
			Test_Service_Factory::database()
		);
		try {
			$post_id = self::factory()->post->create(
				array(
					'post_name'   => 'subdirectory-integrated',
					'post_status' => 'publish',
				)
			);
			self::assertSame(
				$origin . '/site/de/subdirectory-integrated/',
				$links->exact_post_url( $post_id )
			);
			self::assertSame(
				$origin . '/site/en/subdirectory-integrated/',
				$links->exact_post_url( $post_id, 'en' )
			);
		} finally {
			update_option( 'home', $old_home );
		}
	}

	public function test_integrated_objects_remain_unprefixed_with_plain_permalinks(): void {
		global $wp_rewrite;

		update_option( 'permalink_structure', '' );
		$wp_rewrite->init();
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'plain-integrated',
				'post_status' => 'publish',
			)
		);
		$url     = $this->links->exact_post_url( $post_id );

		self::assertSame( get_permalink( $post_id ), $url );
		self::assertStringNotContainsString( '/de/', $url );
		self::assertStringContainsString( 'p=' . $post_id, $url );
	}

	public function test_integrated_archive_canonical_defers_to_seo_ownership(): void {
		$term                     = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'seo-owned-integrated',
			)
		);
		$query                    = new WP_Query();
		$query->queried_object    = $term;
		$query->queried_object_id = $term->term_id;
		$query->is_category       = true;
		$query->is_archive        = true;
		$GLOBALS['wp_query']      = $query;

		ob_start();
		( new Canonical( $this->links, static fn(): bool => true ) )->output();
		$owned = (string) ob_get_clean();
		self::assertSame( '', $owned );

		ob_start();
		( new Canonical( $this->links, static fn(): bool => false ) )->output();
		$plugin_owned = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $plugin_owned, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $plugin_owned );
		self::assertStringContainsString( 'cat=' . $term->term_id, $plugin_owned );
	}

	public function test_integrated_canonical_and_hreflang_reject_hostile_origins(): void {
		$post_id                  = self::factory()->post->create(
			array(
				'post_name'   => 'trusted-origin',
				'post_status' => 'publish',
			)
		);
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;
		$home                     = wp_parse_url( (string) get_option( 'home' ) );
		self::assertIsArray( $home );
		$scheme     = (string) ( $home['scheme'] ?? 'http' );
		$host       = (string) ( $home['host'] ?? 'localhost' );
		$port       = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$wrong_port = (int) ( $home['port'] ?? ( 'https' === $scheme ? 443 : 80 ) ) + 1;
		$candidates = array(
			( 'https' === $scheme ? 'http' : 'https' ) . '://' . $host . $port . '/hostile/',
			$scheme . '://' . $host . ':' . $wrong_port . '/hostile/',
			$scheme . '://editor@' . $host . $port . '/hostile/',
			$scheme . '://editor:secret@' . $host . $port . '/hostile/',
		);

		foreach ( $candidates as $candidate ) {
			$filter = static fn(): string => $candidate;
			add_filter( 'post_link', $filter, PHP_INT_MAX );
			try {
				self::assertSame( '', $this->links->exact_post_url( $post_id ) );
				$canonical = new Canonical( $this->links );
				self::assertSame( '', $canonical->url() );
				self::assertSame( '', $canonical->filter_singular( $candidate, get_post( $post_id ) ) );
				self::assertSame( array(), $this->hreflang()->entries() );
			} finally {
				remove_filter( 'post_link', $filter, PHP_INT_MAX );
			}
		}
	}

	public function test_integrated_links_read_same_request_language_and_alias_changes(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'live-language-state',
				'post_status' => 'publish',
			)
		);

		self::assertSame( '', $this->links->exact_post_url( $post_id, 'fr' ) );
		$this->languages->activate( 'fr', true );
		self::assertStringContainsString( '/fr/live-language-state/', $this->links->exact_post_url( $post_id, 'fr' ) );
		$this->languages->activate( 'fr', false );
		$this->languages->plan_code_change( 'de', 'it', 'integrated-link-alias' );
		self::assertStringContainsString( '/de/live-language-state/', $this->links->exact_post_url( $post_id, 'it' ) );
	}

	private function router(): Request_Router {
		$paths = new Language_Path();

		return Request_Router_Test_Factory::create(
			$this->languages->catalog,
			new Rewrite_Manager( $this->languages->catalog, $this->modes, Test_Service_Factory::database() ),
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Browser_Language_Parser(),
			new Preference_Cookie(),
			$this->posts,
			$this->modes,
			$this->context,
			fn( WP_Post $post ): string => $this->links->exact_post_url( $post )
		);
	}

	private function hreflang(): Hreflang {
		return Test_Service_Factory::hreflang(
			$this->modes,
			$this->languages,
			$this->links,
			$this->context
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function language( string $code, string $locale, bool $active, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $locale,
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => in_array( $code, array( 'en', 'de', 'fr' ), true ) ? $code : '',
		);
	}
}
