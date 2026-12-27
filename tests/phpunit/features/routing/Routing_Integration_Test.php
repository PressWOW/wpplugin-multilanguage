<?php
/**
 * Folder routing integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Routing_Integration_Test extends WP_UnitTestCase {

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
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'          => array(
					'en' => $this->language( 'en', 'en_US', true, 0 ),
					'de' => $this->language( 'de', 'de_DE', true, 1 ),
					'fr' => $this->language( 'fr', 'fr_FR', false, 2 ),
				),
				'default_language'   => 'en',
				'post_type_modes' => array(
					'post' => 'linked',
					'page' => 'linked',
				),
				'taxonomy_modes' => array( 'category' => 'linked' ),
			),
			false
		);
		unset( $_COOKIE[ Preference_Cookie::NAME ], $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		$_SERVER['REQUEST_URI'] = '/';
		wp_set_current_user( 0 );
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
		delete_option( Test_Language_Runtime::OPTION );
		unset( $_COOKIE[ Preference_Cookie::NAME ], $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_rewrites_prefix_every_core_family_and_keep_unprefixed_rules(): void {
		$manager = $this->manager();
		$rules   = $manager->prefix_rules(
			array(
				'category/(.+?)/?$'                   => 'index.php?category_name=$matches[1]',
				'search/(.+?)/?$'                     => 'index.php?s=$matches[1]',
				'feed/(feed|rdf)/?$'                  => 'index.php?feed=$matches[1]',
				'author/([^/]+)/page/?([0-9]{1,})/?$' => 'index.php?author_name=$matches[1]&paged=$matches[2]',
				'(.?.+?)/attachment/(.+?)/?$'         => 'index.php?attachment=$matches[2]',
			)
		);

		self::assertSame( 'index.php?language=$matches[1]', $rules['^(en|de|fr)/?$'] );
		self::assertSame(
			'index.php?category_name=$matches[2]&language=$matches[1]',
			$rules['^(en|de|fr)/category/(.+?)/?$']
		);
		self::assertArrayHasKey( 'search/(.+?)/?$', $rules );
		self::assertArrayHasKey( '^(en|de|fr)/feed/(feed|rdf)/?$', $rules );
		self::assertStringContainsString( 'paged=$matches[3]', $rules['^(en|de|fr)/author/([^/]+)/page/?([0-9]{1,})/?$'] );
		self::assertStringContainsString( 'attachment=$matches[3]', $rules['^(en|de|fr)/(.?.+?)/attachment/(.+?)/?$'] );
		self::assertArrayNotHasKey(
			'^(en|de|fr)/wp-sitemap\\.xml$',
			$manager->prefix_rules( array( 'wp-sitemap\\.xml$' => 'index.php?sitemap=index' ) )
		);
		$presswow_seo_rules = $manager->prefix_rules(
			array(
				'^video-sitemap\\.xml$'          => 'index.php?pwseo_video_sitemap=1',
				'^news-sitemap\\.xml$'           => 'index.php?pwseo_news_sitemap=1',
				'^pwseo-sitemap-([a-z]+)\\.xsl$' => 'index.php?pwseo_sitemap_xsl=$matches[1]',
				'^catalog-sitemap\\.xml$'        => 'index.php?acme_catalog_sitemap=1',
				'^sitemap-news/(.+?)/?$'         => 'index.php?post_type=news&name=$matches[1]',
				'^robots-guide/(.+?)/?$'         => 'index.php?taxonomy=guide&term=$matches[1]',
			)
		);
		self::assertArrayNotHasKey( '^(en|de|fr)/video-sitemap\\.xml$', $presswow_seo_rules );
		self::assertArrayNotHasKey( '^(en|de|fr)/news-sitemap\\.xml$', $presswow_seo_rules );
		self::assertArrayNotHasKey( '^(en|de|fr)/pwseo-sitemap-([a-z]+)\\.xsl$', $presswow_seo_rules );
		self::assertArrayNotHasKey( '^(en|de|fr)/catalog-sitemap\\.xml$', $presswow_seo_rules );
		self::assertArrayHasKey( '^(en|de|fr)/sitemap-news/(.+?)/?$', $presswow_seo_rules );
		self::assertArrayHasKey( '^(en|de|fr)/robots-guide/(.+?)/?$', $presswow_seo_rules );
		$keyword_rules = $manager->prefix_rules(
			array(
				'sitemap-news/(.+?)/?$' => 'index.php?post_type=news&name=$matches[1]',
				'robots-guide/(.+?)/?$' => 'index.php?taxonomy=guide&term=$matches[1]',
			)
		);
		self::assertArrayHasKey( '^(en|de|fr)/sitemap-news/(.+?)/?$', $keyword_rules );
		self::assertArrayHasKey( '^(en|de|fr)/robots-guide/(.+?)/?$', $keyword_rules );
		self::assertArrayNotHasKey(
			'^(en|de|fr)/.*wp-feed\\.php$',
			$manager->prefix_rules( array( '.*wp-feed\\.php$' => 'index.php?feed=old' ) )
		);
	}

	public function test_plugin_lifecycle_suspends_and_restores_language_rule_generation(): void {
		global $wp_rewrite;

		$manager  = $this->manager();
		$core     = array( 'sample/?$' => 'index.php?pagename=sample' );
		$original = $wp_rewrite;
		$spy      = new class( $core ) extends WP_Rewrite {
			/**
			 * Rules generated during the most recent flush.
			 *
			 * @var array<string, string>
			 */
			public array $generated = array();

			/**
			 * @param array<string, string> $core Core rewrite rules.
			 */
			public function __construct( private array $core ) {}

			public function flush_rules( $hard = true ): void {
				unset( $hard );
				$this->generated = apply_filters( 'rewrite_rules_array', $this->core );
			}
		};

		add_filter( 'rewrite_rules_array', array( $manager, 'prefix_rules' ), 20 );
		$wp_rewrite = $spy;
		try {
			pwmlang_deactivate();
			self::assertSame( 'index.php?error=404', $spy->generated['^(en|de|fr)(?:/.*)?$'] );
			self::assertSame( 'index.php?pagename=sample', $spy->generated['sample/?$'] );

			pwmlang_activate();
			self::assertArrayHasKey( '^(en|de|fr)/sample/?$', $spy->generated );
		} finally {
			$wp_rewrite = $original;
			remove_filter( 'rewrite_rules_array', array( $manager, 'prefix_rules' ), 20 );
			Rewrite_Manager::resume_prefixing();
		}
	}

	public function test_retired_language_folder_never_redirects_or_uses_core_canonical_guessing(): void {
		$settings                           = get_option( Test_Language_Runtime::OPTION );
		$settings['retired_language_codes'] = array( 'it' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$_SERVER['REQUEST_URI'] = '/it/sample/';
		$query                  = new WP_Query();

		self::assertNull( $this->router()->decision( $query ) );
		self::assertTrue( $query->is_404() );

		self::assertFalse(
			$this->router()->filter_canonical_redirect(
				home_url( '/en/sample/' ),
				home_url( '/it/sample/' )
			)
		);
	}

	public function test_active_wrong_folder_404_never_uses_core_cross_language_guessing(): void {
		$_SERVER['REQUEST_URI'] = '/de/english-only/';
		$query                  = new WP_Query();
		$query->set_404();
		$GLOBALS['wp_query'] = $query;

		self::assertFalse(
			$this->router()->filter_canonical_redirect(
				home_url( '/en/english-only/' ),
				home_url( '/de/english-only/' )
			)
		);
	}

	public function test_core_canonical_self_redirect_is_suppressed(): void {
		$_SERVER['REQUEST_URI'] = '/de/attachment/';
		$url                    = home_url( '/de/attachment/' );

		self::assertFalse( $this->router()->filter_canonical_redirect( $url, $url ) );

		$query                = new WP_Query();
		$query->is_attachment = true;
		$GLOBALS['wp_query']  = $query;
		self::assertFalse(
			$this->router()->filter_canonical_redirect(
				'https://mapped.example/de/attachment/',
				untrailingslashit( $url )
			)
		);
		self::assertFalse(
			$this->router()->filter_old_slug_redirect(
				'https://mapped.example/de/attachment/'
			)
		);
		self::assertSame(
			'https://mapped.example/de/current-attachment/',
			$this->router()->filter_old_slug_redirect(
				'https://mapped.example/de/current-attachment/'
			)
		);
	}

	public function test_core_canonical_redirects_use_the_public_home_path_when_the_proxy_strips_it(): void {
		$router = $this->router( paths: new Language_Path( '/site' ) );
		$home   = wp_parse_url( (string) get_option( 'home' ) );
		$origin = (string) ( $home['scheme'] ?? 'http' ) . '://' . (string) ( $home['host'] ?? 'example.org' )
		. ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		$_SERVER['REQUEST_URI'] = '/en/exact-object';
		self::assertSame(
			$origin . '/site/en/exact-object/',
			$router->filter_canonical_redirect(
				$origin . '/en/exact-object/',
				$origin . '/en/exact-object'
			)
		);

		$_SERVER['REQUEST_URI'] = '/en/';
		self::assertFalse(
			$router->filter_canonical_redirect(
				$origin . '/site/en/',
				$origin . '/en/'
			)
		);
	}

	public function test_subdirectory_root_slash_redirect_uses_the_raw_request_path(): void {
		$router = $this->router( paths: new Language_Path( '/site' ) );
		$home   = wp_parse_url( (string) get_option( 'home' ) );
		$origin = (string) ( $home['scheme'] ?? 'http' ) . '://' . (string) ( $home['host'] ?? 'example.org' )
		. ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		$_SERVER['REQUEST_URI'] = '/site';
		self::assertSame(
			$origin . '/site/',
			$router->filter_canonical_redirect( $origin . '/site/', $origin . '/site' )
		);

		$_SERVER['REQUEST_URI'] = '/site/';
		self::assertFalse(
			$router->filter_canonical_redirect( $origin . '/site/', $origin . '/site' )
		);

		$root_router            = $this->router( paths: new Language_Path() );
		$_SERVER['REQUEST_URI'] = '/';
		self::assertFalse(
			$root_router->filter_canonical_redirect( $origin . '/', $origin )
		);
	}

	public function test_canonical_self_redirect_uses_query_semantics_and_retains_destination_fragments(): void {
		$router = $this->router( paths: new Language_Path( '/site' ) );
		$home   = wp_parse_url( (string) get_option( 'home' ) );
		$origin = (string) ( $home['scheme'] ?? 'http' ) . '://' . (string) ( $home['host'] ?? 'example.org' )
		. ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );

		$_SERVER['REQUEST_URI'] = '/en/attachment/?b=2&a=hello+world';
		self::assertFalse(
			$router->filter_canonical_redirect(
				$origin . '/site/en/attachment/?a=hello%20world&b=2',
				$origin . '/en/attachment/?b=2&a=hello+world'
			),
			'Reordered and equivalently encoded arguments describe the same request.'
		);
		self::assertSame(
			$origin . '/site/en/attachment/?a=hello%20world',
			$router->filter_canonical_redirect(
				$origin . '/site/en/attachment/?a=hello%20world',
				$origin . '/en/attachment/?b=2&a=hello+world'
			),
			'Core query removal must not be suppressed as a path-only self redirect.'
		);
		self::assertSame(
			$origin . '/site/en/attachment/?a=changed&b=2',
			$router->filter_canonical_redirect(
				$origin . '/site/en/attachment/?a=changed&b=2',
				$origin . '/en/attachment/?b=2&a=hello+world'
			),
			'Core query changes must not be suppressed as a path-only self redirect.'
		);

		$_SERVER['REQUEST_URI'] = '/en/exact-object?view=full';
		self::assertSame(
			$origin . '/site/en/exact-object/?view=full#details',
			$router->filter_canonical_redirect(
				$origin . '/en/exact-object/?view=full#details',
				$origin . '/en/exact-object?view=full'
			),
			'Fragments never reach the request URI, but a canonical destination fragment must survive path repair.'
		);
	}

	/**
	 * @dataProvider public_canonical_origin_cases
	 */
	public function test_public_canonical_path_repair_requires_the_configured_effective_origin(
		string $home,
		string $home_path,
		string $redirect,
		string $expected
	): void {
		$home_filter = static fn(): string => $home;
		add_filter( 'pre_option_home', $home_filter );
		$_SERVER['REQUEST_URI'] = '/en/exact-object';
		try {
			self::assertSame(
				$expected,
				$this->router( paths: new Language_Path( $home_path ) )->filter_canonical_redirect(
					$redirect,
					$home . '/en/exact-object'
				)
			);
		} finally {
			remove_filter( 'pre_option_home', $home_filter );
		}
	}

	/**
	 * @return array<string, array{string, string, string, string}>
	 */
	public function public_canonical_origin_cases(): array {
		return array(
			'http implicit origin'        => array(
				'http://public.example/site',
				'/site',
				'http://public.example/en/exact-object/',
				'http://public.example/site/en/exact-object/',
			),
			'http explicit default port'  => array(
				'http://public.example/site',
				'/site',
				'http://public.example:80/en/exact-object/?a=1#part',
				'http://public.example:80/site/en/exact-object/?a=1#part',
			),
			'https explicit default port' => array(
				'https://public.example/site',
				'/site',
				'https://public.example:443/en/exact-object/',
				'https://public.example:443/site/en/exact-object/',
			),
			'cross scheme'                => array(
				'https://public.example/site',
				'/site',
				'http://public.example/en/exact-object/',
				'http://public.example/en/exact-object/',
			),
			'external host'               => array(
				'https://public.example/site',
				'/site',
				'https://external.example/en/exact-object/',
				'https://external.example/en/exact-object/',
			),
			'unexpected nondefault port'  => array(
				'http://public.example/site',
				'/site',
				'http://public.example:8080/en/exact-object/',
				'http://public.example:8080/en/exact-object/',
			),
			'matching nondefault port'    => array(
				'http://public.example:8080/site',
				'/site',
				'http://public.example:8080/en/exact-object/',
				'http://public.example:8080/site/en/exact-object/',
			),
			'missing nondefault port'     => array(
				'http://public.example:8080/site',
				'/site',
				'http://public.example/en/exact-object/',
				'http://public.example/en/exact-object/',
			),
			'root installation'           => array(
				'https://public.example',
				'',
				'https://public.example/en/exact-object/?a=1#part',
				'https://public.example/en/exact-object/?a=1#part',
			),
		);
	}

	public function test_cookie_then_browser_then_default_selects_root_and_unprefixed_paths(): void {
		$_COOKIE[ Preference_Cookie::NAME ] = 'de';
		$_SERVER['HTTP_ACCEPT_LANGUAGE']    = 'en-US';
		self::assertSame( $this->unfiltered_home_url( '/de/?a=1' ), $this->decision_for( '/?a=1' )['url'] );

		unset( $_COOKIE[ Preference_Cookie::NAME ] );
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-CH;q=0.9,en;q=0.8';
		self::assertSame( $this->unfiltered_home_url( '/de/services/?x=1' ), $this->decision_for( '/services/?x=1' )['url'] );

		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'ja;q=1';
		self::assertSame( $this->unfiltered_home_url( '/en/services/' ), $this->decision_for( '/services/' )['url'] );
		self::assertSame( 302, $this->decision_for( '/services/' )['status'] );
		self::assertTrue( $this->decision_for( '/services/' )['preference'] );
	}

	public function test_folder_context_resolves_duplicate_taxonomy_slugs_and_secondary_queries(): void {
		global $wpdb;

		$english = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'English shared',
				'slug'     => 'shared',
			)
		);
		$this->set_term_language( $english, 'en' );
		$wpdb->insert(
			$wpdb->terms,
			array(
				'name'       => 'German shared',
				'slug'       => 'shared',
				'term_group' => 0,
				'language'   => 'de',
			),
			array( '%s', '%s', '%d', '%s' )
		);
		$german = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => $german,
				'taxonomy'    => 'category',
				'description' => '',
				'parent'      => 0,
				'count'       => 0,
			),
			array( '%d', '%s', '%s', '%d', '%d' )
		);
		clean_term_cache( array( $english, $german ), 'category' );

		$post            = self::factory()->post->create();
		$english_comment = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$german_comment  = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $english_comment, 'en' );
		$this->set_comment_language( $german_comment, 'de' );

		flush_rewrite_rules( false );
		try {
			$this->go_to( '/de/?category_name=shared' );
			$queried = get_queried_object();
			self::assertInstanceOf( WP_Term::class, $queried );
			self::assertSame( $german, $queried->term_id );
			self::assertSame(
				array( $german ),
				get_terms(
					array(
						'taxonomy'   => 'category',
						'slug'       => 'shared',
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			);
			self::assertSame(
				array( $german_comment ),
				( new WP_Comment_Query() )->query( array( 'fields' => 'ids' ) )
			);
			$this->go_to( '/en/?category_name=shared' );
			self::assertSame( $english, get_queried_object_id() );
			self::assertSame(
				array( $english_comment ),
				( new WP_Comment_Query() )->query( array( 'fields' => 'ids' ) )
			);
		} finally {
			$this->go_to( '/en/' );
		}
	}

	/**
	 * @dataProvider frontend_families
	 */
	public function test_unprefixed_frontend_families_redirect_before_existence( string $path ): void {
		$decision = $this->decision_for( $path );

		self::assertSame( 302, $decision['status'] );
		self::assertStringContainsString( '/en/', $decision['url'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function frontend_families(): array {
		return array(
			'singular'   => array( '/missing/' ),
			'attachment' => array( '/parent/attachment/file/' ),
			'archive'    => array( '/books/' ),
			'taxonomy'   => array( '/category/news/' ),
			'search'     => array( '/search/query/' ),
			'feed'       => array( '/feed/' ),
			'author'     => array( '/author/editor/' ),
			'date'       => array( '/2026/07/' ),
			'pagination' => array( '/page/2/' ),
			'preview'    => array( '/?p=10&preview=true' ),
		);
	}

	/**
	 * @dataProvider excluded_requests
	 */
	public function test_infrastructure_and_static_requests_are_not_routed( string $path ): void {
		self::assertNull( $this->decision_for( $path ) );
		self::assertNull( $this->router()->preference_language() );
	}

	public function test_cookie_is_written_only_for_an_eligible_active_frontend_folder(): void {
		global $wp_query;

		$_SERVER['REQUEST_URI'] = '/en/services/';
		self::assertSame( 'en', $this->router()->preference_language() );

		$_COOKIE[ Preference_Cookie::NAME ] = 'en';
		self::assertNull( $this->router()->preference_language() );
		unset( $_COOKIE[ Preference_Cookie::NAME ] );

		$not_found         = new WP_Query();
		$not_found->is_404 = true;
		self::assertNull( $this->router()->preference_language( $not_found ) );

		$previous_query        = $wp_query;
		$wp_query              = $not_found;
		$_SERVER['REQUEST_URI'] = '/en/missing-page/';
		try {
			$this->router()->dispatch();
			self::assertArrayNotHasKey( Preference_Cookie::NAME, $_COOKIE );
		} finally {
			$wp_query = $previous_query;
		}

		add_filter( 'wp_redirect', '__return_false' );
		$_SERVER['REQUEST_URI']             = '/';
		$_SERVER['HTTP_ACCEPT_LANGUAGE']    = 'de-CH,de;q=0.9';
		try {
			$this->router()->dispatch();
			self::assertArrayNotHasKey( Preference_Cookie::NAME, $_COOKIE );
		} finally {
			remove_filter( 'wp_redirect', '__return_false' );
			unset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
		}

		$_SERVER['REQUEST_URI'] = '/fr/services/';
		self::assertNull( $this->router()->preference_language() );

		$_SERVER['REQUEST_URI'] = '/en/wp-content/themes/theme/app.js';
		self::assertNull( $this->router()->preference_language() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function excluded_requests(): array {
		return array(
			'admin'             => array( '/wp-admin/' ),
			'login'             => array( '/wp-login.php' ),
			'rest'              => array( '/wp-json/wp/v2/posts' ),
			'cron'              => array( '/wp-cron.php' ),
			'xmlrpc'            => array( '/xmlrpc.php' ),
			'robots'            => array( '/robots.txt' ),
			'sitemap'           => array( '/wp-sitemap.xml' ),
			'static'            => array( '/wp-content/themes/theme/app.js' ),
			'upload'            => array( '/wp-content/uploads/image' ),
			'prefixed sitemap'  => array( '/en/wp-sitemap.xml' ),
			'query sitemap'     => array( '/?sitemap=index' ),
			'query sitemap key' => array( '/?custom_sitemap_news=1' ),
		);
	}

	public function test_wrong_folder_redirects_only_an_independently_identified_object(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'service',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post_id, 'de' );
		$query                  = new WP_Query();
		$query->query_vars['p'] = $post_id;
		$query->queried_object  = get_post( $post_id );
		$query->is_single       = true;
		$query->is_singular     = true;
		self::assertInstanceOf( WP_Post::class, $query->get_queried_object() );
		self::assertTrue( $query->is_singular() );
		self::assertTrue( is_post_publicly_viewable( $query->get_queried_object() ) );

		$decision = $this->decision_for( '/en/?p=' . $post_id, $query );
		self::assertSame( 301, $decision['status'] );
		self::assertSame( get_permalink( $post_id ), $decision['url'] );

		unset( $query->query_vars['p'] );
		self::assertNull( $this->decision_for( '/en/service/', $query ) );

		$filtered                  = new WP_Query();
		$filtered->query_vars['p'] = $post_id;
		$filtered->set_404();
		$decision = $this->decision_for( '/en/?p=' . $post_id, $filtered );
		self::assertSame( 301, $decision['status'] );
		self::assertSame( get_permalink( $post_id ), $decision['url'] );
	}

	public function test_grouped_exact_id_wrong_folder_redirects_to_its_own_language_canonical(): void {
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'dienst',
				'post_status' => 'publish',
			)
		);
		$english = self::factory()->post->create(
			array(
				'post_name'   => 'service',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $german, 'de' );
		$this->set_post_language( $english, 'en' );
		$translations = $this->translations();
		$translations->attach( $german, 'de' );
		$translations->attach( $english, 'en', $german );

		$query                  = new WP_Query();
		$query->query_vars['p'] = $german;
		$query->queried_object  = get_post( $german );
		$query->is_single       = true;
		$query->is_singular     = true;

		$decision = $this->decision_for( '/en/?p=' . $german, $query );
		self::assertSame( 301, $decision['status'] );
		self::assertSame( pwmlang_get_exact_post_url( $german ), $decision['url'] );
		self::assertStringContainsString( '/de/dienst', $decision['url'] );
		self::assertStringNotContainsString( '/en/service', $decision['url'] );
	}

	public function test_crafted_ids_and_unreadable_objects_never_trigger_redirects_or_inactive_access(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $draft, 'de' );

		$crafted                  = new WP_Query();
		$crafted->query_vars['p'] = $draft;
		self::assertNull( $this->decision_for( '/en/services/?p=' . $draft, $crafted ) );

		$public = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $public, 'de' );
		$crafted_public                  = new WP_Query();
		$crafted_public->query_vars['p'] = $public;
		$crafted_public->queried_object  = get_post( $public );
		$crafted_public->is_singular     = true;
		self::assertNull( $this->decision_for( '/en/services/?p=' . $public, $crafted_public ) );

		$unreadable                  = new WP_Query();
		$unreadable->query_vars['p'] = $draft;
		$unreadable->queried_object  = get_post( $draft );
		$unreadable->is_single       = true;
		$unreadable->is_singular     = true;
		self::assertNull( $this->decision_for( '/en/?p=' . $draft, $unreadable ) );

		$inactive                  = new WP_Query();
		$inactive->query_vars['p'] = $draft;
		$this->decision_for( '/fr/?p=' . $draft, $inactive );
		self::assertTrue( $inactive->is_404() );
	}

	public function test_authenticated_valid_preview_can_redirect_to_its_stored_active_language(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->set_post_language( $draft, 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$nonce                 = wp_create_nonce( 'post_preview_' . $draft );
		$_GET['preview_id']    = (string) $draft;
		$_GET['preview_nonce'] = $nonce;
		try {
			$preview                  = new WP_Query();
			$preview->query_vars['p'] = $draft;
			$preview->queried_object  = get_post( $draft );
			$preview->is_preview      = true;
			$preview->is_singular     = true;
			self::assertFalse( array_key_exists( 'preview_id', $preview->query_vars ) );
			self::assertFalse( array_key_exists( 'preview_nonce', $preview->query_vars ) );
			$decision = $this->decision_for(
				'/en/?p=' . $draft . '&preview=true&preview_id=' . $draft . '&preview_nonce=' . $nonce,
				$preview
			);

			self::assertSame( 301, $decision['status'] );
			self::assertStringContainsString( '/de/', $decision['url'] );
		} finally {
			unset( $_GET['preview_id'], $_GET['preview_nonce'] );
		}
	}

	public function test_inactive_language_is_404_except_for_editable_exact_objects(): void {
		$query = new WP_Query();
		$this->decision_for( '/fr/category/news/', $query );
		self::assertTrue( $query->is_404() );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $post_id, 'fr' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$query                  = new WP_Query();
		$query->query_vars['p'] = $post_id;
		$query->queried_object  = get_post( $post_id );
		$query->is_single       = true;
		$query->is_singular     = true;
		self::assertTrue( current_user_can( 'edit_post', $post_id ) );
		$this->decision_for( '/fr/?p=' . $post_id, $query );
		self::assertFalse( $query->is_404() );

		$archive = new WP_Query();
		$this->decision_for( '/fr/category/news/', $archive );
		self::assertTrue( $archive->is_404() );
	}

	public function test_inactive_language_term_requires_login_and_exact_edit_term_capability(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Private French',
			)
		);
		$this->set_term_language( $term_id, 'fr' );
		$term = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $term );

		$anonymous                 = new WP_Query();
		$anonymous->queried_object = $term;
		$anonymous->is_category    = true;
		$this->decision_for( '/fr/category/private-french/', $anonymous );
		self::assertTrue( $anonymous->is_404() );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$editable                 = new WP_Query();
		$editable->queried_object = $term;
		$editable->is_category    = true;
		$this->decision_for( '/fr/category/private-french/', $editable );
		self::assertFalse( $editable->is_404() );

		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $term_id, $user_id ): array {
			if ( 'edit_term' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $term_id ) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		try {
			$denied                 = new WP_Query();
			$denied->queried_object = $term;
			$denied->is_category    = true;
			$this->decision_for( '/fr/category/private-french/', $denied );
			self::assertTrue( $denied->is_404() );
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}
	}

	public function test_inactive_editable_exact_object_suppresses_core_pretty_permalink_redirect(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $post_id, 'fr' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_SERVER['REQUEST_URI'] = '/fr/?p=' . $post_id;
		$query                  = new WP_Query();
		$query->query_vars['p'] = $post_id;
		$query->queried_object  = get_post( $post_id );
		$query->is_single       = true;
		$query->is_singular     = true;
		$GLOBALS['wp_query']    = $query;

		self::assertFalse(
			$this->router()->filter_canonical_redirect(
				get_permalink( $post_id ),
				home_url( '/fr/?p=' . $post_id )
			)
		);
	}

	public function test_real_inactive_pretty_request_is_visible_only_to_an_editor(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'inactive-editor-object',
			)
		);
		$this->set_post_language( $post_id, 'fr' );
		flush_rewrite_rules( false );

		$this->go_to( '/fr/inactive-editor-object/' );
		self::assertTrue( is_404() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->go_to( '/fr/inactive-editor-object/' );
		self::assertTrue( is_singular() );
		self::assertSame( $post_id, get_queried_object_id() );
	}

	public function test_static_homepage_uses_translation_and_missing_translation_becomes_404(): void {
		$english = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$german  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$translations = $this->translations();
		$translations->attach( $english, 'en' );
		$translations->attach( $german, 'de', $english );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $english );
		$_SERVER['REQUEST_URI'] = '/de/';
		$old_main_query         = $GLOBALS['wp_the_query'] ?? null;

		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		$translated_router       = $this->router( $translations );
		$translated_router->route_front_page( $query );
		self::assertSame( $german, $query->get( 'page_id' ) );
		self::assertTrue( $query->is_page() );
		self::assertSame( $german, $translated_router->filter_front_page_id( $english ) );
		self::assertSame( $german, $translated_router->filter_posts_page_id( $english ) );

		$translations->unlink( $german );
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query;
		$router                  = $this->router( $translations );
		$router->route_front_page( $query );
		self::assertTrue( $query->get( '_pwmlang_missing_front_page' ) );
		$router->decision( $query );
		self::assertTrue( $query->is_404() );
		$GLOBALS['wp_the_query'] = $old_main_query;
	}

	public function test_real_static_homepage_query_resolves_each_language_translation(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'front-en',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'front-de',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$translations = $this->translations();
		$translations->attach( $english, 'en' );
		$translations->attach( $german, 'de', $english );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $english );
		flush_rewrite_rules( false );

		$this->go_to( '/de/' );

		self::assertTrue( is_front_page() );
		self::assertTrue( is_singular( 'page' ) );
		self::assertSame( $german, get_queried_object_id() );

		// Visiting the translated front-page slug resolves page_on_front to the DE page and canonical-redirects to /de/.
		$this->go_to( '/de/front-de/' );
		self::assertSame( $german, (int) get_option( 'page_on_front' ) );
		self::assertSame( $german, get_queried_object_id() );
		$redirect = redirect_canonical( home_url( '/de/front-de/' ), false );
		self::assertSame( home_url( '/de/' ), $redirect );
	}

	public function test_real_hierarchical_query_resolves_identical_slug_in_requested_language(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'shared-page',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'temporary-page',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		wp_update_post(
			array(
				'ID'          => $german,
				'post_status' => 'publish',
				'post_name'   => 'shared-page',
			)
		);
		self::assertSame( 'shared-page', get_post_field( 'post_name', $german ) );
		flush_rewrite_rules( false );

		try {
			$this->go_to( '/de/shared-page/' );
			$query = $GLOBALS['wp_query'];
			self::assertTrue(
				is_page(),
				wp_json_encode(
					array(
						'vars'    => $query->query_vars,
						'request' => $query->request,
						'posts'   => wp_list_pluck( $query->posts, 'ID' ),
					)
				)
			);
			self::assertSame( $german, get_queried_object_id() );
		} finally {
			$this->go_to( '/en/' );
		}
	}

	public function test_hierarchical_resolution_has_a_constant_query_bound_under_leaf_collisions(): void {
		global $wpdb;

		$english_parent = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'bounded-parent',
			)
		);
		$english_leaf   = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $english_parent,
				'post_name'   => 'repeated-leaf',
			)
		);
		$this->set_post_language( $english_parent, 'en' );
		$this->set_post_language( $english_leaf, 'en' );
		wp_update_post(
			array(
				'ID'          => $english_leaf,
				'post_parent' => $english_parent,
			)
		);

		for ( $index = 0; $index < 40; ++$index ) {
			$parent = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_name'   => 'noise-parent-' . $index,
				)
			);
			$leaf   = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_parent' => $parent,
					'post_name'   => 'repeated-leaf',
				)
			);
			$this->set_post_language( $parent, 'de' );
			$this->set_post_language( $leaf, 'de' );
			wp_update_post(
				array(
					'ID'          => $leaf,
					'post_parent' => $parent,
				)
			);
		}

		$german_parent = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'temporary-bounded-parent',
			)
		);
		$this->set_post_language( $german_parent, 'de' );
		wp_update_post(
			array(
				'ID'          => $german_parent,
				'post_status' => 'publish',
				'post_name'   => 'bounded-parent',
			)
		);
		$german_leaf = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_parent' => $german_parent,
				'post_name'   => 'temporary-repeated-leaf',
			)
		);
		$this->set_post_language( $german_leaf, 'de' );
		wp_update_post(
			array(
				'ID'          => $german_leaf,
				'post_status' => 'publish',
				'post_name'   => 'repeated-leaf',
				'post_parent' => $german_parent,
			)
		);
		self::assertSame( 'bounded-parent', get_post_field( 'post_name', $german_parent ) );
		self::assertSame( 'repeated-leaf', get_post_field( 'post_name', $german_leaf ) );
		wp_cache_flush();

		$queries_before = $wpdb->num_queries;
		$query          = new WP_Query(
			array(
				'pagename' => 'bounded-parent/repeated-leaf',
				'language' => 'de',
			)
		);
		$query_count    = $wpdb->num_queries - $queries_before;

		self::assertSame(
			$german_leaf,
			$query->get_queried_object_id(),
			wp_json_encode(
				array(
					'vars'    => $query->query_vars,
					'request' => $query->request,
					'queries' => $query_count,
				)
			)
		);
		self::assertLessThanOrEqual( 20, $query_count, 'Hierarchical resolution must not query once per leaf collision.' );
	}

	public function test_plain_permalinks_disable_all_folder_routing(): void {
		update_option( 'permalink_structure', '' );

		self::assertNull( $this->decision_for( '/services/' ) );
		self::assertSame( array( 'existing', 'language' ), $this->manager()->query_vars( array( 'existing' ) ) );
	}

	public function test_language_code_conflicting_with_first_level_page_is_rejected(): void {
		self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'de',
			)
		);

		self::assertTrue( $this->manager()->has_first_segment_conflict( 'de' ) );
		self::assertFalse( $this->manager()->allow_activation( true, 'de' ) );
	}

	public function test_dynamic_category_first_segment_conflicts_under_category_permalink_structure(): void {
		update_option( 'permalink_structure', '/%category%/%postname%.html' );
		$category = self::factory()->category->create( array( 'slug' => 'fr' ) );
		$post     = self::factory()->post->create(
			array(
				'post_name'   => 'article',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post, 'en' );
		$this->set_term_language( $category, 'en' );
		wp_set_post_categories( $post, array( $category ) );
		self::assertStringContainsString( '/en/fr/article.html', get_permalink( $post ) );
		self::assertTrue( $this->manager()->has_first_segment_conflict( 'fr' ) );
	}

	public function test_conflict_scan_is_targeted_and_bounded_with_large_content_sets(): void {
		global $wpdb;

		self::factory()->post->create_many(
			120,
			array(
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		self::factory()->post->create(
			array(
				'post_name'   => 'zz',
				'post_status' => 'publish',
			)
		);
		$queries = array();
		$capture = static function ( string $query ) use ( &$queries, $wpdb ): string {
			if (
				str_starts_with( ltrim( $query ), 'SELECT' )
				&& (
					str_contains( $query, $wpdb->posts )
					|| str_contains( $query, $wpdb->terms )
				)
			) {
				$queries[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $capture );
		try {
			self::assertTrue( $this->manager()->has_first_segment_conflict( 'zz' ) );
		} finally {
			remove_filter( 'query', $capture );
		}

		self::assertNotEmpty( $queries );
		self::assertLessThanOrEqual( 4, count( $queries ), implode( "\n", $queries ) );
		foreach ( $queries as $query ) {
			self::assertMatchesRegularExpression( '/LIMIT\\s+(?:0,\\s*)?1\\b/i', $query, $query );
		}
	}

	public function test_conflicting_language_cannot_be_activated_in_the_registry(): void {
		self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'fr',
			)
		);
		$manager  = $this->manager();
		$callback = array( $manager, 'allow_activation' );
		add_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX, 2 );

		try {
			$this->expectException( DomainException::class );
			$this->registry()->activate( 'fr', true );
		} finally {
			remove_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX );
		}
	}

	public function test_active_code_change_applies_the_same_conflict_guard(): void {
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'it',
			)
		);
		$manager  = $this->manager();
		$callback = array( $manager, 'allow_activation' );
		add_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX, 2 );
		try {
			$this->expectException( DomainException::class );
			$this->registry()->plan_code_change( 'de', 'it' );
		} finally {
			remove_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX );
		}
	}

	public function test_staged_code_change_keeps_old_folder_routable_and_target_folder_private(): void {
		$this->registry()->plan_code_change( 'de', 'it' );
		$router = $this->router();
		$wp     = new WP();

		$_SERVER['REQUEST_URI'] = '/de/services/';
		$router->parse_request( $wp );
		self::assertSame( 'de', $wp->query_vars['language'] ?? null );

		$wp                     = new WP();
		$_SERVER['REQUEST_URI'] = '/it/services/';
		$router->parse_request( $wp );
		self::assertArrayNotHasKey( 'language', $wp->query_vars );
	}

	public function test_adding_an_active_conflicting_language_is_rejected(): void {
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'it',
			)
		);
		$manager  = $this->manager();
		$callback = array( $manager, 'allow_activation' );
		add_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX, 2 );
		try {
			$this->expectException( DomainException::class );
			$this->registry()->add( $this->language( 'it', 'it_IT', true, 3 ) );
		} finally {
			remove_filter( 'pwmlang_allow_language_activation', $callback, PHP_INT_MAX );
		}
	}

	public function test_rewrite_flush_occurs_once_per_structural_fingerprint(): void {
		global $wp_rewrite;

		$original   = $wp_rewrite;
		$spy        = new class() extends WP_Rewrite {
			public int $flushes = 0;

			public function flush_rules( $hard = true ): void {
				++$this->flushes;
			}
		};
		$wp_rewrite = $spy;
		delete_option( 'pwmlang_rewrite_fingerprint' );

		try {
			$manager = $this->manager();
			$manager->maybe_flush();
			$manager->maybe_flush();
			self::assertSame( 1, $spy->flushes );

			update_option( 'permalink_structure', '/%year%/%postname%/' );
			$manager->maybe_flush();
			self::assertSame( 2, $spy->flushes );

			$this->registry()->reorder( array( 'de', 'fr', 'en' ) );
			$manager->maybe_flush();
			self::assertSame( 2, $spy->flushes );
		} finally {
			$wp_rewrite = $original;
			delete_option( 'pwmlang_rewrite_fingerprint' );
		}
	}

	public function test_language_settings_change_refreshes_rules_without_an_admin_load(): void {
		global $wp_rewrite;

		$original   = $wp_rewrite;
		$spy        = new class() extends WP_Rewrite {
			public int $flushes = 0;

			public function flush_rules( $hard = true ): void {
				++$this->flushes;
			}
		};
		$wp_rewrite = $spy;
		delete_option( 'pwmlang_rewrite_fingerprint' );

		try {
			$manager  = $this->manager();
			$callback = array( $manager, 'flush_pending_settings_change' );
			$manager->register_hooks();
			$manager->maybe_flush();
			$baseline    = $spy->flushes;
			$fingerprint = (string) get_option( 'pwmlang_rewrite_fingerprint', '' );

			update_option( 'blogdescription', 'Unrelated option change' );
			self::assertFalse( has_action( 'shutdown', $callback ) );

			$settings                    = get_option( Test_Language_Runtime::OPTION );
			$settings['languages']['it'] = $this->language( 'it', 'it_IT', false, 3 );
			update_option( Test_Language_Runtime::OPTION, $settings );
			self::assertSame( $baseline, $spy->flushes );
			self::assertNotFalse( has_action( 'shutdown', $callback ) );

			$manager->flush_pending_settings_change();
			self::assertSame( $baseline + 1, $spy->flushes );
			self::assertNotSame( $fingerprint, (string) get_option( 'pwmlang_rewrite_fingerprint', '' ) );
			self::assertFalse( has_action( 'shutdown', $callback ) );

			$manager->flush_pending_settings_change();
			self::assertSame( $baseline + 1, $spy->flushes );
		} finally {
			$wp_rewrite = $original;
			delete_option( 'pwmlang_rewrite_fingerprint' );
		}
	}

	public function test_well_known_llms_txt_and_filtered_excluded_paths_do_not_redirect(): void {
		self::assertNull( $this->decision_for( '/.well-known/change-password' ) );
		self::assertNull( $this->decision_for( '/llms.txt' ) );
		self::assertNotNull( $this->decision_for( '/BingSiteAuth.xml' ) );

		$filter = static function ( array $paths ): array {
			$paths[] = '/BingSiteAuth.xml';
			$paths[] = '#^google[a-z0-9]+\.html$#i';
			$paths[] = '/abcdef1234567890abcdef1234567890.txt';
			return $paths;
		};
		add_filter( 'pwmlang_excluded_paths', $filter );

		try {
			self::assertNull( $this->decision_for( '/BingSiteAuth.xml' ) );
			self::assertNull( $this->decision_for( '/googleabc123.html' ) );
			self::assertNull( $this->decision_for( '/abcdef1234567890abcdef1234567890.txt' ) );
		} finally {
			remove_filter( 'pwmlang_excluded_paths', $filter );
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function decision_for( string $uri, ?WP_Query $query = null ): ?array {
		$_SERVER['REQUEST_URI'] = $uri;

		return $this->router()->decision( $query );
	}

	private function router( ?Post_Translations $translations = null, ?Language_Path $paths = null ): Request_Router {
		$registry       = $this->registry();
		$manager        = $this->manager( $registry );
		$translations ??= Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts(),
			$registry->catalog,
			$registry->availability,
			new Cache_Versions()
		);
		$paths        ??= new Language_Path(
			(string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ),
			'/wp-content/uploads'
		);

		return Request_Router_Test_Factory::create(
			$registry->catalog,
			$manager,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Browser_Language_Parser(),
			new Preference_Cookie(),
			$translations,
			Test_Service_Factory::modes(),
			new Scoped_Context( new Language_Context( 'en', false, 'default' ) ),
			static fn( WP_Post $post ): string => pwmlang_get_exact_post_url( $post->ID )
		);
	}

	private function translations(): Post_Translations {
		$registry = $this->registry();

		return Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts(),
			$registry->catalog,
			$registry->availability,
			new Cache_Versions()
		);
	}

	private function manager( ?Test_Language_Runtime $registry = null ): Rewrite_Manager {
		$registry ??= $this->registry();
		$types      = Test_Service_Factory::modes();

		return new Rewrite_Manager( $registry->catalog, $types, Test_Service_Factory::database() );
	}

	private function registry(): Test_Language_Runtime {
		return Test_Service_Factory::languages();
	}

	private function unfiltered_home_url( string $path ): string {
		return rtrim( (string) get_option( 'home' ), '/' ) . '/' . ltrim( $path, '/' );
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
			'flag'        => '',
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

	private function set_comment_language( int $comment_id, string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->comments, array( 'language' => $language ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );
	}
}
