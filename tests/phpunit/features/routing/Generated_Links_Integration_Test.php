<?php
/**
 * Contextual generated-link integration tests.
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
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

final class Generated_Links_Integration_Test extends WP_UnitTestCase {

	private Scoped_Context $context;

	private Link_Resolver $links;

	private Post_Translations $posts;

	private Term_Translations $terms;

	private Test_Language_Runtime $languages;

	private Content_Mode_Registry $modes;

	private Hreflang $hreflang;

	public function set_up(): void {
		parent::set_up();
		update_option( 'permalink_structure', '/%postname%/' );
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
					'post'       => 'linked',
					'page'       => 'linked',
					'attachment' => 'linked',
				),
				'taxonomy_modes'   => array( 'category' => 'linked' ),
			),
			false
		);
		wp_cache_flush();

		$languages                = Test_Service_Factory::languages();
		$this->languages          = $languages;
		$this->modes              = Test_Service_Factory::modes();
		$this->context            = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->posts              = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$this->terms              = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$paths                    = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$this->links              = Link_Resolver_Test_Factory::create(
			$languages->catalog,
			$languages->availability,
			$this->modes,
			$this->posts,
			$this->terms,
			$this->context,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Integrated_Link_Projector( $this->languages->catalog, $this->languages->availability, $this->context, $paths ),
			Test_Service_Factory::database()
		);
		$database        = Test_Service_Factory::database();
		$term_identities = new Term_Identity_Reader( $database );
		$visibility      = new Translation_Visibility_Policy(
			$this->modes,
			$languages->availability,
			new Post_Language_Reader( $database ),
			new Term_Language_Reader( $database ),
			$term_identities
		);
		$this->hreflang  = new Hreflang(
			$languages->catalog,
			new Translation_Group_Read_Model( $database, $languages->availability, $term_identities ),
			$visibility,
			$this->links,
			$this->context,
			new Cache_Versions()
		);
	}

	public function tear_down(): void {
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_contextual_post_resolution_uses_current_then_default_then_original(): void {
		$english = self::factory()->post->create(
			array(
				'post_name'   => 'service',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'dienst',
				'post_status' => 'publish',
			)
		);
		$french  = self::factory()->post->create(
			array(
				'post_name'   => 'service-fr',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->set_post_language( $french, 'fr' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );

		self::assertStringContainsString( '/de/dienst', $this->links->post_url( $english ) );

		$this->context->replace( new Language_Context( 'fr', false, 'folder' ) );
		self::assertStringContainsString( '/en/service', $this->links->post_url( $german ) );
		self::assertStringContainsString( '/fr/service-fr', $this->links->post_url( $french ) );
		self::assertStringContainsString( '/en/service', $this->links->exact_post_url( $english ) );
	}

	public function test_staged_target_rows_keep_old_generated_links_and_hreflang_folder(): void {
		global $wpdb;

		$english = self::factory()->post->create(
			array(
				'post_name'   => 'service',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'dienst',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );
		$this->languages->plan_code_change( 'de', 'it' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'it' ), array( 'ID' => $german ) );
		$wpdb->update(
			$wpdb->prefix . 'pwmlang_post_translations',
			array( 'language' => 'it' ),
			array( 'post_id' => $german )
		);
		( new Cache_Versions() )->bump( 'posts' );
		clean_post_cache( $german );

		self::assertStringContainsString( '/de/dienst', $this->links->post_url( $english ) );
		self::assertStringContainsString( '/de/dienst', $this->links->exact_post_url( $german ) );
		self::assertStringNotContainsString( '/it/', $this->links->exact_post_url( $german ) );

		$query                    = new WP_Query();
		$query->queried_object    = get_post( $german );
		$query->queried_object_id = $german;
		$query->is_single         = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;
		$entries                  = $this->hreflang->entries();
		self::assertStringContainsString( '/de/dienst', $entries['de-DE'] );
	}

	public function test_term_and_attachment_links_resolve_contextually(): void {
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

		$parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en_id  = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $parent,
				'post_name'   => 'file-en',
				'post_status' => 'inherit',
			)
		);
		$de_id  = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $parent,
				'post_name'   => 'file-de',
				'post_status' => 'inherit',
			)
		);
		$this->set_post_language( $en_id, 'en' );
		$this->set_post_language( $de_id, 'de' );
		$this->posts->attach( $en_id, 'en' );
		$this->posts->attach( $de_id, 'de', $en_id );

		self::assertStringContainsString( '/de/', $this->links->term_url( $en ) );
		self::assertStringContainsString( 'cat=' . $de, $this->links->term_url( $en ) );
		self::assertStringContainsString( '/de/', $this->links->post_url( $en_id ) );
		self::assertStringContainsString( 'attachment_id=' . $de_id, $this->links->post_url( $en_id ) );
	}

	public function test_media_row_view_action_uses_the_supplied_linked_attachment_language(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'shared-media-row-slug',
				'post_status' => 'inherit',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'shared-media-row-slug',
				'post_status' => 'inherit',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );
		$this->context->replace( new Language_Context( null, true, 'admin' ) );

		$contextual = $this->links->post_url( $german );
		$actions    = $this->links->filter_media_row_actions(
			array(
				'view' => '<a class="core-view" href="' . esc_url( $contextual ) . '" aria-label="View attachment" rel="bookmark">View</a>',
				'copy' => '<button type="button">Copy URL</button>',
			),
			get_post( $german )
		);

		self::assertStringContainsString( '/en/', $contextual );
		self::assertStringContainsString( 'attachment_id=' . $english, $contextual );
		self::assertStringContainsString( 'href="' . esc_url( $this->links->exact_post_url( $german ) ) . '"', $actions['view'] );
		self::assertStringContainsString( '/de/', $actions['view'] );
		self::assertStringContainsString( 'attachment_id=' . $german, $actions['view'] );
		self::assertStringContainsString( 'class="core-view"', $actions['view'] );
		self::assertStringContainsString( 'aria-label="View attachment"', $actions['view'] );
		self::assertStringContainsString( 'rel="bookmark"', $actions['view'] );
		self::assertSame( '<button type="button">Copy URL</button>', $actions['copy'] );
	}

	public function test_media_row_view_action_respects_an_absent_or_disabled_core_link(): void {
		$attachment_id = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_name'   => 'disabled-media-row-link',
				'post_status' => 'inherit',
			)
		);
		$this->set_post_language( $attachment_id, 'de' );
		$this->posts->attach( $attachment_id, 'de' );
		$attachment = get_post( $attachment_id );

		self::assertSame(
			array( 'copy' => 'Copy URL' ),
			$this->links->filter_media_row_actions( array( 'copy' => 'Copy URL' ), $attachment )
		);

		$disable = static fn( string $_url, int $post_id ): string => $attachment_id === $post_id ? '' : $_url;
		add_filter( 'attachment_link', $disable, 99, 2 );
		try {
			$actions = $this->links->filter_media_row_actions(
				array(
					'view' => '<a href="https://example.test/contextual">View</a>',
					'copy' => 'Copy URL',
				),
				$attachment
			);
		} finally {
			remove_filter( 'attachment_link', $disable, 99 );
		}

		self::assertArrayNotHasKey( 'view', $actions );
		self::assertSame( 'Copy URL', $actions['copy'] );
	}

	/**
	 * @dataProvider non_public_attachment_parent_statuses
	 */
	public function test_attachment_link_fallback_never_selects_inherit_sibling_with_non_public_parent( string $parent_status ): void {
		$public_parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$hidden_parent = self::factory()->post->create( array( 'post_status' => $parent_status ) );
		$english       = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $public_parent,
				'post_name'   => 'visible-file-en',
				'post_status' => 'inherit',
			)
		);
		$german        = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $hidden_parent,
				'post_name'   => 'hidden-file-de',
				'post_status' => 'inherit',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );

		$link = $this->links->post_url( $english );

		self::assertStringContainsString( 'attachment_id=' . $english, $link );
		self::assertStringNotContainsString( 'attachment_id=' . $german, $link );
	}

	/**
	 * @dataProvider non_public_attachment_parent_statuses
	 */
	public function test_attachment_link_fallback_selects_readable_inherit_sibling_for_authorized_editor( string $parent_status ): void {
		$editor        = self::factory()->user->create( array( 'role' => 'editor' ) );
		$public_parent = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$hidden_parent = self::factory()->post->create( array( 'post_status' => $parent_status ) );
		$english       = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $public_parent,
				'post_name'   => 'editor-file-en',
				'post_status' => 'inherit',
			)
		);
		$german        = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $hidden_parent,
				'post_name'   => 'editor-file-de',
				'post_status' => 'inherit',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );

		wp_set_current_user( $editor );
		try {
			self::assertTrue( current_user_can( 'read_post', $german ) );
			$link = $this->links->post_url( $english );
		} finally {
			wp_set_current_user( 0 );
		}

		self::assertStringContainsString( 'attachment_id=' . $german, $link );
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

	public function test_warm_permalink_loop_adds_no_language_lookup_queries(): void {
		global $wpdb;

		$post_ids = array();
		foreach ( array( 'en', 'de', 'en', 'de' ) as $index => $language ) {
			$post_id = self::factory()->post->create(
				array(
					'post_name'   => 'cached-link-' . $index,
					'post_status' => 'publish',
				)
			);
			$this->set_post_language( $post_id, $language );
			$post_ids[] = $post_id;
		}
		foreach ( $post_ids as $post_id ) {
			$this->links->exact_post_url( $post_id );
		}
		$queries_before = $wpdb->num_queries;

		foreach ( $post_ids as $post_id ) {
			self::assertNotSame( '', $this->links->exact_post_url( $post_id ) );
		}

		self::assertSame( $queries_before, $wpdb->num_queries );
	}

	public function test_warm_term_link_loop_adds_no_language_lookup_queries(): void {
		global $wpdb;

		$term_ids = array();
		foreach ( array( 'en', 'de', 'en', 'de' ) as $index => $language ) {
			$term_id = self::factory()->term->create(
				array(
					'taxonomy' => 'category',
					'slug'     => 'cached-term-' . $index,
				)
			);
			$this->set_term_language( $term_id, $language );
			$term_ids[] = $term_id;
		}
		foreach ( $term_ids as $term_id ) {
			$this->links->exact_term_url( $term_id, 'category' );
		}
		$queries_before = $wpdb->num_queries;

		foreach ( $term_ids as $term_id ) {
			self::assertNotSame( '', $this->links->exact_term_url( $term_id, 'category' ) );
		}

		self::assertSame( $queries_before, $wpdb->num_queries );
	}

	/**
	 * @dataProvider contextual_url_families
	 */
	public function test_non_object_frontend_link_families_carry_the_context_folder( string $url ): void {
		self::assertStringContainsString( '/de/', $this->links->contextual_url( $url ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function contextual_url_families(): array {
		return array(
			'home'       => array( home_url( '/' ) ),
			'archive'    => array( home_url( '/books/' ) ),
			'search'     => array( home_url( '/?s=words' ) ),
			'feed'       => array( home_url( '/feed/' ) ),
			'author'     => array( home_url( '/author/editor/' ) ),
			'date'       => array( home_url( '/2026/07/' ) ),
			'pagination' => array( home_url( '/page/2/' ) ),
			'preview'    => array( home_url( '/?p=10&preview=true' ) ),
		);
	}

	public function test_exact_scope_is_nested_exception_safe_and_does_not_change_context(): void {
		$post = self::factory()->post->create(
			array(
				'post_name'   => 'exact',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $post, 'en' );

		$url = $this->links->with_exact_objects(
			fn(): string => $this->links->with_exact_objects(
				fn(): string => $this->links->post_url( $post )
			)
		);

		self::assertStringContainsString( '/en/exact', $url );
		self::assertSame( 'de', $this->context->current()->code );
	}

	public function test_contextual_urls_replace_only_an_active_language_folder(): void {
		$home = rtrim( (string) get_option( 'home' ), '/' );

		self::assertSame( $home . '/de/books/', $this->links->contextual_url( $home . '/en/books/' ) );
		self::assertSame( $home . '/de/fr/books/', $this->links->contextual_url( $home . '/fr/books/' ) );
	}

	public function test_plain_permalinks_leave_contextual_and_exact_urls_unprefixed(): void {
		update_option( 'permalink_structure', '' );
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $post, 'en' );

		self::assertStringNotContainsString( '/de/', $this->links->contextual_url( home_url( '/?s=words' ) ) );
		self::assertStringNotContainsString( '/en/', $this->links->exact_post_url( $post ) );
	}

	public function test_static_front_page_translation_exact_urls_use_language_roots(): void {
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'front-en',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'front-de',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $german );

		self::assertSame( home_url( '/en/' ), $this->links->exact_post_url( $english ) );
		self::assertSame( home_url( '/de/' ), $this->links->exact_post_url( $german ) );
	}

	public function test_unreadable_or_inactive_contextual_translation_falls_back_to_default(): void {
		$english = self::factory()->post->create(
			array(
				'post_name'   => 'public-en',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'draft-de',
				'post_status' => 'draft',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );

		self::assertStringContainsString( '/en/public-en', $this->links->post_url( $german ) );

		wp_update_post(
			array(
				'ID'          => $german,
				'post_status' => 'publish',
			)
		);
		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['de']['active'] = false;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );

		self::assertStringContainsString( '/en/public-en', $this->links->post_url( $german ) );
	}

	public function test_real_preview_link_keeps_the_original_object_and_query_identity(): void {
		$english = self::factory()->post->create(
			array(
				'post_name'   => 'preview-en',
				'post_status' => 'draft',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'preview-de',
				'post_status' => 'draft',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );
		$filter = array( $this->links, 'filter_preview_link' );
		add_filter( 'preview_post_link', $filter, 30, 2 );
		try {
			$link = get_preview_post_link(
				$english,
				array(
					'preview_id'    => $english,
					'preview_nonce' => 'nonce-value',
				),
				rtrim( (string) get_option( 'home' ), '/' ) . '/?p=' . $english
			);
		} finally {
			remove_filter( 'preview_post_link', $filter, 30 );
		}

		self::assertIsString( $link );
		self::assertStringContainsString( '/en/', $link );
		self::assertStringNotContainsString( 'preview-de', $link );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		self::assertSame( (string) $english, $query['p'] );
		self::assertSame( (string) $english, $query['preview_id'] );
		self::assertSame( 'nonce-value', $query['preview_nonce'] );
		self::assertSame( 'true', $query['preview'] );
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

	public function test_matching_active_language_short_circuits_translation_queries_and_avoids_double_prefix(): void {
		global $wpdb;

		$english = self::factory()->post->create(
			array(
				'post_name'   => 'fast-post',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_name'   => 'schnell-beitrag',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $english, 'en' );
		$this->set_post_language( $german, 'de' );

		$this->context->replace( new Language_Context( 'en', false, 'folder' ) );
		$english_post = get_post( $english );
		self::assertInstanceOf( WP_Post::class, $english_post );

		$translation_queries = 0;
		$watcher             = static function ( string $query ) use ( &$translation_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->prefix . 'pwmlang_post_translations' ) ) {
				++$translation_queries;
			}

			return $query;
		};
		add_filter( 'query', $watcher );
		try {
			$url = home_url( '/en/fast-post/' );
			self::assertSame(
				home_url( '/en/fast-post/' ),
				$this->links->filter_post_link( $url, $english_post )
			);
			self::assertSame(
				home_url( '/en/fast-post/' ),
				$this->links->filter_post_link( home_url( '/fast-post/' ), $english_post )
			);
			self::assertSame( 0, $translation_queries );
		} finally {
			remove_filter( 'query', $watcher );
		}

		// Cross-language mapping and front-page collapse remain exact.
		$this->posts->attach( $english, 'en' );
		$this->posts->attach( $german, 'de', $english );
		$this->context->replace( new Language_Context( 'de', false, 'folder' ) );
		self::assertSame(
			home_url( user_trailingslashit( '/de/schnell-beitrag/', 'single' ) ),
			$this->links->filter_post_link( home_url( '/fast-post/' ), $english_post )
		);

		$front_en = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'home-en',
				'post_status' => 'publish',
			)
		);
		$front_de = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'startseite',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $front_en, 'en' );
		$this->set_post_language( $front_de, 'de' );
		$this->posts->attach( $front_en, 'en' );
		$this->posts->attach( $front_de, 'de', $front_en );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_en );
		$front_de_post = get_post( $front_de );
		self::assertInstanceOf( WP_Post::class, $front_de_post );
		self::assertSame(
			home_url( '/de/' ),
			$this->links->filter_post_link( home_url( '/de/startseite/' ), $front_de_post )
		);
	}
}
