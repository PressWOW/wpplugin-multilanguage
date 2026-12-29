<?php
/**
 * Per-user administration language context tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Admin_Bar;
use PressWOW\MultiLanguage\Admin\Admin_Context;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Query\Language_Query_Context;

final class Admin_Context_Integration_Test extends Integration_Test_Case {

	private Test_Language_Runtime $languages;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'de', 'en' ), 'de' );
		$this->languages = Test_Service_Factory::languages();
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_context_defaults_to_all_persists_active_languages_and_computes_safe_selection_urls(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'default' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );

		self::assertSame( 'all', $context->selected() );
		self::assertSame( 'de', $context->new_content_language( 'de', 42, null ) );
		self::assertTrue( $context->select( 'en' ) );
		self::assertSame( 'en', get_user_meta( $user, Admin_Context::USER_META, true ) );
		self::assertSame( 'en', $scoped->current()->code );
		self::assertSame( 'en', $context->new_content_language( 'de', 43, null ) );
		self::assertFalse( $context->select( 'zz' ) );
		self::assertSame( 'en', $context->selected() );
		$context->select( 'de' );
		self::assertSame( 'en', $context->new_content_language( 'en', 44, null ), 'An explicit earlier filter must outrank the admin fallback.' );

		foreach ( array( array( admin_url( 'post.php?post=59&action=edit' ), admin_url( 'post.php?post=59&action=edit' ) ), array( home_url( '/account/' ), admin_url() ) ) as [ $input, $expected_redirect ] ) {
			$query = array();
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $context->selection_url( 'en', $input ) ), PHP_URL_QUERY ), $query );
			self::assertSame( array( 'pwmlang_set_admin_language', 'en', $expected_redirect ), array( $query['action'] ?? null, $query['language'] ?? null, $query['redirect_to'] ?? null ) );
			self::assertArrayHasKey( '_wpnonce', $query );
		}
	}

	public function test_admin_bar_uses_flags_and_native_names_for_language_contexts(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$this->languages->commands->add( self::language( 'fr', position: 2, flag: '' ) );
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$context = new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( 'de', false, 'admin' ) ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		set_current_screen( 'edit.php' );

		$flags    = new Flag_Registry( 'https://example.test/plugin/' );
		$bar      = $this->render_admin_bar( $context, $flags );
		$expected = array(
			array( 'pwmlang-language', array( 'assets/flags/de.svg', '>Deutsch<' ), array() ),
			array( 'pwmlang-language-de', array( 'assets/flags/de.svg', '>Deutsch<' ), array() ),
			array( 'pwmlang-language-en', array( 'assets/flags/en.svg', '>English<' ), array() ),
			array( 'pwmlang-language-fr', array( 'pwmlang-admin-bar__flag--empty', '>Français<' ), array() ),
			array( 'pwmlang-language-all', array( 'pwmlang-admin-bar__globe', '<svg', 'pwmlang-admin-bar__name' ), array( '<img' ) ),
		);
		foreach ( $expected as [ $node_id, $includes, $excludes ] ) {
			$this->assert_bar_node( $bar, $node_id, $includes, $excludes );
		}
		$context->select( 'all' );
		$this->assert_bar_node( $this->render_admin_bar( $context, $flags ), 'pwmlang-language', array( 'pwmlang-admin-bar__globe', '<svg' ), array( '<img' ) );
	}

	public function test_selected_context_assigns_real_new_posts_and_updates_keep_their_language(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'en' );
		Test_Service_Factory::linked_activator( $this->languages, Job_Store_Test_Factory::create() )->activate_post_type( 'post' );

		$post_id = wp_insert_post( array( 'post_title' => 'Admin context post' ) );
		self::assertIsInt( $post_id );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		wp_update_post( array_combine( array( 'ID', 'post_title' ), array( $post_id, 'Updated' ) ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
	}

	public function test_admin_rest_context_requires_an_authenticated_admin_referer(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'default' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'en' );

		self::assertNull( $this->dispatch( $context, 'GET', '/wp/v2/posts', null, static fn(): string => 'not-run-by-this-filter' ) );
		self::assertSame( 'de', $scoped->current()->code );

		$query_context = new Language_Query_Context( $this->languages->catalog, $this->languages->availability, new Context_Resolver( fn( string $code ): bool => null !== $this->languages->catalog->get( $code ), fn(): string => $this->languages->catalog->default()?->code ?? '', new Query_Guard() ), $scoped );
		$resolved      = $this->dispatch(
			$context,
			'GET',
			'/wp/v2/posts',
			admin_url( 'edit.php' ),
			static function () use ( $query_context, $scoped ): string {
				self::assertSame( 'admin-rest', $scoped->current()->source );
				return (string) $query_context->resolve( false, null, true, true )->code;
			}
		);
		self::assertSame( array( 'en', 'de' ), array( $resolved, $scoped->current()->code ) );
	}

	/** @dataProvider rest_route_context_matrix */
	public function test_editor_rest_context_matrix_scopes_only_matching_editor_routes( array $post_types, array $taxonomies, string $method, string $route, string $referer_type, string $expected_source, ?string $expected_code, string $assignment_probe ): void {
		[ $context, $scoped, , $editor_referer ] = $this->editor_context_fixture( $post_types, $taxonomies );
		$referer                                 = match ( $referer_type ) {
			'editor'     => $editor_referer,
			'terms_list' => admin_url( 'edit-tags.php?taxonomy=category' ),
			'upload'     => admin_url( 'upload.php' ),
		};
		$probe  = static fn(): array => array(
			$scoped->current()->source,
			$scoped->current()->code,
			match ( $assignment_probe ) {
				'term'    => $context->new_term_language( 'de', 'category', array() ),
				'content' => $context->new_content_language( 'de', 0, null ),
				default   => '',
			},
		);
		$result = $this->dispatch( $context, $method, $route, $referer, $probe );
		self::assertSame( array( $expected_source, $expected_code ), array( $result[0], $result[1] ) );
		if ( '' !== $assignment_probe ) {
			self::assertSame( 'en', $result[2] );
		}
		self::assertTrue( $scoped->current()->all_languages );
	}

	/** @return array<string, array{array<int, string>, array<int, string>, string, string, string, string, ?string, string}> */
	public function rest_route_context_matrix(): array {
		return array(
			'linked taxonomy collection from post editor' => array( array( 'post' ), array( 'category' ), 'GET', '/wp/v2/categories', 'editor', 'editor-rest', 'en', 'term' ),
			'privileged settings route from post editor'  => array( array( 'post' ), array( 'category' ), 'POST', '/pwmlang/v1/settings', 'editor', 'admin-rest', null, '' ),
			'taxonomy collection from edit-tags screen'   => array( array( 'post' ), array( 'category' ), 'GET', '/wp/v2/categories', 'terms_list', 'admin-rest', null, '' ),
			'media POST from post editor'                 => array( array( 'post', 'attachment' ), array(), 'POST', '/wp/v2/media', 'editor', 'editor-rest', 'en', 'content' ),
			'media sideload POST from post editor'        => array( array( 'post', 'attachment' ), array(), 'POST', '/wp/v2/media/123/sideload', 'editor', 'editor-rest', 'en', 'content' ),
			'media finalize POST from post editor'        => array( array( 'post', 'attachment' ), array(), 'POST', '/wp/v2/media/123/finalize', 'editor', 'editor-rest', 'en', 'content' ),
			'media GET from post editor stays admin-rest' => array( array( 'post', 'attachment' ), array(), 'GET', '/wp/v2/media', 'editor', 'admin-rest', null, '' ),
			'media POST from media library stays admin'   => array( array( 'post', 'attachment' ), array(), 'POST', '/wp/v2/media', 'upload', 'admin-rest', null, '' ),
		);
	}

	public function test_quick_edit_creates_and_reuses_tags_in_the_edited_post_language(): void {
		[ $post_id ] = $this->native_tag_edit_context();
		$this->submit_tag_edit( 'inline', array( $post_id ), 'German quick-edit tag' );
		$tag_id = $this->tag_id_for_name( 'German quick-edit tag' );
		self::assertSame( 'de', pwmlang_get_term_language( $tag_id ) );
		self::assertSame( array( $tag_id ), $this->tag_ids_for_post( $post_id ) );

		$existing_id = $this->german_translated_tag();
		$existing    = get_term( $existing_id, 'post_tag' );
		self::assertInstanceOf( WP_Term::class, $existing );
		$this->submit_tag_edit( 'inline', array( $post_id ), $existing->name );
		self::assertSame( 'de', pwmlang_get_term_language( $existing_id ) );
		self::assertSame( array( $existing_id ), $this->tag_ids_for_post( $post_id ) );
	}

	public function test_bulk_edit_creates_a_tag_in_each_edited_post_language(): void {
		$post_ids = $this->native_tag_edit_context( 2 );
		$this->submit_tag_edit( 'bulk', $post_ids, 'German bulk-edit tag' );
		$tag_id = $this->tag_id_for_name( 'German bulk-edit tag' );
		self::assertSame( 'de', pwmlang_get_term_language( $tag_id ) );
		foreach ( $post_ids as $post_id ) {
			self::assertSame( array( $tag_id ), $this->tag_ids_for_post( $post_id ) );
		}
	}

	public function test_linked_media_upload_from_editor_uses_the_exact_edited_post_language(): void {
		[ $context, $scoped, $post_id ] = $this->editor_context_fixture( array( 'post', 'attachment' ) );
		$this->with_superglobals(
			array_combine( array( 'request_uri', 'request' ), array( '/wp-admin/async-upload.php', array_combine( array( 'action', 'post_id' ), array( 'upload-attachment', (string) $post_id ) ) ) ),
			static function () use ( $context, $scoped ): void {
				set_current_screen( 'async-upload' );
				$context->apply();
				self::assertSame( array( 'en', 'editor-upload', 'en' ), array( $scoped->current()->code, $scoped->current()->source, $context->new_content_language( 'de', 0, null ) ) );
			}
		);
	}

	public function test_rest_batch_shaped_nesting_restores_selected_and_request_contexts_after_an_exception(): void {
		[ $context, $scoped, , $referer ] = $this->editor_context_fixture( array( 'post' ), array( 'category' ), new Language_Context( 'de', false, 'request' ) );
		$inner_cb                         = static function () use ( $scoped ): string {
			self::assertSame( array( 'en', false, 'editor-rest' ), $scoped->current()->to_array() );
			return 'inner-result';
		};
		try {
			$this->dispatch(
				$context,
				'POST',
				'/batch/v1',
				admin_url( 'edit.php' ),
				function () use ( $context, $referer, $scoped, $inner_cb ): void {
					self::assertSame( array( null, true, 'admin-rest' ), $scoped->current()->to_array() );
					self::assertSame( 'inner-result', $this->dispatch( $context, 'GET', '/wp/v2/categories', $referer, $inner_cb ) );
					self::assertSame( array( null, true, 'admin-rest' ), $scoped->current()->to_array() );
					throw new RuntimeException( 'batch failure' );
				}
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'batch failure', $error->getMessage() );
		}
		self::assertSame( array( 'de', false, 'request' ), $scoped->current()->to_array() );
	}

	public function test_native_quick_edit_language_resolution_is_reentrant_and_uses_only_the_exact_operation_object(): void {
		[ $context, , $en ] = $this->editor_context_fixture( array( 'post' ), array( 'post_tag' ) );
		$de                 = self::factory()->post->create();
		$this->set_post_language( $de, 'de' );
		foreach ( array( array( $de, 'de' ), array( $en, 'en' ), array( $de, 'de' ) ) as [ $post_id, $expected ] ) {
			$payload = array_combine( array( 'action', '_inline_edit', 'post_ID', 'post_type' ), array( 'inline-save', wp_create_nonce( 'inlineeditnonce' ), (string) $post_id, 'post' ) );
			$this->with_superglobals( array( 'post' => $payload ), static fn() => self::assertSame( $expected, $context->new_term_language( 'de', 'post_tag', array() ) ) );
		}
	}

	public function test_custom_post_type_edit_capability_can_use_admin_context(): void {
		try {
			register_post_type( 'briefing', array_combine( array( 'show_ui', 'capability_type', 'capabilities' ), array( true, 'briefing', array( 'edit_posts' => 'edit_briefings' ) ) ) );
			$role = add_role( 'briefing_editor', 'Briefing editor', array_fill_keys( array( 'read', 'edit_briefings' ), true ) );
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role?->name ?? 'briefing_editor' ) ) );
			self::assertTrue( ( new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( null, true, 'admin' ) ) ) )->allowed() );
		} finally {
			unregister_post_type( 'briefing' );
			remove_role( 'briefing_editor' );
		}
	}

	public function test_admin_boundaries_tolerate_array_superglobals_and_non_string_hook_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$context = new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( 'de', false, 'admin' ) ) );
		$this->with_superglobals(
			array( 'get' => array_combine( array( 'language', 'lang', 'pwmlang_lang', 'redirect_to' ), array( array( 'en' ), array( 'de' ), array( 'de' ), array( 'https://example.org' ) ) ) ),
			static function () use ( $context ): void {
				$context->apply();
				self::assertSame( 'de', $context->new_term_language( 'de', 'category', 'edit' ) );
			}
		);

		$post      = self::factory()->post->create_and_get( array( 'post_title' => 'Safe Title' ) );
		$projector = current( array_filter( pwmlang_test_runtime_services(), static fn( object $service ): bool => $service instanceof Frontend_Field_Projector ) );
		self::assertInstanceOf( WP_Post::class, $post );
		self::assertInstanceOf( Frontend_Field_Projector::class, $projector );
		self::assertSame( 123, $projector->project_title( 123, $post->ID ) );
		self::assertSame( '123', apply_filters( 'the_title', 123, $post->ID ) );
		self::assertFalse( apply_filters( 'wp_get_attachment_caption', false, $post->ID ) );
		self::assertIsArray( apply_filters( 'term_exists_default_query_args', array( 'hide_empty' => false ), 'News', 'category', '' ) );
	}

	private function render_admin_bar( Admin_Context $context, Flag_Registry $flags ): WP_Admin_Bar {
		$bar = new WP_Admin_Bar();
		( new Admin_Bar( $this->languages->catalog, $context, $flags ) )->render( $bar );
		return $bar;
	}

	private function assert_bar_node( WP_Admin_Bar $bar, string $node_id, array $includes, array $excludes ): void {
		$node = $bar->get_node( $node_id );
		self::assertNotNull( $node, $node_id );
		foreach ( $includes as $needle ) {
			self::assertStringContainsString( $needle, $node->title );
		}
		foreach ( $excludes as $needle ) {
			self::assertStringNotContainsString( $needle, $node->title );
		}
	}

	private function dispatch( Admin_Context $context, string $method, string $route, ?string $referer, callable $callback ): mixed {
		$request = new WP_REST_Request( $method, $route );
		if ( null !== $referer ) {
			$request->set_header( 'referer', $referer );
		}
		return $context->dispatch_rest( null, $request, $route, array( 'callback' => $callback ) );
	}

	private function editor_context_fixture( array $post_types, array $taxonomies = array(), ?Language_Context $initial = null ): array {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes   = $this->activate_linked( $post_types, $taxonomies );
		$post_id = self::factory()->post->create();
		$this->set_post_language( $post_id, 'en' );
		$scoped = new Scoped_Context( $initial ?? new Language_Context( null, true, 'admin' ) );
		return array( new Admin_Context( $this->languages->catalog, $scoped, $modes, new Post_Language_Reader( $wpdb ) ), $scoped, $post_id, admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
	}

	private function native_tag_edit_context( int $post_count = 1 ): array {
		$this->languages->commands->set_default( 'en' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$this->activate_linked( array( 'post' ), array( 'post_tag' ) );
		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		$post_ids = array_map( static fn(): int => self::factory()->post->create( array( 'post_status' => 'publish' ) ), range( 1, $post_count ) );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		return $post_ids;
	}

	private function activate_linked( array $post_types, array $taxonomies = array() ): Content_Mode_Registry {
		global $wpdb;
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator( $this->languages, Job_Store_Test_Factory::create(), $wpdb, null, $this->languages->settings, $modes );
		foreach ( $post_types as $post_type ) {
			$activator->activate_post_type( $post_type );
		}
		foreach ( $taxonomies as $taxonomy ) {
			$activator->activate_taxonomy( $taxonomy );
		}
		return $modes;
	}

	private function with_superglobals( array $overrides, callable $callback ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Simulates and restores request superglobals.
		$saved = array( $_GET, $_POST, $_REQUEST, $_SERVER['REQUEST_URI'] ?? null );
		try {
			$_GET     = $overrides['get'] ?? $_GET;
			$_POST    = $overrides['post'] ?? $_POST;
			$_REQUEST = $overrides['request'] ?? ( $overrides['post'] ?? $_REQUEST );
			if ( isset( $overrides['request_uri'] ) ) {
				$_SERVER['REQUEST_URI'] = $overrides['request_uri'];
			}
			$callback();
		} finally {
			list( $_GET, $_POST, $_REQUEST, $uri ) = $saved;
			if ( null === $uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $uri;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	private function submit_tag_edit( string $mode, array $post_ids, string $tag_name ): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		if ( 'inline' === $mode ) {
			$post_id = $post_ids[0];
			$status  = (string) get_post_status( $post_id );
			$payload = array_combine( array( 'action', '_inline_edit', 'post_ID', 'post_type', 'tax_input', '_status', 'post_status' ), array( 'inline-save', wp_create_nonce( 'inlineeditnonce' ), (string) $post_id, 'post', array( 'post_tag' => $tag_name ), $status, $status ) );
			$this->with_superglobals( array( 'post' => $payload ), static fn() => self::assertSame( $post_id, edit_post( $payload ) ) );
			return;
		}
		$payload = array_combine( array( 'action', '_wpnonce', '_status', 'post_type', 'post', 'tax_input' ), array( 'edit', wp_create_nonce( 'bulk-posts' ), '-1', 'post', $post_ids, array( 'post_tag' => $tag_name ) ) );
		$this->with_superglobals( array( 'post' => $payload ), static fn() => bulk_edit_posts( $payload ) );
	}

	private function tag_id_for_name( string $name ): int {
		global $wpdb;
		$tag_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.name = %s', $wpdb->terms, $wpdb->term_taxonomy, 'post_tag', $name ) );
		self::assertGreaterThan( 0, $tag_id );
		return $tag_id;
	}

	private function tag_ids_for_post( int $post_id ): array {
		global $wpdb;
		$query = $wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, 'post_tag' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $wpdb->get_col( $query ) );
	}

	private function german_translated_tag(): int {
		global $wpdb;
		$english      = wp_insert_term( 'English translated quick-edit tag', 'post_tag' );
		$german       = wp_insert_term( 'German translated quick-edit tag', 'post_tag' );
		$translations = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms( $wpdb ), $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$en_term      = is_array( $english ) ? get_term( (int) $english['term_id'], 'post_tag' ) : null;
		$de_term      = is_array( $german ) ? get_term( (int) $german['term_id'], 'post_tag' ) : null;
		self::assertInstanceOf( WP_Term::class, $en_term );
		self::assertInstanceOf( WP_Term::class, $de_term );
		$translations->attach( (int) $en_term->term_taxonomy_id, (int) $en_term->term_id, 'post_tag', 'en' );
		$translations->attach( (int) $de_term->term_taxonomy_id, (int) $de_term->term_id, 'post_tag', 'de', (int) $en_term->term_taxonomy_id );
		return (int) $de_term->term_id;
	}
}
