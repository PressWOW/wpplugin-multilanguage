<?php
/**
 * Multilingual document metadata integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Document_Language;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;

final class Document_Metadata_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private Scoped_Context $context;
	private Link_Resolver $links;
	private Translation_Group_Read_Model $groups;
	private Translation_Visibility_Policy $visibility;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		update_option( 'permalink_structure', '/%postname%/' );
		$this->seed_languages( array( 'en', 'de', 'ar', 'it', 'es', 'fr' ), 'en', array_combine( array( 'post', 'page', 'attachment' ), array( 'linked', 'linked', 'linked' ) ), array( 'category' => 'linked' ) );
		wp_cache_flush();

		$this->languages  = Test_Service_Factory::languages();
		$modes            = Test_Service_Factory::modes();
		$this->context    = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$posts            = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$terms            = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$paths            = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$this->links      = Link_Resolver_Test_Factory::create( $this->languages->catalog, $this->languages->availability, $modes, $posts, $terms, $this->context, $paths, new Canonical_Redirect_Policy( $paths ), $wpdb );
		$availability     = new Language_Availability( Explicit_Dependency_Test_Factory::settings( $wpdb ) );
		$term_identities  = new Term_Identity_Reader( $wpdb );
		$this->groups     = new Translation_Group_Read_Model( $wpdb, $availability, $term_identities );
		$this->visibility = new Translation_Visibility_Policy( $modes, $availability, new Post_Language_Reader( $wpdb ), new Term_Language_Reader( $wpdb ), $term_identities );
	}

	public function tear_down(): void {
		restore_current_locale();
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
		self::assertSame( 'es_ES', determine_locale() );
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Verifies core WordPress default-domain locale switch.
		$translated = __( 'Invalid parameter.' );
		self::assertNotSame( '', trim( $translated ) );
		self::assertNotSame( 'Invalid parameter.', $translated );
		self::assertInstanceOf( WP_Locale::class, $wp_locale );
		self::assertSame( $wp_locale->get_month( '01' ), wp_date( 'F', strtotime( '2026-01-01 00:00:00 UTC' ), new DateTimeZone( 'UTC' ) ) );

		self::assertTrue( switch_to_locale( 'de_DE' ) );
		self::assertSame( 'de_DE', get_locale() );
		self::assertFalse( $document->restore_frontend_locale() );
		self::assertSame( 'de_DE', get_locale() );
		self::assertSame( 'es_ES', restore_previous_locale() );
		self::assertTrue( $document->restore_frontend_locale() );
		self::assertSame( 'en_US', get_locale() );
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Verifies core WordPress default-domain locale restoration.
		self::assertSame( 'Invalid parameter.', __( 'Invalid parameter.' ) );
	}

	public function test_early_frontend_folder_resolution_and_rest_locale_isolation(): void {
		$this->languages->commands->activate( 'fr', false );
		$observed_language = '';
		$observed_locale   = '';
		$capture           = static function () use ( &$observed_language, &$observed_locale ): void {
			$observed_language = pwmlang_get_current_language();
			$observed_locale   = determine_locale();
		};
		$init_cases        = array( array( '/de/sample-page/', array(), 'de', 'de_DE' ), array( '/fr/sample-page/', array(), 'en', 'en_US' ), array( '/wp-json/wp/v2/posts', array(), null, 'en_US' ), array( '/de/?rest_route=/wp/v2/posts', array( 'rest_route' => '/wp/v2/posts' ), null, 'en_US' ) );

		$this->with_request_state(
			function () use ( $capture, $init_cases, &$observed_language, &$observed_locale ): void {
				$this->with_filter(
					'init',
					$capture,
					static function () use ( $init_cases, &$observed_language, &$observed_locale ): void {
						foreach ( $init_cases as list( $uri, $query, $expected_lang, $expected_locale ) ) {
							$_GET                   = $query;
							$_SERVER['REQUEST_URI'] = $uri;
							do_action( 'init' );
							if ( null !== $expected_lang ) {
								self::assertSame( $expected_lang, $observed_language );
							}
							self::assertSame( $expected_locale, $observed_locale );
						}
						$_GET                   = array();
						$_SERVER['REQUEST_URI'] = '/en/';
						do_action( 'init' );
					}
				);

				$this->context->replace( new Language_Context( 'de', false, 'folder' ) );
				$document = new Document_Language( $this->languages->catalog, $this->context );
				foreach ( array( array( '/wp-json/wp/v2/posts', array() ), array( '/?rest_route=/wp/v2/posts', array( 'rest_route' => '/wp/v2/posts' ) ) ) as list( $uri, $query ) ) {
					$_SERVER['REQUEST_URI'] = $uri;
					$_GET                   = $query;
					self::assertSame( 'en_US', $document->locale( 'en_US' ) );
					self::assertFalse( $document->switch_frontend_locale() );
					self::assertSame( 'en_US', get_locale() );
				}
			},
			true
		);
	}

	public function test_hreflang_filters_published_active_translations_warms_zero_queries_and_escapes(): void {
		$group = array();
		foreach ( array( array( 'en', 'hello', 'publish' ), array( 'de', 'hallo', 'publish' ), array( 'ar', 'arabic', 'draft' ), array( 'it', 'private', 'private' ), array( 'es', 'trashed', 'trash' ), array( 'fr', 'bonjour', 'publish' ) ) as list( $code, $slug, $status ) ) {
			$group[ $code ] = $this->make_post( $slug, null, $status );
		}
		$this->seed_post_group( $group );
		$this->languages->commands->activate( 'fr', false );

		$this->set_queried_object( get_post( $group['de'] ) );
		$hreflang = $this->hreflang();
		$entries  = $hreflang->entries();
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertArrayNotHasKey( 'x-default', $entries );
		self::assertStringContainsString( '/en/hello', $entries['en-US'] );
		self::assertStringContainsString( '/de/hallo', $entries['de-DE'] );

		$warm = $this->count_queries( static fn(): array => $hreflang->entries() );
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $warm['result'] ) );
		self::assertSame( 0, $warm['count'] );

		$received_object_id = -1;
		$filter             = static function ( array $items, int $object_id ) use ( &$received_object_id ): array {
			$received_object_id = $object_id;
			return $items + array(
				'es-ES'       => home_url( '/es/?a=1&b=2' ),
				'x-default'   => home_url( '/' ),
				'not_locale!' => home_url( '/invalid-locale/' ),
				'fr-FR'       => 'javascript:alert(1)',
			);
		};
		$output             = $this->with_filter( 'pwmlang_hreflang_entries', $filter, fn(): string => $this->capture_output( array( $hreflang, 'output' ) ), 10, 2 );

		self::assertStringContainsString( 'hreflang="es-ES"', $output );
		self::assertStringContainsString( 'a=1&#038;b=2', $output );
		foreach ( array( 'x-default', 'not_locale!', 'javascript:' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $output );
		}
		self::assertSame( $group['de'], $received_object_id );
	}

	public function test_hreflang_resolves_term_translations_with_and_without_pagination(): void {
		$terms = array(
			'en' => self::factory()->term->create( array_combine( array( 'taxonomy', 'slug' ), array( 'category', 'news-en' ) ) ),
			'de' => self::factory()->term->create( array_combine( array( 'taxonomy', 'slug' ), array( 'category', 'news-de' ) ) ),
		);
		$this->seed_term_group( 'category', $terms );

		foreach ( array( 0, 2 ) as $paged ) {
			$this->set_queried_object( get_term( $terms['de'], 'category' ), $paged );
			$entries = $this->hreflang()->entries();
			self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
			self::assertStringContainsString( 'cat=' . $terms['en'], $entries['en-US'] );
			self::assertStringContainsString( 'cat=' . $terms['de'], $entries['de-DE'] );
			if ( 1 < $paged ) {
				self::assertStringContainsString( '/page/' . $paged, $entries['en-US'] );
				self::assertStringContainsString( '/page/' . $paged, $entries['de-DE'] );
			}
		}
	}

	/**
	 * @dataProvider attachment_hreflang_parent_statuses
	 */
	public function test_hreflang_attachment_visibility_matches_parent_status( string $parent_status, bool $expected_visible ): void {
		$parent_id   = $this->make_post( 'parent-' . $parent_status, null, $parent_status );
		$attachments = array_combine( array( 'en', 'de' ), array( $this->make_post( 'file-' . $parent_status . '-en', null, 'inherit', 'attachment', $parent_id ), $this->make_post( 'file-' . $parent_status . '-de', null, 'inherit', 'attachment', $parent_id ) ) );
		$this->seed_post_group( $attachments );
		$this->set_queried_object( get_post( $attachments['de'] ) );
		$entries = $this->hreflang()->entries();

		if ( ! $expected_visible ) {
			self::assertSame( array(), $entries );
			return;
		}
		self::assertSame( array( 'en-US', 'de-DE' ), array_keys( $entries ) );
		self::assertStringContainsString( 'attachment_id=' . $attachments['en'], $entries['en-US'] );
		self::assertStringContainsString( 'attachment_id=' . $attachments['de'], $entries['de-DE'] );
	}

	/** @return array<string, array{string, bool}> */
	public static function attachment_hreflang_parent_statuses(): array {
		return array(
			'publish parent' => array( 'publish', true ),
			'draft parent'   => array( 'draft', false ),
			'private parent' => array( 'private', false ),
		);
	}

	public function test_singular_attachment_and_non_singular_canonical_behavior(): void {
		global $wp_rewrite;

		$post     = $this->make_post( 'hallo', 'de' );
		$post_obj = get_post( $post );
		$this->set_queried_object( $post_obj );
		$canonical = new Canonical( $this->links );
		$base      = trailingslashit( $this->links->exact_post_url( $post ) );
		self::assertStringContainsString( '/de/hallo', $canonical->filter_singular( home_url( '/wrong/' ), $post_obj ) );
		self::assertSame( '', $this->capture_output( array( $canonical, 'output' ) ) );
		self::assertSame( $base . '2/', $canonical->filter_singular( $base . '2/', $post_obj ) );
		self::assertSame( $base . 'comment-page-3/', $canonical->filter_singular( $base . 'comment-page-3/', $post_obj ) );
		self::assertFalse( $canonical->filter_singular( false, $post_obj ) );

		$attachment = $this->make_post( 'file-de', 'de', 'inherit', 'attachment', $this->make_post( 'att-parent' ) );
		$this->set_queried_object( get_post( $attachment ) );
		$att_output = $this->capture_output( array( new Canonical( $this->links, static fn(): bool => false ), 'output' ) );
		self::assertSame( 1, substr_count( $att_output, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $att_output );

		$query                  = new WP_Query();
		$query->is_search       = true;
		$query->query_vars['s'] = 'words';
		$this->set_wp_query( $query );
		$search_output = $this->capture_output( array( new Canonical( $this->links, static fn(): bool => false ), 'output' ) );
		self::assertSame( 1, substr_count( $search_output, 'rel="canonical"' ) );
		self::assertStringContainsString( '/de/', $search_output );
		self::assertSame( '', $this->capture_output( array( new Canonical( $this->links, static fn(): bool => true ), 'output' ) ) );

		$old_base                    = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = 'seite';
		$query->set( 'paged', 2 );
		try {
			$paged_output = $this->capture_output( array( new Canonical( $this->links, static fn(): bool => false ), 'output' ) );
		} finally {
			$wp_rewrite->pagination_base = $old_base;
		}
		self::assertStringContainsString( '/seite/2', $paged_output );
		self::assertStringNotContainsString( '/page/2', $paged_output );
		self::assertStringContainsString( '?s=words', $paged_output );
	}

	public function test_canonical_output_defers_when_pwmlang_canonical_is_owned_filter_returns_true(): void {
		$query                  = new WP_Query();
		$query->is_search       = true;
		$query->query_vars['s'] = 'words';
		$this->set_wp_query( $query );

		$canonical = new Canonical( $this->links );
		self::assertSame( 1, substr_count( $this->capture_output( array( $canonical, 'output' ) ), 'rel="canonical"' ) );
		$suppressed = $this->with_filter( 'pwmlang_canonical_is_owned', '__return_true', fn(): string => $this->capture_output( array( $canonical, 'output' ) ) );
		self::assertSame( '', $suppressed );
	}

	public function test_paginated_non_singular_hreflang_and_array_paged_query_var(): void {
		global $wp;

		$this->with_request_state(
			function () use ( $wp ): void {
				$wp->request = 'de/books/page/2';
				$query       = new WP_Query();
				$query->set( 'paged', 2 );
				$query->is_archive           = true;
				$query->is_post_type_archive = true;
				$this->set_wp_query( $query );

				$received_object_id = -1;
				$filter             = static function ( array $entries, int $object_id ) use ( &$received_object_id ): array {
					$received_object_id = $object_id;
					return $entries;
				};
				$entries            = $this->with_filter( 'pwmlang_hreflang_entries', $filter, fn(): array => $this->hreflang()->entries(), 10, 2 );
				self::assertSame( 0, $received_object_id );
				self::assertNotEmpty( $entries );
				foreach ( $entries as $url ) {
					self::assertSame( 1, substr_count( $url, '/page/2' ) );
					self::assertStringNotContainsString( '/page/2/page/2', $url );
				}

				$this->go_to( home_url( '/en/' ) );
				$wp->request = 'en/page/2';
				set_query_var( 'paged', array( '2' ) );
				try {
					self::assertIsArray( $this->hreflang()->entries() );
				} finally {
					set_query_var( 'paged', 0 );
				}
			},
			true
		);
	}

	private function with_request_state( callable $callback, bool $reinit = false ): void {
		global $wp;

		$old_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshots superglobal for test restoration.
		$old_get     = $_GET;
		$old_request = $wp->request;
		try {
			$callback();
		} finally {
			$_GET        = $old_get;
			$wp->request = $old_request;
			if ( $reinit ) {
				$_SERVER['REQUEST_URI'] = '/';
				do_action( 'init' );
			}
			if ( null === $old_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $old_request_uri;
			}
			restore_current_locale();
		}
	}

	private function make_post( string $slug, ?string $language = null, string $status = 'publish', string $type = 'post', int $parent_id = 0 ): int {
		$args = array_combine( array( 'post_type', 'post_status', 'post_name' ), array( $type, $status, $slug ) );
		if ( 0 < $parent_id ) {
			$args['post_parent'] = $parent_id;
		}
		$post_id = self::factory()->post->create( $args );
		if ( null !== $language ) {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}

	private function set_wp_query( WP_Query $query ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates active WP_Query for document metadata tests.
		$GLOBALS['wp_query'] = $query;
	}

	private function set_queried_object( WP_Post|WP_Term $queried, int $paged = 0 ): void {
		$query                 = new WP_Query();
		$query->queried_object = $queried;
		if ( $queried instanceof WP_Term ) {
			$query->queried_object_id = $queried->term_id;
			$query->is_category       = true;
			$query->is_archive        = true;
		} else {
			$query->queried_object_id = $queried->ID;
			$query->is_singular       = true;
			$query->is_attachment     = 'attachment' === $queried->post_type;
			$query->is_single         = 'attachment' !== $queried->post_type;
		}
		if ( 0 < $paged ) {
			$query->set( 'paged', $paged );
		}
		$this->set_wp_query( $query );
	}

	private function capture_output( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}

	private function hreflang(): Hreflang {
		return new Hreflang( $this->languages->catalog, $this->groups, $this->visibility, $this->links, $this->context, new Cache_Versions() );
	}
}
