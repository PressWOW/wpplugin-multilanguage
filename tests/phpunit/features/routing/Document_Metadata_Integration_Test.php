<?php
/**
 * Multilingual document metadata integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Document_Language;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

final class Document_Metadata_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Scoped_Context $context;

	private Post_Translations $posts;

	private Term_Translations $terms;

	private Link_Resolver $links;

	private Content_Mode_Registry $modes;

	private Translation_Group_Read_Model $groups;

	private Translation_Visibility_Policy $visibility;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		update_option( 'permalink_structure', '/%postname%/' );
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 'en_US', 'ltr', true, 0 ),
					'de' => $this->language( 'de', 'de_DE', 'ltr', true, 1 ),
					'ar' => $this->language( 'ar', 'ar', 'rtl', true, 2 ),
					'it' => $this->language( 'it', 'it_IT', 'ltr', true, 3 ),
					'es' => $this->language( 'es', 'es_ES', 'ltr', true, 4 ),
					'fr' => $this->language( 'fr', 'fr_FR', 'ltr', true, 5 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array(
					'post'       => 'linked',
					'page'       => 'linked',
					'attachment' => 'linked',
				),
				'taxonomy_modes'   => array( 'category' => 'linked' ),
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
		$settings                 = Explicit_Dependency_Test_Factory::settings( $wpdb );
		$availability             = new Language_Availability( $settings );
		$post_languages           = new Post_Language_Reader( $wpdb );
		$term_languages           = new Term_Language_Reader( $wpdb );
		$term_identities          = new Term_Identity_Reader( $wpdb );
		$this->groups             = new Translation_Group_Read_Model( $wpdb, $availability, $term_identities );
		$this->visibility         = new Translation_Visibility_Policy(
			$this->modes,
			$availability,
			$post_languages,
			$term_languages,
			$term_identities
		);
	}

	public function tear_down(): void {
		restore_current_locale();
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_document_language_uses_bcp47_direction_and_frontend_locale(): void {
		$document = new Document_Language( $this->languages->catalog, $this->context );

		self::assertSame( 'de_DE', $document->locale( 'en_US' ) );
		self::assertSame( 'de-DE', $document->bcp47() );
		self::assertStringContainsString( 'lang="de-DE"', $document->attributes( 'lang="en-US"' ) );
		self::assertStringContainsString( 'dir="ltr"', $document->attributes( 'lang="en-US"' ) );

		$this->context->replace( new Language_Context( 'ar', false, 'folder' ) );
		self::assertStringContainsString( 'dir="rtl"', $document->attributes( 'lang="en-US" dir="ltr"' ) );

		$this->context->replace( new Language_Context( null, true, 'admin' ) );
		self::assertSame( 'en_US', $document->locale( 'en_US' ) );
	}

	public function test_frontend_locale_switch_loads_translations_dates_and_wp_locale_then_restores_nested_switches(): void {
		global $wp_locale;

		$this->context->replace( new Language_Context( 'es', false, 'folder' ) );
		$document = new Document_Language( $this->languages->catalog, $this->context );

		self::assertTrue( $document->switch_frontend_locale() );
		self::assertSame( 'es_ES', get_locale() );
		self::assertSame( 'Parámetro no válido. ', __( 'Invalid parameter.' ) );
		self::assertInstanceOf( WP_Locale::class, $wp_locale );
		self::assertSame(
			$wp_locale->get_month( '01' ),
			wp_date( 'F', strtotime( '2026-01-01 00:00:00 UTC' ), new DateTimeZone( 'UTC' ) )
		);

		self::assertTrue( switch_to_locale( 'de_DE' ) );
		self::assertSame( 'de_DE', get_locale() );
		self::assertFalse( $document->restore_frontend_locale() );
		self::assertSame( 'de_DE', get_locale() );
		self::assertSame( 'es_ES', restore_previous_locale() );
		self::assertTrue( $document->restore_frontend_locale() );
		self::assertSame( 'en_US', get_locale() );
		self::assertSame( 'Invalid parameter.', __( 'Invalid parameter.' ) );
	}

	public function test_early_frontend_folder_resolution_sets_language_and_determine_locale_during_init(): void {
		$old_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$old_get         = $_GET;
		$this->languages->activate( 'fr', false );

		$observed_language = '';
		$observed_locale   = '';
		$capture           = static function () use ( &$observed_language, &$observed_locale ): void {
			$observed_language = pwmlang_get_current_language();
			$observed_locale   = determine_locale();
		};
		add_action( 'init', $capture, 10 );

		try {
			$_GET                   = array();
			$_SERVER['REQUEST_URI'] = '/de/sample-page/';
			do_action( 'init' );
			self::assertSame( 'de', $observed_language );
			self::assertSame( 'de_DE', $observed_locale );

			// Inactive folder does not switch early during init.
			$_SERVER['REQUEST_URI'] = '/fr/sample-page/';
			do_action( 'init' );
			self::assertSame( 'en', $observed_language );
			self::assertSame( 'en_US', $observed_locale );

			// Early REST requests and excluded paths stay unaffected.
			$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
			do_action( 'init' );
			self::assertSame( 'en_US', $observed_locale );

			$_SERVER['REQUEST_URI'] = '/de/?rest_route=/wp/v2/posts';
			$_GET                   = array( 'rest_route' => '/wp/v2/posts' );
			do_action( 'init' );
			self::assertSame( 'en_US', $observed_locale );

			$_GET                   = array();
			$_SERVER['REQUEST_URI'] = '/en/';
			do_action( 'init' );
		} finally {
			remove_action( 'init', $capture, 10 );
			$_GET = $old_get;
			$_SERVER['REQUEST_URI'] = '/';
			do_action( 'init' );
			if ( null === $old_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $old_request_uri;
			}
			restore_current_locale();
		}
	}

	/**
	 * @dataProvider early_rest_request_shapes
	 */
	public function test_early_rest_requests_never_override_or_switch_the_frontend_locale( string $request_uri, array $query ): void {
		$old_request_uri        = $_SERVER['REQUEST_URI'] ?? null;
		$old_get                = $_GET;
		$_SERVER['REQUEST_URI'] = $request_uri;
		$_GET                   = $query;
		$this->context->replace( new Language_Context( 'de', false, 'folder' ) );
		$document = new Document_Language( $this->languages->catalog, $this->context );

		try {
			self::assertSame( 'en_US', $document->locale( 'en_US' ) );
			self::assertFalse( $document->switch_frontend_locale() );
			self::assertSame( 'en_US', get_locale() );
		} finally {
			$_GET = $old_get;
			if ( null === $old_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $old_request_uri;
			}
		}
	}

	/**
	 * @return array<string, array{string, array<string, string>}>
	 */
	public function early_rest_request_shapes(): array {
		return array(
			'pretty REST URL before REST_REQUEST exists' => array( '/wp-json/wp/v2/posts', array() ),
			'plain REST URL before REST_REQUEST exists'  => array( '/?rest_route=/wp/v2/posts', array( 'rest_route' => '/wp/v2/posts' ) ),
		);
	}

	public function test_hreflang_uses_published_active_translations_and_no_x_default(): void {
		$en = self::factory()->post->create(
			array(
				'post_name'   => 'hello',
				'post_status' => 'publish',
			)
		);
		$de = self::factory()->post->create(
			array(
				'post_name'   => 'hallo',
				'post_status' => 'publish',
			)
		);
		$ar = self::factory()->post->create(
			array(
				'post_name'   => 'arabic',
				'post_status' => 'draft',
			)
		);
		$it = self::factory()->post->create(
			array(
				'post_name'   => 'private',
				'post_status' => 'private',
			)
		);
		$es = self::factory()->post->create(
			array(
				'post_name'   => 'trashed',
				'post_status' => 'trash',
			)
		);
		$fr = self::factory()->post->create(
			array(
				'post_name'   => 'bonjour',
				'post_status' => 'publish',
			)
		);
		foreach ( array(
			$en => 'en',
			$de => 'de',
			$ar => 'ar',
			$it => 'it',
			$es => 'es',
			$fr => 'fr',
		) as $id => $code ) {
			$this->set_post_language( $id, $code );
		}
		$this->posts->attach( $en, 'en' );
		$this->posts->attach( $de, 'de', $en );
		$this->posts->attach( $ar, 'ar', $en );
		$this->posts->attach( $it, 'it', $en );
		$this->posts->attach( $es, 'es', $en );
		$this->posts->attach( $fr, 'fr', $en );
		$this->languages->activate( 'fr', false );

		$query                    = new WP_Query();
		$query->queried_object    = get_post( $de );
		$query->queried_object_id = $de;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		$hreflang = $this->hreflang();
		$entries  = $hreflang->entries();

		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertArrayNotHasKey( 'x-default', $entries );
		self::assertStringContainsString( '/en/hello', $entries['en-US'] );
		self::assertStringContainsString( '/de/hallo', $entries['de-DE'] );
	}

	public function test_hreflang_entries_are_filterable_and_escaped_once(): void {
		$post = self::factory()->post->create(
			array(
				'post_name'   => 'hello',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post, 'de' );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post );
		$query->queried_object_id = $post;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;
		$hreflang                 = $this->hreflang();
		$received_object_id       = -1;
		$filter                   = static function ( array $entries, int $object_id ) use ( &$received_object_id ): array {
			$received_object_id = $object_id;

			return $entries + array(
				'es-ES'       => home_url( '/es/?a=1&b=2' ),
				'x-default'   => home_url( '/' ),
				'not_locale!' => home_url( '/invalid-locale/' ),
				'fr-FR'       => 'javascript:alert(1)',
			);
		};
		add_filter( 'pwmlang_hreflang_entries', $filter, 10, 2 );
		ob_start();
		$hreflang->output();
		$output = (string) ob_get_clean();
		remove_filter( 'pwmlang_hreflang_entries', $filter );

		self::assertStringContainsString( 'hreflang="es-ES"', $output );
		self::assertStringContainsString( 'a=1&#038;b=2', $output );
		self::assertStringNotContainsString( 'x-default', $output );
		self::assertStringNotContainsString( 'not_locale!', $output );
		self::assertStringNotContainsString( 'javascript:', $output );
		self::assertSame( $post, $received_object_id );
	}

	public function test_hreflang_resolves_term_translations_from_one_prefetched_map(): void {
		$en = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-en',
			)
		);
		$de = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-de',
			)
		);
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );
		$en_tt = $this->term_taxonomy_id( $en, 'category' );
		$de_tt = $this->term_taxonomy_id( $de, 'category' );
		$this->terms->attach( $en_tt, $en, 'category', 'en' );
		$this->terms->attach( $de_tt, $de, 'category', 'de', $en_tt );

		$query                    = new WP_Query();
		$query->queried_object    = get_term( $de, 'category' );
		$query->queried_object_id = $de;
		$query->is_category       = true;
		$query->is_archive        = true;
		$GLOBALS['wp_query']      = $query;

		$entries = $this->hreflang()->entries();

		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertStringContainsString( 'cat=' . $en, $entries['en-US'] );
		self::assertStringContainsString( 'cat=' . $de, $entries['de-DE'] );
	}

	public function test_paginated_term_hreflang_preserves_the_current_page(): void {
		$en = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-en',
			)
		);
		$de = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'news-de',
			)
		);
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );
		$en_tt = $this->term_taxonomy_id( $en, 'category' );
		$de_tt = $this->term_taxonomy_id( $de, 'category' );
		$this->terms->attach( $en_tt, $en, 'category', 'en' );
		$this->terms->attach( $de_tt, $de, 'category', 'de', $en_tt );

		$query                    = new WP_Query();
		$query->queried_object    = get_term( $de, 'category' );
		$query->queried_object_id = $de;
		$query->is_category       = true;
		$query->is_archive        = true;
		$query->set( 'paged', 2 );
		$GLOBALS['wp_query'] = $query;

		$entries = $this->hreflang()->entries();

		self::assertStringContainsString( '/page/2', $entries['en-US'] );
		self::assertStringContainsString( '/page/2', $entries['de-DE'] );
	}

	public function test_hreflang_includes_public_inherit_attachments(): void {
		$parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en     = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'file-en',
				'post_status' => 'inherit',
				'post_parent' => $parent,
			)
		);
		$de     = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'file-de',
				'post_status' => 'inherit',
				'post_parent' => $parent,
			)
		);
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$this->posts->attach( $en, 'en' );
		$this->posts->attach( $de, 'de', $en );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $de );
		$query->queried_object_id = $de;
		$query->is_attachment     = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		$entries = $this->hreflang()->entries();

		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertStringContainsString( 'attachment_id=' . $en, $entries['en-US'] );
		self::assertStringContainsString( 'attachment_id=' . $de, $entries['de-DE'] );
	}

	/**
	 * @dataProvider non_public_attachment_parent_statuses
	 */
	public function test_hreflang_excludes_inherit_attachments_with_non_public_parents( string $parent_status ): void {
		$parent = self::factory()->post->create( array( 'post_status' => $parent_status ) );
		$en     = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'hidden-file-en',
				'post_status' => 'inherit',
				'post_parent' => $parent,
			)
		);
		$de     = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'hidden-file-de',
				'post_status' => 'inherit',
				'post_parent' => $parent,
			)
		);
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$this->posts->attach( $en, 'en' );
		$this->posts->attach( $de, 'de', $en );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $de );
		$query->queried_object_id = $de;
		$query->is_attachment     = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		$entries = $this->hreflang()->entries();

		self::assertSame( array(), $entries );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function non_public_attachment_parent_statuses(): array {
		return array(
			'draft parent'   => array( 'draft' ),
			'private parent' => array( 'private' ),
		);
	}

	public function test_canonical_is_own_language_and_core_owns_singular_output(): void {
		$post = self::factory()->post->create(
			array(
				'post_name'   => 'hallo',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post, 'de' );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post );
		$query->queried_object_id = $post;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		$canonical = new Canonical( $this->links );
		self::assertStringContainsString( '/de/hallo', $canonical->filter_singular( home_url( '/wrong/' ), get_post( $post ) ) );
		ob_start();
		$canonical->output();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_singular_canonical_preserves_core_multipage_and_comment_pagination(): void {
		$post = self::factory()->post->create(
			array(
				'post_name'   => 'hallo',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post, 'de' );
		$canonical = new Canonical( $this->links );
		$base      = $this->links->exact_post_url( $post );

		self::assertSame(
			trailingslashit( $base ) . '2/',
			$canonical->filter_singular( trailingslashit( $base ) . '2/', get_post( $post ) )
		);
		self::assertSame(
			trailingslashit( $base ) . 'comment-page-3/',
			$canonical->filter_singular( trailingslashit( $base ) . 'comment-page-3/', get_post( $post ) )
		);
	}

	public function test_attachment_without_a_core_canonical_gets_one_plugin_canonical(): void {
		$parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post   = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'file-de',
				'post_status' => 'inherit',
				'post_parent' => $parent,
			)
		);
		$this->set_post_language( $post, 'de' );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post );
		$query->queried_object_id = $post;
		$query->is_attachment     = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;

		ob_start();
		( new Canonical( $this->links, static fn(): bool => false ) )->output();
		$output = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $output, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $output );
	}

	public function test_plugin_outputs_one_non_singular_canonical_unless_presswow_seo_owns_it(): void {
		$query                  = new WP_Query();
		$query->is_search       = true;
		$query->query_vars['s'] = 'words';
		$GLOBALS['wp_query']    = $query;
		$canonical              = new Canonical( $this->links, static fn(): bool => false );
		ob_start();
		$canonical->output();
		$output = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $output, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $output );

		$seo_owned = new Canonical( $this->links, static fn(): bool => true );
		ob_start();
		$seo_owned->output();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_presswow_seo_4_3_presence_does_not_suppress_the_only_non_singular_canonical(): void {
		if ( ! defined( 'PWSEO_VERSION' ) ) {
			define( 'PWSEO_VERSION', '4.3.0' );
		}
		$query                  = new WP_Query();
		$query->is_search       = true;
		$query->query_vars['s'] = 'words';
		$GLOBALS['wp_query']    = $query;

		ob_start();
		( new Canonical( $this->links ) )->output();
		$output = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $output, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $output );
	}

	public function test_canonical_pagination_uses_the_configured_core_pagination_base(): void {
		global $wp_rewrite;

		$old_pagination_base         = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = 'seite';
		$query                       = new WP_Query();
		$query->is_search            = true;
		$query->query_vars['s']      = 'words';
		$query->set( 'paged', 2 );
		$GLOBALS['wp_query'] = $query;

		try {
			ob_start();
			( new Canonical( $this->links, static fn(): bool => false ) )->output();
			$output = (string) ob_get_clean();
		} finally {
			$wp_rewrite->pagination_base = $old_pagination_base;
		}

		self::assertStringContainsString( '/seite/2', $output );
		self::assertStringNotContainsString( '/page/2', $output );
		self::assertStringContainsString( '?s=words', $output );
	}

	public function test_warm_hreflang_generation_adds_no_language_lookup_queries(): void {
		global $wpdb;

		$en = self::factory()->post->create(
			array(
				'post_name'   => 'cached-en',
				'post_status' => 'publish',
			)
		);
		$de = self::factory()->post->create(
			array(
				'post_name'   => 'cached-de',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$this->posts->attach( $en, 'en' );
		$this->posts->attach( $de, 'de', $en );
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $de );
		$query->queried_object_id = $de;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;
		$hreflang                 = $this->hreflang();
		$hreflang->entries();
		$queries_before = $wpdb->num_queries;

		$entries = $hreflang->entries();

		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertSame( $queries_before, $wpdb->num_queries );
	}

	public function test_paginated_non_singular_hreflang_contains_one_page_segment_and_passes_zero_object_id(): void {
		global $wp;

		$old_request = $wp->request;
		$wp->request = 'de/books/page/2';
		$query       = new WP_Query();
		$query->set( 'paged', 2 );
		$query->is_archive           = true;
		$query->is_post_type_archive = true;
		$GLOBALS['wp_query']         = $query;
		$received_object_id          = -1;
		$filter                      = static function ( array $entries, int $object_id ) use ( &$received_object_id ): array {
			$received_object_id = $object_id;

			return $entries;
		};
		add_filter( 'pwmlang_hreflang_entries', $filter, 10, 2 );
		try {
			$entries = $this->hreflang()->entries();
		} finally {
			remove_filter( 'pwmlang_hreflang_entries', $filter, 10 );
			$wp->request = $old_request;
		}

		self::assertSame( 0, $received_object_id );
		self::assertNotEmpty( $entries );
		foreach ( $entries as $url ) {
			self::assertSame( 1, substr_count( $url, '/page/2' ) );
			self::assertStringNotContainsString( '/page/2/page/2', $url );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function language( string $code, string $locale, string $direction, bool $active, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $locale,
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => $direction,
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

	private function hreflang(): Hreflang {
		return new Hreflang(
			$this->languages->catalog,
			$this->groups,
			$this->visibility,
			$this->links,
			$this->context,
			new Cache_Versions()
		);
	}

	private function set_term_language( int $term_id, string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term_id ) );
		clean_term_cache( $term_id );
	}

	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$term_id,
				$taxonomy
			)
		);
	}

	public function test_canonical_and_hreflang_tolerate_false_filter_values_and_array_paged_vars(): void {
		global $wp;

		$old_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$post            = self::factory()->post->create_and_get( array( 'post_status' => 'publish' ) );
		self::assertInstanceOf( WP_Post::class, $post );

		$canonical = new Canonical( $this->links );
		self::assertFalse( $canonical->filter_singular( false, $post ) );

		$this->go_to( home_url( '/en/' ) );
		$old_request = $wp->request;
		$wp->request = 'en/page/2';
		set_query_var( 'paged', array( '2' ) );
		try {
			$entries = $this->hreflang()->entries();
			self::assertIsArray( $entries );
		} finally {
			set_query_var( 'paged', 0 );
			$wp->request = $old_request;
			$_SERVER['REQUEST_URI'] = '/';
			do_action( 'init' );
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush();
			if ( null === $old_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $old_request_uri;
			}
			restore_current_locale();
		}
	}
}
