<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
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

final class Integrated_Routing_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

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
	private mixed $old_wp_query = null;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_wp_query  = $GLOBALS['wp_query'] ?? null;
		$this->old_permalink = (string) get_option( 'permalink_structure', '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored unchanged in tear_down().
		$this->old_request_uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		$this->old_show_on_front = (string) get_option( 'show_on_front', 'posts' );
		$this->old_page_on_front = (int) get_option( 'page_on_front', 0 );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		$this->seed_languages( array( self::language( 'en', position: 0 ), self::language( 'de', position: 1 ), self::language( 'fr', position: 2, active: false ) ), default: 'en', post_type_modes: array( 'post' => 'integrated' ), taxonomy_modes: array( 'category' => 'integrated' ) );
		wp_cache_flush();
		$this->languages = Test_Service_Factory::languages();
		$this->modes     = Test_Service_Factory::modes();
		$this->context   = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->posts     = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$this->terms     = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$this->links     = $this->links_for( new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) );
	}

	public function tear_down(): void {
		global $wp_rewrite;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test main query.
		$GLOBALS['wp_query'] = $this->old_wp_query;
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		update_option( 'show_on_front', $this->old_show_on_front );
		update_option( 'page_on_front', $this->old_page_on_front );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_integrated_post_urls_folders_live_language_changes_and_permalink_modes(): void {
		global $wp_rewrite;

		$post_id = $this->make_post( 'shared-slug' );
		$this->set_post_language( $post_id, 'en' );
		self::assertStringContainsString( '/de/shared-slug', $this->links->exact_post_url( $post_id ) );
		self::assertStringContainsString( '/en/shared-slug', $this->links->exact_post_url( $post_id, 'en' ) );
		self::assertSame( '', $this->links->exact_post_url( $post_id, 'fr' ) );

		$this->languages->commands->activate( 'fr', true );
		self::assertStringContainsString( '/fr/shared-slug/', $this->links->exact_post_url( $post_id, 'fr' ) );
		$this->languages->commands->activate( 'fr', false );
		$this->languages->mutations->plan_code_change( 'de', 'it', 'integrated-link-alias' );
		self::assertStringContainsString( '/de/shared-slug/', $this->links->exact_post_url( $post_id, 'it' ) );

		$old_home = (string) get_option( 'home' );
		$origin   = preg_replace( '#/+$#', '', $old_home );
		self::assertIsString( $origin );
		update_option( 'home', $origin . '/site' );
		$sub_links = $this->links_for( new Language_Path( '/site' ) );
		try {
			$sub_id = $this->make_post( 'subdirectory-integrated' );
			self::assertSame( array( $origin . '/site/de/subdirectory-integrated/', $origin . '/site/en/subdirectory-integrated/' ), array( $sub_links->exact_post_url( $sub_id ), $sub_links->exact_post_url( $sub_id, 'en' ) ) );
		} finally {
			update_option( 'home', $old_home );
		}

		update_option( 'permalink_structure', '' );
		$wp_rewrite->init();
		$plain_id = $this->make_post( 'plain-integrated' );
		$url      = $this->links->exact_post_url( $plain_id );
		self::assertSame( get_permalink( $plain_id ), $url );
		self::assertStringNotContainsString( '/de/', $url );
		self::assertStringContainsString( 'p=' . $plain_id, $url );
	}

	public function test_integrated_exact_id_posts_page_and_front_page_ignore_stale_membership(): void {
		$post_id = $this->make_post( 'shared-route' );
		$this->set_post_language( $post_id, 'en' );
		$query = $this->singular_query( $post_id );
		$query->set( 'p', $post_id );
		$_SERVER['REQUEST_URI'] = '/de/?p=' . $post_id;
		self::assertNull( $this->router()->decision( $query ) );

		$this->set_modes( array( 'page' => 'integrated' ) );
		$source = $this->make_post( 'shared-posts-page', 'page' );
		$stale  = $this->make_post( 'stale-linked-page', 'page' );
		$this->set_post_language( $source, 'en' );
		$this->set_post_language( $stale, 'de' );
		$this->posts->attach( $source, 'en' );
		$this->posts->attach( $stale, 'de', $source );
		$_SERVER['REQUEST_URI'] = '/de/';
		self::assertSame( $source, $this->router()->filter_posts_page_id( $source ) );

		foreach ( array( array( 'integrated', true, false ), array( null, true, false ), array( null, true, true ), array( null, false, true ) ) as $case ) {
			list( $page_mode, $seed_stale, $check_router ) = $case;

			$post_modes = array( 'post' => 'integrated' );
			if ( null !== $page_mode ) {
				$post_modes['page'] = $page_mode;
			}
			$this->set_modes( $post_modes, array( 'category' => 'integrated' ) );
			$prefix = ( $page_mode ?? 'ordinary' ) . '-' . ( $seed_stale ? 'stale' : 'clean' );
			$front  = $this->make_post( $prefix . '-front', 'page' );
			$other  = $this->make_post( $prefix . '-non-front', 'page' );
			if ( $seed_stale ) {
				$this->posts->attach( $front, 'en' );
				$this->posts->attach( $other, 'de', $front );
			}
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $front );

			if ( $check_router ) {
				$_SERVER['REQUEST_URI'] = '/de/';
				$fq                     = new WP_Query();
				$old_main               = $GLOBALS['wp_the_query'] ?? null;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates front-page main query.
				$GLOBALS['wp_the_query'] = $fq;
				try {
					$router = $this->router();
					$router->route_front_page( $fq );
					self::assertSame( array( $front, $front, null, false ), array( $fq->get( 'page_id' ), $router->filter_posts_page_id( $front ), $router->decision( $fq ), $fq->is_404() ) );
				} finally {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test main query.
					$GLOBALS['wp_the_query'] = $old_main;
				}
			} elseif ( 'integrated' === $page_mode ) {
				self::assertSame( home_url( '/de/' ), trailingslashit( $this->links->exact_post_url( $front ) ) );
				self::assertStringContainsString( '/de/' . $prefix . '-non-front', $this->links->exact_post_url( $other ) );
				self::assertStringContainsString( '/en/' . $prefix . '-non-front', $this->links->exact_post_url( $other, 'en' ) );
			} else {
				$url = $this->links->exact_post_url( $other );
				self::assertStringContainsString( '/' . $prefix . '-non-front', $url );
				self::assertStringNotContainsString( '/de/', $url );
			}
		}
	}

	public function test_integrated_post_and_term_canonical_hreflang_and_seo_deferral(): void {
		$post_id = $this->make_post( 'shared-metadata' );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates singular main query.
		$GLOBALS['wp_query'] = $this->singular_query( $post_id );

		$canonical = new Canonical( $this->links );
		$base      = $this->links->exact_post_url( $post_id );
		self::assertStringContainsString( '/de/shared-metadata', $canonical->url() );
		self::assertSame( trailingslashit( $base ) . '2/', $canonical->filter_singular( trailingslashit( $base ) . '2/', get_post( $post_id ) ) );
		$post_entries = $this->hreflang()->entries();
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $post_entries ) );
		self::assertStringContainsString( '/en/shared-metadata', $post_entries['en-US'] );
		self::assertStringContainsString( '/de/shared-metadata', $post_entries['de-DE'] );

		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'shared-topic',
			)
		);
		self::assertInstanceOf( WP_Term::class, $term );
		$this->set_term_language( $term->term_id, 'category', 'en' );
		$query                    = new WP_Query();
		$query->queried_object    = get_term( $term->term_id, 'category' );
		$query->queried_object_id = $term->term_id;
		$query->is_category       = true;
		$query->is_archive        = true;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates category archive query.
		$GLOBALS['wp_query'] = $query;

		$de_url = $this->links->exact_term_url( $term );
		$en_url = $this->links->exact_term_url( $term, '', 'en' );
		foreach ( array( array( $de_url, '/de/' ), array( $en_url, '/en/' ) ) as $pair ) {
			self::assertStringContainsString( $pair[1], $pair[0] );
			self::assertStringContainsString( 'cat=' . $term->term_id, $pair[0] );
		}
		self::assertSame( $de_url, ( new Canonical( $this->links ) )->url() );
		self::assertSame(
			array(
				'en-US' => $en_url,
				'de-DE' => $de_url,
			),
			$this->hreflang()->entries()
		);

		ob_start();
		( new Canonical( $this->links, static fn(): bool => true ) )->output();
		self::assertSame( '', (string) ob_get_clean() );

		ob_start();
		( new Canonical( $this->links, static fn(): bool => false ) )->output();
		$plugin_owned = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $plugin_owned, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $plugin_owned );
		self::assertStringContainsString( 'cat=' . $term->term_id, $plugin_owned );
	}

	public function test_public_contracts_off_objects_and_hostile_origins(): void {
		global $wpdb;

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post_id = $this->make_post( 'ordinary-object' );
		$term    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term );
		$this->set_post_language( $post_id, 'de' );
		$this->set_term_language( $term->term_id, 'category', 'de' );
		$this->posts->attach( $post_id, 'de' );
		$this->terms->attach( (int) $term->term_taxonomy_id, $term->term_id, 'category', 'de' );
		wp_set_current_user( $admin );

		self::assertSame( array( '', '', array(), array() ), array( pwmlang_get_post_language( $post_id ), pwmlang_get_term_language( $term->term_id ), pwmlang_get_post_translations( $post_id ), pwmlang_get_term_translations( $term->term_id, 'category' ) ) );
		foreach ( array( pwmlang_set_post_language( $post_id, 'en' ), pwmlang_set_term_language( $term->term_id, 'category', 'en' ) ) as $err ) {
			self::assertWPError( $err );
			self::assertSame( 'pwmlang_invalid_content_mode', $err->get_error_code() );
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates singular main query.
		$GLOBALS['wp_query'] = $this->singular_query( $post_id );
		$home                = wp_parse_url( (string) get_option( 'home' ) );
		self::assertIsArray( $home );
		$scheme     = (string) ( $home['scheme'] ?? 'http' );
		$host       = (string) ( $home['host'] ?? 'localhost' );
		$port       = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$wrong_port = (int) ( $home['port'] ?? ( 'https' === $scheme ? 443 : 80 ) ) + 1;
		foreach (
			array(
				( 'https' === $scheme ? 'http' : 'https' ) . '://' . $host . $port . '/hostile/',
				$scheme . '://' . $host . ':' . $wrong_port . '/hostile/',
				$scheme . '://editor@' . $host . $port . '/hostile/',
				$scheme . '://editor:secret@' . $host . $port . '/hostile/',
			) as $candidate
		) {
			$this->with_filter(
				'post_link',
				static fn(): string => $candidate,
				function () use ( $post_id, $candidate ): void {
					$c = new Canonical( $this->links );
					self::assertSame( array( '', '', '', array() ), array( $this->links->exact_post_url( $post_id ), $c->url(), $c->filter_singular( $candidate, get_post( $post_id ) ), $this->hreflang()->entries() ) );
				},
				PHP_INT_MAX
			);
		}

		$this->set_modes( array(), array() );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture comment language assignment.
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment_id ) );
		self::assertStringNotContainsString( '/de/', $this->links->exact_post_url( $post_id ) );
		self::assertSame( get_permalink( $post_id ), $this->links->exact_post_url( $post_id ) );
		self::assertSame( array( '', '', '' ), array( pwmlang_get_post_language( $post_id ), pwmlang_get_term_language( $term->term_id ), pwmlang_get_comment_language( $comment_id ) ) );
	}

	private function make_post( string $slug, string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => $type,
				'post_name'   => $slug,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * @param array<string, string>      $post_modes Post type modes to set or merge.
	 * @param array<string, string>|null $tax_modes  Optional taxonomy modes replacement.
	 */
	private function set_modes( array $post_modes, ?array $tax_modes = null ): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = null === $tax_modes ? array_merge( $settings['post_type_modes'] ?? array(), $post_modes ) : $post_modes;
		if ( null !== $tax_modes ) {
			$settings['taxonomy_modes'] = $tax_modes;
		}
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
	}

	private function singular_query( int $post_id ): WP_Query {
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_single         = true;
		$query->is_singular       = true;
		return $query;
	}

	private function links_for( Language_Path $paths ): Link_Resolver {
		return Link_Resolver_Test_Factory::create( $this->languages->catalog, $this->languages->availability, $this->modes, $this->posts, $this->terms, $this->context, $paths, new Canonical_Redirect_Policy( $paths ), Test_Service_Factory::database() );
	}

	private function router(): Request_Router {
		$paths = new Language_Path();
		return Request_Router_Test_Factory::create( $this->languages->catalog, new Rewrite_Manager( $this->languages->catalog, $this->modes, Test_Service_Factory::database() ), $paths, new Canonical_Redirect_Policy( $paths ), new Browser_Language_Parser(), new Preference_Cookie(), $this->posts, $this->modes, $this->context, fn( WP_Post $post ): string => $this->links->exact_post_url( $post ) );
	}

	private function hreflang(): Hreflang {
		return Test_Service_Factory::hreflang( $this->modes, $this->languages, $this->links, $this->context );
	}
}
