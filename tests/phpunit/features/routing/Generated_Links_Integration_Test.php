<?php
/**
 * Contextual generated-link integration tests.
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
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;

final class Generated_Links_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Scoped_Context $context;
	private Link_Resolver $links;
	private Test_Language_Runtime $languages;
	private Hreflang $hreflang;

	public function set_up(): void {
		parent::set_up();
		update_option( 'permalink_structure', '/%postname%/' );
		$this->seed_languages(
			array( 'en', 'de', self::language( 'fr', active: false, flag: '' ) ),
			'en',
			array(
				'post'       => 'linked',
				'page'       => 'linked',
				'attachment' => 'linked',
			),
			array( 'category' => 'linked' )
		);
		wp_cache_flush();

		$database        = Test_Service_Factory::database();
		$this->languages = Test_Service_Factory::languages();
		$modes           = Test_Service_Factory::modes();
		$this->context   = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$posts           = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$terms           = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$paths           = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$this->links     = Link_Resolver_Test_Factory::create( $this->languages->catalog, $this->languages->availability, $modes, $posts, $terms, $this->context, $paths, new Canonical_Redirect_Policy( $paths ), $database );
		$term_identities = new Term_Identity_Reader( $database );
		$visibility      = new Translation_Visibility_Policy( $modes, $this->languages->availability, new Post_Language_Reader( $database ), new Term_Language_Reader( $database ), $term_identities );
		$this->hreflang  = new Hreflang( $this->languages->catalog, new Translation_Group_Read_Model( $database, $this->languages->availability, $term_identities ), $visibility, $this->links, $this->context, new Cache_Versions() );
	}

	public function tear_down(): void {
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_contextual_post_resolution_and_staged_code_change_links(): void {
		global $wpdb;

		$pair   = $this->seed_post_pair( 'service', 'dienst' );
		$french = $this->make_post( 'service-fr', 'fr' );

		self::assertStringContainsString( '/de/dienst', $this->links->post_url( $pair['en'] ) );
		$this->context->replace( new Language_Context( 'fr', false, 'folder' ) );
		self::assertStringContainsString( '/en/service', $this->links->post_url( $pair['de'] ) );
		self::assertStringContainsString( '/fr/service-fr', $this->links->post_url( $french ) );
		self::assertStringContainsString( '/en/service', $this->links->exact_post_url( $pair['en'] ) );

		$this->context->replace( new Language_Context( 'de', false, 'folder' ) );
		$this->languages->mutations->plan_code_change( 'de', 'it' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'it' ), array( 'ID' => $pair['de'] ) );
		$wpdb->update( $wpdb->prefix . 'pwmlang_post_translations', array( 'language' => 'it' ), array( 'post_id' => $pair['de'] ) );
		( new Cache_Versions() )->bump( 'posts' );
		clean_post_cache( $pair['de'] );

		self::assertStringContainsString( '/de/dienst', $this->links->post_url( $pair['en'] ) );
		self::assertStringContainsString( '/de/dienst', $this->links->exact_post_url( $pair['de'] ) );
		self::assertStringNotContainsString( '/it/', $this->links->exact_post_url( $pair['de'] ) );

		$query                    = new WP_Query();
		$query->queried_object    = get_post( $pair['de'] );
		$query->queried_object_id = $pair['de'];
		$query->is_single         = true;
		$query->is_singular       = true;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates singular WP_Query for hreflang test.
		$GLOBALS['wp_query'] = $query;
		self::assertStringContainsString( '/de/dienst', $this->hreflang->entries()['de-DE'] );
	}

	public function test_term_and_attachment_links_resolve_contextually(): void {
		$en = $this->make_category( 'news-en' );
		$de = $this->make_category( 'news-de' );
		$this->seed_term_group(
			'category',
			array(
				'en' => $en,
				'de' => $de,
			)
		);
		$parent      = $this->make_post( 'att-parent' );
		$attachments = $this->seed_attachment_pair( $parent, $parent );

		self::assertStringContainsString( '/de/', $this->links->term_url( $en ) );
		self::assertStringContainsString( 'cat=' . $de, $this->links->term_url( $en ) );
		self::assertStringContainsString( '/de/', $this->links->post_url( $attachments['en'] ) );
		self::assertStringContainsString( 'attachment_id=' . $attachments['de'], $this->links->post_url( $attachments['en'] ) );
	}

	public function test_media_row_view_action_uses_exact_language_and_respects_absent_or_disabled_links(): void {
		$attachments = $this->seed_attachment_pair( 0, 0, 'shared-media-row-slug', true );
		$de_id       = $attachments['de'];
		$de_post     = get_post( $de_id );
		$this->context->replace( new Language_Context( null, true, 'admin' ) );

		$contextual = $this->links->post_url( $de_id );
		$actions    = $this->links->filter_media_row_actions(
			array(
				'view' => '<a class="core-view" href="' . esc_url( $contextual ) . '" aria-label="View attachment" rel="bookmark">View</a>',
				'copy' => '<button type="button">Copy URL</button>',
			),
			$de_post
		);

		self::assertStringContainsString( '/en/', $contextual );
		self::assertStringContainsString( 'attachment_id=' . $attachments['en'], $contextual );
		foreach ( array( 'href="' . esc_url( $this->links->exact_post_url( $de_id ) ) . '"', '/de/', 'attachment_id=' . $de_id, 'class="core-view"', 'aria-label="View attachment"', 'rel="bookmark"' ) as $needle ) {
			self::assertStringContainsString( $needle, $actions['view'] );
		}
		self::assertSame( '<button type="button">Copy URL</button>', $actions['copy'] );
		self::assertSame( array( 'copy' => 'Copy URL' ), $this->links->filter_media_row_actions( array( 'copy' => 'Copy URL' ), $de_post ) );

		$disabled = $this->with_filter(
			'attachment_link',
			static fn( string $_url, int $post_id ): string => $de_id === $post_id ? '' : $_url,
			fn(): array => $this->links->filter_media_row_actions(
				array(
					'view' => '<a href="https://example.test/contextual">View</a>',
					'copy' => 'Copy URL',
				),
				$de_post
			),
			99,
			2
		);
		self::assertArrayNotHasKey( 'view', $disabled );
		self::assertSame( 'Copy URL', $disabled['copy'] );
	}

	/**
	 * @dataProvider attachment_parent_visibility_cases
	 */
	public function test_attachment_link_fallback_respects_parent_visibility_by_role( string $parent_status, bool $as_editor ): void {
		$attachments = $this->seed_attachment_pair(
			$this->make_post( 'pub-parent' ),
			$this->make_post( 'hidden-parent', null, 'post', $parent_status )
		);

		if ( $as_editor ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			self::assertTrue( current_user_can( 'read_post', $attachments['de'] ) );
			self::assertStringContainsString( 'attachment_id=' . $attachments['de'], $this->links->post_url( $attachments['en'] ) );
		} else {
			$link = $this->links->post_url( $attachments['en'] );
			self::assertStringContainsString( 'attachment_id=' . $attachments['en'], $link );
			self::assertStringNotContainsString( 'attachment_id=' . $attachments['de'], $link );
		}
	}

	/** @return array<string, array{string, bool}> */
	public static function attachment_parent_visibility_cases(): array {
		return array(
			'anon draft parent'     => array( 'draft', false ),
			'anon private parent'   => array( 'private', false ),
			'editor draft parent'   => array( 'draft', true ),
			'editor private parent' => array( 'private', true ),
		);
	}

	/**
	 * @dataProvider warm_link_loop_kinds
	 */
	public function test_warm_object_link_loop_adds_no_language_lookup_queries( string $kind ): void {
		$ids = array();
		foreach ( array( 'en', 'de', 'en', 'de' ) as $index => $language ) {
			$ids[] = 'post' === $kind ? $this->make_post( 'cached-link-' . $index, $language ) : $this->make_category( 'cached-term-' . $index, $language );
		}
		$resolve = 'post' === $kind ? fn( int $id ): string => $this->links->exact_post_url( $id ) : fn( int $id ): string => $this->links->exact_term_url( $id, 'category' );

		foreach ( $ids as $id ) {
			$resolve( $id );
		}
		$warm = $this->count_queries(
			static function () use ( $ids, $resolve ): void {
				foreach ( $ids as $id ) {
					self::assertNotSame( '', $resolve( $id ) );
				}
			}
		);
		self::assertSame( 0, $warm['count'] );
	}

	/** @return array<string, array{string}> */
	public static function warm_link_loop_kinds(): array {
		return array(
			'post permalinks' => array( 'post' ),
			'term links'      => array( 'term' ),
		);
	}

	public function test_non_object_contextual_urls_prefix_and_replace_active_folders_only(): void {
		$home = rtrim( (string) get_option( 'home' ), '/' );
		foreach ( array( '/', '/books/', '/?s=words', '/feed/', '/author/editor/', '/2026/07/', '/page/2/', '/?p=10&preview=true' ) as $path ) {
			self::assertStringContainsString( '/de/', $this->links->contextual_url( $home . $path ), $path );
		}
		self::assertSame( $home . '/de/books/', $this->links->contextual_url( $home . '/en/books/' ) );
		self::assertSame( $home . '/de/fr/books/', $this->links->contextual_url( $home . '/fr/books/' ) );
	}

	public function test_exact_scope_plain_permalinks_and_static_front_page_urls(): void {
		$post = $this->make_post( 'exact', 'en' );
		$url  = $this->links->with_exact_objects(
			fn(): string => $this->links->with_exact_objects( fn(): string => $this->links->post_url( $post ) )
		);
		self::assertStringContainsString( '/en/exact', $url );
		self::assertSame( 'de', $this->context->current()->code );

		$front = $this->seed_post_pair( 'front-en', 'front-de', 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front['de'] );
		self::assertSame( home_url( '/en/' ), $this->links->exact_post_url( $front['en'] ) );
		self::assertSame( home_url( '/de/' ), $this->links->exact_post_url( $front['de'] ) );

		update_option( 'permalink_structure', '' );
		self::assertStringNotContainsString( '/de/', $this->links->contextual_url( home_url( '/?s=words' ) ) );
		self::assertStringNotContainsString( '/en/', $this->links->exact_post_url( $post ) );
	}

	public function test_unreadable_inactive_fallback_and_real_preview_link_identity(): void {
		$preview_pair = $this->seed_post_pair( 'preview-en', 'preview-de', 'post', 'draft', 'draft' );
		$link         = $this->with_filter(
			'preview_post_link',
			array( $this->links, 'filter_preview_link' ),
			static fn(): ?string => get_preview_post_link(
				$preview_pair['en'],
				array(
					'preview_id'    => $preview_pair['en'],
					'preview_nonce' => 'nonce-value',
				),
				rtrim( (string) get_option( 'home' ), '/' ) . '/?p=' . $preview_pair['en']
			),
			30,
			2
		);

		self::assertIsString( $link );
		self::assertStringContainsString( '/en/', $link );
		self::assertStringNotContainsString( 'preview-de', $link );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		self::assertSame( (string) $preview_pair['en'], $query['p'] );
		self::assertSame( (string) $preview_pair['en'], $query['preview_id'] );
		self::assertSame( 'nonce-value', $query['preview_nonce'] );
		self::assertSame( 'true', $query['preview'] );

		$pair = $this->seed_post_pair( 'public-en', 'draft-de', 'post', 'publish', 'draft' );
		self::assertStringContainsString( '/en/public-en', $this->links->post_url( $pair['de'] ) );

		wp_update_post(
			array(
				'ID'          => $pair['de'],
				'post_status' => 'publish',
			)
		);
		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['de']['active'] = false;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		self::assertStringContainsString( '/en/public-en', $this->links->post_url( $pair['de'] ) );
	}

	public function test_matching_active_language_short_circuits_translation_queries_and_avoids_double_prefix(): void {
		global $wpdb;

		$english = $this->make_post( 'fast-post', 'en' );
		$german  = $this->make_post( 'schnell-beitrag', 'de' );

		$this->context->replace( new Language_Context( 'en', false, 'folder' ) );
		$english_post = get_post( $english );
		self::assertInstanceOf( WP_Post::class, $english_post );

		$captured = $this->count_queries(
			function () use ( $english_post ): void {
				self::assertSame( home_url( '/en/fast-post/' ), $this->links->filter_post_link( home_url( '/en/fast-post/' ), $english_post ) );
				self::assertSame( home_url( '/en/fast-post/' ), $this->links->filter_post_link( home_url( '/fast-post/' ), $english_post ) );
			}
		);
		self::assertSame(
			array(),
			array_filter( $captured['queries'], static fn( string $q ): bool => str_contains( $q, $wpdb->prefix . 'pwmlang_post_translations' ) )
		);

		$this->seed_post_group(
			array(
				'en' => $english,
				'de' => $german,
			)
		);
		$this->context->replace( new Language_Context( 'de', false, 'folder' ) );
		self::assertSame(
			home_url( user_trailingslashit( '/de/schnell-beitrag/', 'single' ) ),
			$this->links->filter_post_link( home_url( '/fast-post/' ), $english_post )
		);

		$front = $this->seed_post_pair( 'home-en', 'startseite', 'page' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front['en'] );
		$front_de_post = get_post( $front['de'] );
		self::assertInstanceOf( WP_Post::class, $front_de_post );
		self::assertSame( home_url( '/de/' ), $this->links->filter_post_link( home_url( '/de/startseite/' ), $front_de_post ) );
	}

	private function make_post( string $slug, ?string $language = null, string $type = 'post', string $status = 'publish', int $parent_id = 0 ): int {
		$args = array(
			'post_type'   => $type,
			'post_status' => $status,
			'post_name'   => $slug,
		);
		if ( 0 < $parent_id ) {
			$args['post_parent'] = $parent_id;
		}
		$post_id = self::factory()->post->create( $args );
		if ( null !== $language ) {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}

	private function make_category( string $slug, ?string $language = null ): int {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => $slug,
			)
		);
		if ( null !== $language ) {
			$this->set_term_language( $term_id, 'category', $language );
		}
		return $term_id;
	}

	/** @return array{en: int, de: int} */
	private function seed_post_pair( string $en_slug, string $de_slug, string $type = 'post', string $en_status = 'publish', string $de_status = 'publish' ): array {
		$group = array(
			'en' => $this->make_post( $en_slug, null, $type, $en_status ),
			'de' => $this->make_post( $de_slug, null, $type, $de_status ),
		);
		$this->seed_post_group( $group );
		return $group;
	}

	/** @return array{en: int, de: int} */
	private function seed_attachment_pair( int $en_parent, int $de_parent, string $slug = 'file', bool $shared_slug = false ): array {
		$group = array(
			'en' => $this->make_post( $shared_slug ? $slug : $slug . '-en', null, 'attachment', 'inherit', $en_parent ),
			'de' => $this->make_post( $shared_slug ? $slug : $slug . '-de', null, 'attachment', 'inherit', $de_parent ),
		);
		$this->seed_post_group( $group );
		return $group;
	}
}
