<?php
/**
 * Folder routing integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Context;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Routing_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private string $old_permalink;
	private string $old_request_uri;
	private string $old_show_on_front;
	private int $old_page_on_front;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_permalink     = (string) get_option( 'permalink_structure', '' );
		$this->old_request_uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		$this->old_show_on_front = (string) get_option( 'show_on_front', 'posts' );
		$this->old_page_on_front = (int) get_option( 'page_on_front', 0 );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		$this->seed_languages(
			array( 'en', 'de', self::language( 'fr', position: 3, active: false, flag: '' ) ),
			'en',
			array_combine( array( 'post', 'page' ), array( 'linked', 'linked' ) ),
			array( 'category' => 'linked' )
		);
		unset( $_COOKIE[ Preference_Cookie::NAME ], $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		$_SERVER['REQUEST_URI'] = '/';
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $wp_rewrite;

		$_SERVER['REQUEST_URI'] = '/';
		do_action( 'init' );
		$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		update_option( 'show_on_front', $this->old_show_on_front );
		update_option( 'page_on_front', $this->old_page_on_front );
		unset( $_COOKIE[ Preference_Cookie::NAME ], $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		parent::tear_down();
	}

	public function test_rewrites_prefix_every_core_family_and_keep_unprefixed_rules(): void {
		$rules = $this->manager()->prefix_rules(
			array(
				'category/(.+?)/?$'                   => 'index.php?category_name=$matches[1]',
				'search/(.+?)/?$'                     => 'index.php?s=$matches[1]',
				'feed/(feed|rdf)/?$'                  => 'index.php?feed=$matches[1]',
				'author/([^/]+)/page/?([0-9]{1,})/?$' => 'index.php?author_name=$matches[1]&paged=$matches[2]',
				'(.?.+?)/attachment/(.+?)/?$'         => 'index.php?attachment=$matches[2]',
				'wp-sitemap\\.xml$'                   => 'index.php?sitemap=index',
				'^video-sitemap\\.xml$'               => 'index.php?pwseo_video_sitemap=1',
				'^news-sitemap\\.xml$'                => 'index.php?pwseo_news_sitemap=1',
				'^pwseo-sitemap-([a-z]+)\\.xsl$'      => 'index.php?pwseo_sitemap_xsl=$matches[1]',
				'^catalog-sitemap\\.xml$'             => 'index.php?acme_catalog_sitemap=1',
				'^sitemap-news/(.+?)/?$'              => 'index.php?post_type=news&name=$matches[1]',
				'^robots-guide/(.+?)/?$'              => 'index.php?taxonomy=guide&term=$matches[1]',
				'sitemap-news/(.+?)/?$'               => 'index.php?post_type=news&name=$matches[1]',
				'robots-guide/(.+?)/?$'               => 'index.php?taxonomy=guide&term=$matches[1]',
				'.*wp-feed\\.php$'                    => 'index.php?feed=old',
			)
		);

		self::assertSame( 'index.php?language=$matches[1]', $rules['^(en|de|fr)/?$'] );
		self::assertSame( 'index.php?category_name=$matches[2]&language=$matches[1]', $rules['^(en|de|fr)/category/(.+?)/?$'] );
		self::assertStringContainsString( 'paged=$matches[3]', $rules['^(en|de|fr)/author/([^/]+)/page/?([0-9]{1,})/?$'] );
		self::assertStringContainsString( 'attachment=$matches[3]', $rules['^(en|de|fr)/(.?.+?)/attachment/(.+?)/?$'] );
		foreach ( array( 'search/(.+?)/?$', '^(en|de|fr)/feed/(feed|rdf)/?$', '^(en|de|fr)/sitemap-news/(.+?)/?$', '^(en|de|fr)/robots-guide/(.+?)/?$' ) as $present ) {
			self::assertArrayHasKey( $present, $rules );
		}
		foreach ( array( 'wp-sitemap\\.xml$', 'video-sitemap\\.xml$', 'news-sitemap\\.xml$', 'pwseo-sitemap-([a-z]+)\\.xsl$', 'catalog-sitemap\\.xml$', '.*wp-feed\\.php$' ) as $excluded ) {
			self::assertArrayNotHasKey( '^(en|de|fr)/' . $excluded, $rules );
		}
	}

	public function test_plugin_lifecycle_suspends_and_restores_language_rule_generation(): void {
		$this->with_filter(
			'rewrite_rules_array',
			array( $this->manager(), 'prefix_rules' ),
			function (): void {
				$this->with_rewrite_spy(
					static function ( object $spy ): void {
						try {
							pwmlang_deactivate();
							self::assertSame( 'index.php?error=404', $spy->generated['^(en|de|fr)(?:/.*)?$'] );
							self::assertSame( 'index.php?pagename=sample', $spy->generated['sample/?$'] );
							pwmlang_activate();
							self::assertArrayHasKey( '^(en|de|fr)/sample/?$', $spy->generated );
						} finally {
							Rewrite_Manager::resume_prefixing();
						}
					},
					array( 'sample/?$' => 'index.php?pagename=sample' )
				);
			},
			20
		);
	}

	public function test_retired_wrong_folder_404_and_self_canonical_redirects_are_suppressed(): void {
		$settings                           = get_option( Test_Language_Runtime::OPTION );
		$settings['retired_language_codes'] = array( 'it' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$query = new WP_Query();
		self::assertNull( $this->decision_for( '/it/sample/', $query ) );
		self::assertTrue( $query->is_404() );
		self::assertFalse( $this->router()->filter_canonical_redirect( home_url( '/en/sample/' ), home_url( '/it/sample/' ) ) );

		$missing = new WP_Query();
		$missing->set_404();
		$this->set_query_global( 'wp_query', $missing );
		$_SERVER['REQUEST_URI'] = '/de/english-only/';
		self::assertFalse( $this->router()->filter_canonical_redirect( home_url( '/en/english-only/' ), home_url( '/de/english-only/' ) ) );

		$this->set_query_global( 'wp_query', new WP_Query() );
		$_SERVER['REQUEST_URI'] = '/de/attachment/';
		$url                    = home_url( '/de/attachment/' );
		self::assertFalse( $this->router()->filter_canonical_redirect( $url, $url ) );

		$attachment                = new WP_Query();
		$attachment->is_attachment = true;
		$this->set_query_global( 'wp_query', $attachment );
		self::assertFalse( $this->router()->filter_canonical_redirect( 'https://mapped.example/de/attachment/', untrailingslashit( $url ) ) );
		self::assertFalse( $this->router()->filter_old_slug_redirect( 'https://mapped.example/de/attachment/' ) );
		self::assertSame( 'https://mapped.example/de/current-attachment/', $this->router()->filter_old_slug_redirect( 'https://mapped.example/de/current-attachment/' ) );
	}

	/**
	 * @dataProvider canonical_redirect_cases
	 */
	public function test_canonical_redirect_path_repair_query_semantics_and_origin_guards( ?string $home_override, string $home_path, string $request_uri, string $redirect, string $requested, string|false $expected ): void {
		$_SERVER['REQUEST_URI'] = $request_uri;
		if ( null === $home_override ) {
			$origin = $this->home_origin();
			$actual = $this->router( paths: new Language_Path( $home_path ) )->filter_canonical_redirect( $origin . $redirect, $origin . $requested );
			self::assertSame( false === $expected ? false : $origin . $expected, $actual );
			return;
		}
		$actual = $this->with_filter(
			'pre_option_home',
			static fn(): string => $home_override,
			fn(): string|false => $this->router( paths: new Language_Path( $home_path ) )->filter_canonical_redirect( $redirect, $home_override . $requested )
		);
		self::assertSame( $expected, $actual );
	}

	/** @return array<string, array{?string, string, string, string, string, string|false}> */
	public static function canonical_redirect_cases(): array {
		return array(
			'proxy stripped home path'    => array( null, '/site', '/en/exact-object', '/en/exact-object/', '/en/exact-object', '/site/en/exact-object/' ),
			'proxy stripped self'         => array( null, '/site', '/en/', '/site/en/', '/en/', false ),
			'subdir root missing slash'   => array( null, '/site', '/site', '/site/', '/site', '/site/' ),
			'subdir root trailing slash'  => array( null, '/site', '/site/', '/site/', '/site', false ),
			'root install self'           => array( null, '', '/', '/', '', false ),
			'equivalent reordered query'  => array( null, '/site', '/en/attachment/?b=2&a=hello+world', '/site/en/attachment/?a=hello%20world&b=2', '/en/attachment/?b=2&a=hello+world', false ),
			'query param removed'         => array( null, '/site', '/en/attachment/?b=2&a=hello+world', '/site/en/attachment/?a=hello%20world', '/en/attachment/?b=2&a=hello+world', '/site/en/attachment/?a=hello%20world' ),
			'query param changed'         => array( null, '/site', '/en/attachment/?b=2&a=hello+world', '/site/en/attachment/?a=changed&b=2', '/en/attachment/?b=2&a=hello+world', '/site/en/attachment/?a=changed&b=2' ),
			'destination fragment kept'   => array( null, '/site', '/en/exact-object?view=full', '/en/exact-object/?view=full#details', '/en/exact-object?view=full', '/site/en/exact-object/?view=full#details' ),
			'http implicit origin'        => array( 'http://public.example/site', '/site', '/en/exact-object', 'http://public.example/en/exact-object/', '/en/exact-object', 'http://public.example/site/en/exact-object/' ),
			'http explicit default port'  => array( 'http://public.example/site', '/site', '/en/exact-object', 'http://public.example:80/en/exact-object/?a=1#part', '/en/exact-object', 'http://public.example:80/site/en/exact-object/?a=1#part' ),
			'https explicit default port' => array( 'https://public.example/site', '/site', '/en/exact-object', 'https://public.example:443/en/exact-object/', '/en/exact-object', 'https://public.example:443/site/en/exact-object/' ),
			'cross scheme'                => array( 'https://public.example/site', '/site', '/en/exact-object', 'http://public.example/en/exact-object/', '/en/exact-object', 'http://public.example/en/exact-object/' ),
			'external host'               => array( 'https://public.example/site', '/site', '/en/exact-object', 'https://external.example/en/exact-object/', '/en/exact-object', 'https://external.example/en/exact-object/' ),
			'unexpected nondefault port'  => array( 'http://public.example/site', '/site', '/en/exact-object', 'http://public.example:8080/en/exact-object/', '/en/exact-object', 'http://public.example:8080/en/exact-object/' ),
			'matching nondefault port'    => array( 'http://public.example:8080/site', '/site', '/en/exact-object', 'http://public.example:8080/en/exact-object/', '/en/exact-object', 'http://public.example:8080/site/en/exact-object/' ),
			'missing nondefault port'     => array( 'http://public.example:8080/site', '/site', '/en/exact-object', 'http://public.example/en/exact-object/', '/en/exact-object', 'http://public.example/en/exact-object/' ),
			'root installation'           => array( 'https://public.example', '', '/en/exact-object', 'https://public.example/en/exact-object/?a=1#part', '/en/exact-object', 'https://public.example/en/exact-object/?a=1#part' ),
		);
	}

	/**
	 * @dataProvider language_detection_cases
	 */
	public function test_cookie_then_browser_then_default_selects_root_and_unprefixed_paths( ?string $cookie, string $accept_language, string $request_uri, string $expected_path, bool $expect_preference ): void {
		if ( null !== $cookie ) {
			$_COOKIE[ Preference_Cookie::NAME ] = $cookie;
		}
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $accept_language;
		$decision                        = $this->decision_for( $request_uri );
		self::assertSame( 302, $decision['status'] );
		self::assertSame( rtrim( (string) get_option( 'home' ), '/' ) . '/' . ltrim( $expected_path, '/' ), $decision['url'] );
		self::assertSame( $expect_preference, $decision['preference'] );
	}

	/** @return array<string, array{?string, string, string, string, bool}> */
	public static function language_detection_cases(): array {
		return array(
			'cookie wins over browser' => array( 'de', 'en-US', '/?a=1', '/de/?a=1', true ),
			'browser regional match'   => array( null, 'de-CH;q=0.9,en;q=0.8', '/services/?x=1', '/de/services/?x=1', true ),
			'default fallback'         => array( null, 'ja;q=1', '/services/', '/en/services/', true ),
		);
	}

	public function test_folder_context_resolves_duplicate_taxonomy_slugs_and_secondary_queries(): void {
		global $wpdb;

		$english = self::factory()->term->create( array_combine( array( 'taxonomy', 'name', 'slug' ), array( 'category', 'English shared', 'shared' ) ) );
		$this->set_term_language( $english, 'category', 'en' );
		$wpdb->insert( $wpdb->terms, array_combine( array( 'name', 'slug', 'term_group', 'language' ), array( 'German shared', 'shared', 0, 'de' ) ), array( '%s', '%s', '%d', '%s' ) );
		$german = (int) $wpdb->insert_id;
		$wpdb->insert( $wpdb->term_taxonomy, array_combine( array( 'term_id', 'taxonomy', 'description', 'parent', 'count' ), array( $german, 'category', '', 0, 0 ) ), array( '%d', '%s', '%s', '%d', '%d' ) );
		clean_term_cache( array( $english, $german ), 'category' );

		$post = self::factory()->post->create();
		$en_c = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de_c = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		foreach ( array( array( $en_c, 'en' ), array( $de_c, 'de' ) ) as list( $cid, $lang ) ) {
			$wpdb->update( $wpdb->comments, array( 'language' => $lang ), array( 'comment_ID' => $cid ) );
			clean_comment_cache( $cid );
		}

		flush_rewrite_rules( false );
		try {
			$this->go_to( '/de/?category_name=shared' );
			$queried = get_queried_object();
			self::assertInstanceOf( WP_Term::class, $queried );
			self::assertSame( $german, $queried->term_id );
			self::assertSame( array( $german ), get_terms( array_combine( array( 'taxonomy', 'slug', 'hide_empty', 'fields' ), array( 'category', 'shared', false, 'ids' ) ) ) );
			self::assertSame( array( $de_c ), ( new WP_Comment_Query() )->query( array( 'fields' => 'ids' ) ) );

			$this->go_to( '/en/?category_name=shared' );
			self::assertSame( $english, get_queried_object_id() );
			self::assertSame( array( $en_c ), ( new WP_Comment_Query() )->query( array( 'fields' => 'ids' ) ) );
		} finally {
			$this->go_to( '/en/' );
		}
	}

	public function test_frontend_families_redirect_and_excluded_paths_are_not_routed(): void {
		foreach ( array( '/missing/', '/parent/attachment/file/', '/books/', '/category/news/', '/search/query/', '/feed/', '/author/editor/', '/2026/07/', '/page/2/', '/?p=10&preview=true' ) as $path ) {
			$decision = $this->decision_for( $path );
			self::assertSame( 302, $decision['status'], $path );
			self::assertStringContainsString( '/en/', $decision['url'], $path );
		}
		foreach ( array( '/wp-admin/', '/wp-login.php', '/wp-json/wp/v2/posts', '/wp-cron.php', '/xmlrpc.php', '/robots.txt', '/wp-sitemap.xml', '/wp-content/themes/theme/app.js', '/wp-content/uploads/image', '/en/wp-sitemap.xml', '/?sitemap=index', '/?custom_sitemap_news=1', '/.well-known/change-password', '/llms.txt' ) as $path ) {
			self::assertNull( $this->decision_for( $path ), $path );
			self::assertNull( $this->router()->preference_language(), $path );
		}
	}

	public function test_cookie_is_written_only_for_an_eligible_active_frontend_folder(): void {
		$_SERVER['REQUEST_URI'] = '/en/services/';
		self::assertSame( 'en', $this->router()->preference_language() );
		$_COOKIE[ Preference_Cookie::NAME ] = 'en';
		self::assertNull( $this->router()->preference_language() );
		unset( $_COOKIE[ Preference_Cookie::NAME ] );

		$not_found         = new WP_Query();
		$not_found->is_404 = true;
		self::assertNull( $this->router()->preference_language( $not_found ) );

		$previous_query         = $GLOBALS['wp_query'] ?? null;
		$_SERVER['REQUEST_URI'] = '/en/missing-page/';
		$this->set_query_global( 'wp_query', $not_found );
		try {
			$this->router()->dispatch();
			self::assertArrayNotHasKey( Preference_Cookie::NAME, $_COOKIE );
		} finally {
			$this->set_query_global( 'wp_query', $previous_query );
		}

		$_SERVER['REQUEST_URI']          = '/';
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-CH,de;q=0.9';
		try {
			$this->with_filter(
				'wp_redirect',
				'__return_false',
				function (): void {
					$this->router()->dispatch();
					self::assertArrayNotHasKey( Preference_Cookie::NAME, $_COOKIE );
				}
			);
		} finally {
			unset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		}

		foreach ( array( '/fr/services/', '/en/wp-content/themes/theme/app.js' ) as $ineligible ) {
			$_SERVER['REQUEST_URI'] = $ineligible;
			self::assertNull( $this->router()->preference_language() );
		}
	}

	public function test_wrong_folder_redirects_exact_objects_and_valid_previews_while_blocking_crafted_ids(): void {
		$german  = $this->make_post( 'dienst', 'de' );
		$english = $this->make_post( 'service', 'en' );
		$draft   = $this->make_post( 'draft-de', 'de', 'post', 'draft' );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $german, $english ) ) );

		$query = $this->query_for_post( $german );
		self::assertInstanceOf( WP_Post::class, $query->get_queried_object() );
		self::assertTrue( $query->is_singular() );
		self::assertTrue( is_post_publicly_viewable( $query->get_queried_object() ) );

		$decision = $this->decision_for( '/en/?p=' . $german, $query );
		self::assertSame( 301, $decision['status'] );
		self::assertSame( pwmlang_get_exact_post_url( $german ), $decision['url'] );
		self::assertStringContainsString( '/de/dienst', $decision['url'] );
		self::assertStringNotContainsString( '/en/service', $decision['url'] );

		unset( $query->query_vars['p'] );
		self::assertNull( $this->decision_for( '/en/dienst/', $query ) );

		$filtered = $this->query_for_post( $german, false );
		$filtered->set_404();
		$decision = $this->decision_for( '/en/?p=' . $german, $filtered );
		self::assertSame( 301, $decision['status'] );
		self::assertSame( pwmlang_get_exact_post_url( $german ), $decision['url'] );

		$solo          = $this->make_post( 'solo-de', 'de' );
		$solo_filtered = $this->query_for_post( $solo, false );
		$solo_filtered->set_404();
		$solo_decision = $this->decision_for( '/en/?p=' . $solo, $solo_filtered );
		self::assertSame( 301, $solo_decision['status'] );
		self::assertSame( get_permalink( $solo ), $solo_decision['url'] );

		foreach ( array( array( '/en/services/?p=' . $draft, $this->query_for_post( $draft, false ) ), array( '/en/services/?p=' . $german, $this->query_for_post( $german ) ), array( '/en/?p=' . $draft, $this->query_for_post( $draft ) ) ) as list( $uri, $q ) ) {
			self::assertNull( $this->decision_for( $uri, $q ) );
		}

		$inactive = $this->query_for_post( $draft, false );
		$this->decision_for( '/fr/?p=' . $draft, $inactive );
		self::assertTrue( $inactive->is_404() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$nonce                 = wp_create_nonce( 'post_preview_' . $draft );
		$_GET['preview_id']    = (string) $draft;
		$_GET['preview_nonce'] = $nonce;
		try {
			$preview = $this->query_for_post( $draft, true, true );
			self::assertArrayNotHasKey( 'preview_id', $preview->query_vars );
			self::assertArrayNotHasKey( 'preview_nonce', $preview->query_vars );
			$preview_decision = $this->decision_for( '/en/?p=' . $draft . '&preview=true&preview_id=' . $draft . '&preview_nonce=' . $nonce, $preview );
			self::assertSame( 301, $preview_decision['status'] );
			self::assertStringContainsString( '/de/', $preview_decision['url'] );
		} finally {
			unset( $_GET['preview_id'], $_GET['preview_nonce'] );
		}
	}

	public function test_inactive_language_posts_and_terms_require_exact_edit_capability(): void {
		$post_id = $this->make_post( 'inactive-editor-object', 'fr' );
		$term_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'name' ), array( 'category', 'Private French' ) ) );
		$this->set_term_language( $term_id, 'category', 'fr' );
		$term = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $term );
		flush_rewrite_rules( false );

		$is_archive_404 = function (): bool {
			$q = new WP_Query();
			$this->decision_for( '/fr/category/news/', $q );
			return $q->is_404();
		};
		$is_term_404    = function () use ( $term ): bool {
			$q                 = new WP_Query();
			$q->queried_object = $term;
			$q->is_category    = true;
			$this->decision_for( '/fr/category/private-french/', $q );
			return $q->is_404();
		};

		self::assertTrue( $is_archive_404() );
		self::assertTrue( $is_term_404() );
		$this->go_to( '/fr/inactive-editor-object/' );
		self::assertTrue( is_404() );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		self::assertTrue( current_user_can( 'edit_post', $post_id ) );

		$query = $this->query_for_post( $post_id );
		$this->decision_for( '/fr/?p=' . $post_id, $query );
		self::assertFalse( $query->is_404() );
		$this->set_query_global( 'wp_query', $query );
		self::assertFalse( $this->router()->filter_canonical_redirect( get_permalink( $post_id ), home_url( '/fr/?p=' . $post_id ) ) );
		self::assertTrue( $is_archive_404() );

		$this->go_to( '/fr/inactive-editor-object/' );
		self::assertTrue( is_singular() );
		self::assertSame( $post_id, get_queried_object_id() );
		self::assertFalse( $is_term_404() );

		$deny_exact = static fn( array $caps, string $cap, int $uid, array $args ): array => 'edit_term' === $cap && $uid === $user_id && (int) ( $args[0] ?? 0 ) === $term_id ? array( 'do_not_allow' ) : $caps;
		$this->with_filter(
			'map_meta_cap',
			$deny_exact,
			static function () use ( $is_term_404 ): void {
				self::assertTrue( $is_term_404() );
			},
			10,
			4
		);
	}

	public function test_static_homepage_routes_translations_redirects_slug_and_404s_when_unlinked(): void {
		$english = $this->make_post( 'front-en', 'en', 'page' );
		$german  = $this->make_post( 'front-de', 'de', 'page' );
		$this->seed_post_group( array_combine( array( 'en', 'de' ), array( $english, $german ) ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $english );
		flush_rewrite_rules( false );

		$this->go_to( '/de/' );
		self::assertTrue( is_front_page() );
		self::assertTrue( is_singular( 'page' ) );
		self::assertSame( $german, get_queried_object_id() );

		$this->go_to( '/de/front-de/' );
		self::assertSame( $german, (int) get_option( 'page_on_front' ) );
		self::assertSame( $german, get_queried_object_id() );
		self::assertSame( home_url( '/de/' ), redirect_canonical( home_url( '/de/front-de/' ), false ) );

		$translations           = $this->translations();
		$_SERVER['REQUEST_URI'] = '/de/';
		$old_main_query         = $GLOBALS['wp_the_query'] ?? null;
		try {
			$query = new WP_Query();
			$this->set_query_global( 'wp_the_query', $query );
			$router = $this->router( $translations );
			$router->route_front_page( $query );
			self::assertSame( $german, $query->get( 'page_id' ) );
			self::assertTrue( $query->is_page() );
			self::assertSame( $german, $router->filter_front_page_id( $english ) );
			self::assertSame( $german, $router->filter_posts_page_id( $english ) );

			$translations->unlink( $german );
			$missing = new WP_Query();
			$this->set_query_global( 'wp_the_query', $missing );
			$unlinked = $this->router( $translations );
			$unlinked->route_front_page( $missing );
			self::assertTrue( $missing->get( '_pwmlang_missing_front_page' ) );
			$unlinked->decision( $missing );
			self::assertTrue( $missing->is_404() );
		} finally {
			$this->set_query_global( 'wp_the_query', $old_main_query );
		}
	}

	public function test_hierarchical_duplicate_slugs_resolve_with_constant_query_bound(): void {
		$this->make_post( 'shared-page', 'en', 'page' );
		$german = $this->publish_slug_in_language( 'shared-page', 'de' );
		self::assertSame( 'shared-page', get_post_field( 'post_name', $german ) );
		flush_rewrite_rules( false );

		try {
			$this->go_to( '/de/shared-page/' );
			self::assertTrue( is_page() );
			self::assertSame( $german, get_queried_object_id() );
		} finally {
			$this->go_to( '/en/' );
		}

		$english_parent = $this->make_post( 'bounded-parent', 'en', 'page' );
		$this->make_post( 'repeated-leaf', 'en', 'page', 'publish', $english_parent );
		for ( $index = 0; $index < 20; ++$index ) {
			$parent_id = $this->make_post( 'noise-parent-' . $index, 'de', 'page' );
			$this->make_post( 'repeated-leaf', 'de', 'page', 'publish', $parent_id );
		}
		$german_parent = $this->publish_slug_in_language( 'bounded-parent', 'de' );
		$german_leaf   = $this->publish_slug_in_language( 'repeated-leaf', 'de', $german_parent );
		self::assertSame( 'bounded-parent', get_post_field( 'post_name', $german_parent ) );
		self::assertSame( 'repeated-leaf', get_post_field( 'post_name', $german_leaf ) );
		wp_cache_flush();

		$captured = $this->count_queries( static fn(): WP_Query => new WP_Query( array_combine( array( 'pagename', 'language' ), array( 'bounded-parent/repeated-leaf', 'de' ) ) ) );
		self::assertSame( $german_leaf, $captured['result']->get_queried_object_id() );
		self::assertLessThanOrEqual( 20, $captured['count'], 'Hierarchical resolution must not query once per leaf collision.' );
	}

	public function test_plain_permalinks_segment_conflicts_and_bounded_conflict_scan(): void {
		global $wpdb;

		update_option( 'permalink_structure', '' );
		self::assertNull( $this->decision_for( '/services/' ) );
		self::assertSame( array( 'existing', 'language' ), $this->manager()->query_vars( array( 'existing' ) ) );

		update_option( 'permalink_structure', '/%postname%/' );
		$this->make_post( 'de', null, 'page' );
		self::assertTrue( $this->manager()->has_first_segment_conflict( 'de' ) );
		self::assertFalse( $this->manager()->allow_activation( true, 'de' ) );

		update_option( 'permalink_structure', '/%category%/%postname%.html' );
		$category = self::factory()->category->create( array( 'slug' => 'fr' ) );
		$post     = $this->make_post( 'article', 'en' );
		$this->set_term_language( $category, 'category', 'en' );
		wp_set_post_categories( $post, array( $category ) );
		self::assertStringContainsString( '/en/fr/article.html', get_permalink( $post ) );
		self::assertTrue( $this->manager()->has_first_segment_conflict( 'fr' ) );

		update_option( 'permalink_structure', '/%postname%/' );
		self::factory()->post->create_many( 30, array_combine( array( 'post_status', 'post_type' ), array( 'publish', 'post' ) ) );
		$this->make_post( 'zz' );
		$captured = $this->count_queries( fn(): bool => $this->manager()->has_first_segment_conflict( 'zz' ) );
		self::assertTrue( $captured['result'] );

		$queries = array_values( array_filter( $captured['queries'], static fn( string $q ): bool => str_starts_with( ltrim( $q ), 'SELECT' ) && ( str_contains( $q, $wpdb->posts ) || str_contains( $q, $wpdb->terms ) ) ) );
		self::assertNotEmpty( $queries );
		self::assertLessThanOrEqual( 4, count( $queries ), implode( "\n", $queries ) );
		foreach ( $queries as $query ) {
			self::assertMatchesRegularExpression( '/LIMIT\\s+(?:0,\\s*)?1\\b/i', $query, $query );
		}
	}

	/**
	 * @dataProvider provide_conflicting_language_mutations
	 * @param callable(Test_Language_Runtime): void $mutation Language mutation expected to be rejected.
	 */
	public function test_conflicting_language_mutations_are_rejected_by_the_activation_guard( string $post_type, string $slug, callable $mutation ): void {
		$this->make_post( $slug, null, $post_type );
		$this->with_filter(
			'pwmlang_allow_language_activation',
			array( $this->manager(), 'allow_activation' ),
			function () use ( $mutation ): void {
				$this->expectException( DomainException::class );
				$mutation( Test_Service_Factory::languages() );
			},
			PHP_INT_MAX,
			2
		);
	}

	/** @return array<string, array{0: string, 1: string, 2: callable(Test_Language_Runtime): void}> */
	public static function provide_conflicting_language_mutations(): array {
		return array(
			'activate_existing_inactive' => array( 'page', 'fr', static fn( Test_Language_Runtime $r ) => $r->commands->activate( 'fr', true ) ),
			'plan_active_code_change'    => array( 'post', 'it', static fn( Test_Language_Runtime $r ) => $r->mutations->plan_code_change( 'de', 'it' ) ),
			'add_active_language'        => array( 'post', 'it', static fn( Test_Language_Runtime $r ) => $r->commands->add( self::language( 'it', 'it_IT', 'IT', 'IT', position: 3, flag: '' ) ) ),
		);
	}

	public function test_staged_code_change_and_filtered_excluded_paths(): void {
		Test_Service_Factory::languages()->mutations->plan_code_change( 'de', 'it' );
		$router = $this->router();
		foreach ( array( array( '/de/services/', 'de' ), array( '/it/services/', null ) ) as list( $uri, $expected ) ) {
			$wp                     = new WP();
			$_SERVER['REQUEST_URI'] = $uri;
			$router->parse_request( $wp );
			self::assertSame( $expected, $wp->query_vars['language'] ?? null );
		}

		self::assertNotNull( $this->decision_for( '/BingSiteAuth.xml' ) );
		$filter = static fn( array $paths ): array => array_merge( $paths, array( '/BingSiteAuth.xml', '#^google[a-z0-9]+\.html$#i', '/abcdef1234567890abcdef1234567890.txt' ) );
		$this->with_filter(
			'pwmlang_excluded_paths',
			$filter,
			function (): void {
				foreach ( array( '/BingSiteAuth.xml', '/googleabc123.html', '/abcdef1234567890abcdef1234567890.txt' ) as $path ) {
					self::assertNull( $this->decision_for( $path ) );
				}
			}
		);
	}

	public function test_request_context_eligible_respects_late_registered_excluded_paths_filter(): void {
		$registry               = Test_Service_Factory::languages();
		$paths                  = new Language_Path( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/wp-content/uploads' );
		$context                = new Request_Context( $registry->catalog, $this->manager( $registry ), $paths );
		$early                  = static fn( array $excluded ): array => array_merge( $excluded, array( '/early-exclude' ) );
		$late                   = static fn( array $excluded ): array => array_merge( $excluded, array( '/late-exclude' ) );
		$_SERVER['REQUEST_URI'] = '/late-exclude';

		add_filter( 'pwmlang_excluded_paths', $early, 10, 1 );
		try {
			self::assertTrue( $context->eligible() );
			add_filter( 'pwmlang_excluded_paths', $late, 20, 1 );
			self::assertFalse( $context->eligible() );
		} finally {
			remove_filter( 'pwmlang_excluded_paths', $late, 20 );
			remove_filter( 'pwmlang_excluded_paths', $early, 10 );
		}
	}

	public function test_rewrite_flush_fingerprint_and_settings_change_shutdown_refresh(): void {
		delete_option( 'pwmlang_rewrite_fingerprint' );
		$this->with_rewrite_spy(
			function ( object $spy ): void {
				$manager  = $this->manager();
				$callback = array( $manager, 'flush_pending_settings_change' );
				$manager->maybe_flush();
				$manager->maybe_flush();
				self::assertSame( 1, $spy->flushes );

				update_option( 'permalink_structure', '/%year%/%postname%/' );
				$manager->maybe_flush();
				self::assertSame( 2, $spy->flushes );

				Test_Service_Factory::languages()->commands->reorder( array( 'de', 'fr', 'en' ) );
				$manager->maybe_flush();
				self::assertSame( 2, $spy->flushes );

				$manager->register_hooks();
				$fingerprint = (string) get_option( 'pwmlang_rewrite_fingerprint', '' );
				update_option( 'blogdescription', 'Unrelated option change' );
				self::assertFalse( has_action( 'shutdown', $callback ) );

				$settings                    = get_option( Test_Language_Runtime::OPTION );
				$settings['languages']['it'] = self::language( 'it', 'it_IT', 'IT', 'IT', position: 3, active: false, flag: '' );
				update_option( Test_Language_Runtime::OPTION, $settings );
				self::assertSame( 2, $spy->flushes );
				self::assertNotFalse( has_action( 'shutdown', $callback ) );

				$manager->flush_pending_settings_change();
				self::assertSame( 3, $spy->flushes );
				self::assertNotSame( $fingerprint, (string) get_option( 'pwmlang_rewrite_fingerprint', '' ) );
				self::assertFalse( has_action( 'shutdown', $callback ) );

				$manager->flush_pending_settings_change();
				self::assertSame( 3, $spy->flushes );
			}
		);
	}

	private function make_post( string $slug, ?string $language = null, string $type = 'post', string $status = 'publish', int $parent_id = 0 ): int {
		$args = array_combine( array( 'post_type', 'post_status', 'post_name' ), array( $type, $status, $slug ) );
		if ( 0 < $parent_id ) {
			$args['post_parent'] = $parent_id;
		}
		$post_id = self::factory()->post->create( $args );
		if ( null !== $language ) {
			$this->set_post_language( $post_id, $language );
		}
		if ( 0 < $parent_id ) {
			wp_update_post( array_combine( array( 'ID', 'post_parent' ), array( $post_id, $parent_id ) ) );
		}
		return $post_id;
	}

	private function publish_slug_in_language( string $slug, string $language, int $parent_id = 0 ): int {
		$post_id = $this->make_post( 'temporary-' . $slug, $language, 'page', 'draft', $parent_id );
		$update  = array_combine( array( 'ID', 'post_status', 'post_name' ), array( $post_id, 'publish', $slug ) );
		if ( 0 < $parent_id ) {
			$update['post_parent'] = $parent_id;
		}
		wp_update_post( $update );
		return $post_id;
	}

	/**
	 * @param callable(object): void     $callback   Callback receiving the WP_Rewrite spy.
	 * @param array<string, string>|null $core_rules Optional core rules for generating rules on flush.
	 */
	private function with_rewrite_spy( callable $callback, ?array $core_rules = null ): void {
		global $wp_rewrite;

		$original = $wp_rewrite;
		$spy      = new class( $core_rules ) extends WP_Rewrite {
			public int $flushes = 0;
			/** @var array<string, string> */
			public array $generated = array();
			/** @param array<string, string>|null $core Core rewrite rules. */
			public function __construct( private ?array $core ) {}
			public function flush_rules( $hard = true ): void {
				unset( $hard );
				++$this->flushes;
				if ( null !== $this->core ) {
					$this->generated = apply_filters( 'rewrite_rules_array', $this->core );
				}
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps WP_Rewrite with spy during flush verification.
		$wp_rewrite = $spy;
		try {
			$callback( $spy );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores WP_Rewrite after flush verification.
			$wp_rewrite = $original;
			delete_option( 'pwmlang_rewrite_fingerprint' );
		}
	}

	private function set_query_global( string $name, mixed $query ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates active WP_Query global for routing test.
		$GLOBALS[ $name ] = $query;
	}

	private function query_for_post( int $post_id, bool $with_queried_object = true, bool $preview = false ): WP_Query {
		$query                  = new WP_Query();
		$query->query_vars['p'] = $post_id;
		if ( $with_queried_object ) {
			$query->queried_object = get_post( $post_id );
			$query->is_singular    = true;
			$query->is_preview     = $preview;
			$query->is_single      = ! $preview;
		}
		return $query;
	}

	private function home_origin(): string {
		$home = wp_parse_url( (string) get_option( 'home' ) );
		return (string) ( $home['scheme'] ?? 'http' ) . '://' . (string) ( $home['host'] ?? 'example.org' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
	}

	/** @return array<string, mixed>|null */
	private function decision_for( string $uri, ?WP_Query $query = null ): ?array {
		$_SERVER['REQUEST_URI'] = $uri;
		return $this->router()->decision( $query );
	}

	private function router( ?Post_Translations $translations = null, ?Language_Path $paths = null ): Request_Router {
		$registry       = Test_Service_Factory::languages();
		$translations ??= $this->translations();
		$paths        ??= new Language_Path( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/wp-content/uploads' );
		return Request_Router_Test_Factory::create( $registry->catalog, $this->manager( $registry ), $paths, new Canonical_Redirect_Policy( $paths ), new Browser_Language_Parser(), new Preference_Cookie(), $translations, Test_Service_Factory::modes(), new Scoped_Context( new Language_Context( 'en', false, 'default' ) ), static fn( WP_Post $post ): string => pwmlang_get_exact_post_url( $post->ID ) );
	}

	private function translations(): Post_Translations {
		$registry = Test_Service_Factory::languages();
		return Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $registry->catalog, $registry->availability, new Cache_Versions() );
	}

	private function manager( ?Test_Language_Runtime $registry = null ): Rewrite_Manager {
		$registry ??= Test_Service_Factory::languages();
		return new Rewrite_Manager( $registry->catalog, Test_Service_Factory::modes(), Test_Service_Factory::database() );
	}
}
