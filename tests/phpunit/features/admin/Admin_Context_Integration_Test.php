<?php
/**
 * Per-user administration language context tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Admin_Context;
use PressWOW\MultiLanguage\Admin\Admin_Bar;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

final class Admin_Context_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language( 'de', 0 ) );
		$this->languages->add( $this->language( 'en', 1 ) );
		$this->languages->set_default( 'de' );
	}

	public function test_context_defaults_to_all_and_persists_only_active_languages(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'default' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );

		self::assertSame( 'all', $context->selected() );
		self::assertTrue( $context->select( 'en' ) );
		self::assertSame( 'en', get_user_meta( $user, Admin_Context::USER_META, true ) );
		self::assertSame( 'en', $scoped->current()->code );
		self::assertFalse( $context->select( 'zz' ) );
		self::assertSame( 'en', $context->selected() );
	}

	public function test_admin_bar_uses_flags_and_native_names_for_language_contexts(): void {
		if ( ! class_exists( 'WP_Admin_Bar' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		}
		$this->languages->add(
			array(
				'code'        => 'fr',
				'locale'      => 'fr_FR',
				'name'        => 'French',
				'native_name' => 'Français',
				'direction'   => 'ltr',
				'position'    => 2,
				'active'      => true,
				'flag'        => '',
			)
		);
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'admin' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		set_current_screen( 'edit.php' );

		$bar = new WP_Admin_Bar();
		( new Admin_Bar( $this->languages->catalog, $context, new Flag_Registry( 'https://example.test/plugin/' ) ) )->render( $bar );

		$selected = $bar->get_node( 'pwmlang-language' );
		$german   = $bar->get_node( 'pwmlang-language-de' );
		$english  = $bar->get_node( 'pwmlang-language-en' );
		$french   = $bar->get_node( 'pwmlang-language-fr' );
		$all      = $bar->get_node( 'pwmlang-language-all' );
		self::assertNotNull( $selected );
		self::assertNotNull( $german );
		self::assertNotNull( $english );
		self::assertNotNull( $french );
		self::assertNotNull( $all );
		self::assertStringContainsString( 'assets/flags/de.svg', $selected->title );
		self::assertStringContainsString( '>Deutsch<', $selected->title );
		self::assertStringContainsString( 'assets/flags/de.svg', $german->title );
		self::assertStringContainsString( '>Deutsch<', $german->title );
		self::assertStringContainsString( 'assets/flags/en.svg', $english->title );
		self::assertStringContainsString( '>English<', $english->title );
		self::assertStringContainsString( 'pwmlang-admin-bar__flag--empty', $french->title );
		self::assertStringContainsString( '>Français<', $french->title );
		self::assertStringContainsString( 'pwmlang-admin-bar__globe', $all->title );
		self::assertStringContainsString( '<svg', $all->title );
		self::assertStringContainsString( '>All languages<', $all->title );
		self::assertStringNotContainsString( '<img', $all->title );

		$context->select( 'all' );
		$all_bar = new WP_Admin_Bar();
		( new Admin_Bar( $this->languages->catalog, $context, new Flag_Registry( 'https://example.test/plugin/' ) ) )->render( $all_bar );
		$all_selected = $all_bar->get_node( 'pwmlang-language' );
		self::assertNotNull( $all_selected );
		self::assertStringContainsString( 'pwmlang-admin-bar__globe', $all_selected->title );
		self::assertStringContainsString( '<svg', $all_selected->title );
		self::assertStringContainsString( '>All languages<', $all_selected->title );
	}

	public function test_all_uses_default_for_new_content_but_never_changes_existing_content(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( null, true, 'admin' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );

		self::assertSame( 'de', $context->new_content_language( 'de', 42, null ) );
		$context->select( 'en' );
		self::assertSame( 'en', $context->new_content_language( 'de', 43, null ) );
		$context->select( 'de' );
		self::assertSame( 'en', $context->new_content_language( 'en', 44, null ), 'An explicit earlier filter must outrank the admin fallback.' );
	}

	public function test_selected_context_assigns_real_new_posts_and_updates_keep_their_language(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'en' );
		$activator = Test_Service_Factory::linked_activator( $this->languages, Job_Store_Test_Factory::create() );
		$activator->activate_post_type( 'post' );

		$post_id = wp_insert_post( array( 'post_title' => 'Admin context post' ) );
		self::assertIsInt( $post_id );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );

		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated',
			)
		);
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
	}

	public function test_selection_url_keeps_a_nested_admin_query_out_of_the_switch_action(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$context = new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( null, true, 'admin' ) ) );
		wp_set_current_user( $user );
		$redirect = admin_url( 'post.php?post=59&action=edit' );
		$query    = array();

		wp_parse_str(
			(string) wp_parse_url( html_entity_decode( $context->selection_url( 'en', $redirect ) ), PHP_URL_QUERY ),
			$query
		);

		self::assertSame( 'pwmlang_set_admin_language', $query['action'] ?? null );
		self::assertSame( 'en', $query['language'] ?? null );
		self::assertSame( $redirect, $query['redirect_to'] ?? null );
		self::assertArrayHasKey( '_wpnonce', $query );
	}

	public function test_selection_url_rejects_a_same_site_non_admin_redirect(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$context = new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( null, true, 'admin' ) ) );
		wp_set_current_user( $user );
		$query = array();

		wp_parse_str(
			(string) wp_parse_url( html_entity_decode( $context->selection_url( 'en', home_url( '/account/' ) ) ), PHP_URL_QUERY ),
			$query
		);

		self::assertSame( admin_url(), $query['redirect_to'] ?? null );
	}

	public function test_admin_rest_context_requires_an_authenticated_admin_referer(): void {
		$user    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'default' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'en' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );

		self::assertNull(
			$context->dispatch_rest(
				null,
				$request,
				'/wp/v2/posts',
				array( 'callback' => static fn(): string => 'not-run-by-this-filter' )
			)
		);
		self::assertSame( 'de', $scoped->current()->code );

		$request->set_header( 'referer', admin_url( 'edit.php' ) );
		$query_context = new Language_Query_Context(
			$this->languages->catalog,
			$this->languages->availability,
			new Context_Resolver(
				fn( string $code ): bool => null !== $this->languages->get( $code ),
				fn(): string => $this->languages->default()?->code ?? '',
				new \PressWOW\MultiLanguage\Context\Query_Guard()
			),
			$scoped
		);
		self::assertSame(
			'en',
			$context->dispatch_rest(
				null,
				$request,
				'/wp/v2/posts',
				array(
					'callback' => static function () use ( $query_context, $scoped ): string {
						self::assertSame( 'admin-rest', $scoped->current()->source );

						return (string) $query_context->resolve( false, null, true, true )->code;
					},
				)
			)
		);
		self::assertSame( 'de', $scoped->current()->code );
	}

	public function test_linked_taxonomy_editor_rest_uses_the_exact_edited_post_language_only_on_the_collection_route(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_taxonomy( 'category' );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$scoped  = new Scoped_Context( new Language_Context( null, true, 'admin' ) );
		$context = new Admin_Context(
			$this->languages->catalog,
			$scoped,
			$modes,
			new Post_Language_Reader( $wpdb )
		);
		$referer = admin_url( 'post.php?post=' . $post_id . '&action=edit' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
		$request->set_header( 'referer', $referer );

		self::assertSame(
			'en',
			$context->dispatch_rest(
				null,
				$request,
				'/wp/v2/categories',
				array(
					'callback' => static function () use ( $context, $scoped ): string {
						self::assertSame( 'en', $scoped->current()->code );
						self::assertSame( 'editor-rest', $scoped->current()->source );

						return $context->new_term_language( 'de', 'category', array() );
					},
				)
			)
		);
		self::assertTrue( $scoped->current()->all_languages );

		$privileged = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$privileged->set_header( 'referer', $referer );
		self::assertSame(
			'admin-rest',
			$context->dispatch_rest(
				null,
				$privileged,
				'/pwmlang/v1/settings',
				array( 'callback' => static fn(): string => $scoped->current()->source )
			)
		);

		$list = new WP_REST_Request( 'GET', '/wp/v2/categories' );
		$list->set_header( 'referer', admin_url( 'edit-tags.php?taxonomy=category' ) );
		self::assertSame(
			'admin-rest',
			$context->dispatch_rest(
				null,
				$list,
				'/wp/v2/categories',
				array( 'callback' => static fn(): string => $scoped->current()->source )
			)
		);
		self::assertTrue( $scoped->current()->all_languages );
	}

	public function test_linked_media_editor_rest_uses_the_exact_edited_post_language_only_on_post_routes(): void {
		global $wpdb;

		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_post_type( 'attachment' );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$scoped  = new Scoped_Context( new Language_Context( null, true, 'admin' ) );
		$context = new Admin_Context(
			$this->languages->catalog,
			$scoped,
			$modes,
			new Post_Language_Reader( $wpdb )
		);
		$referer = admin_url( 'post.php?post=' . $post_id . '&action=edit' );

		foreach ( array( '/wp/v2/media', '/wp/v2/media/123/sideload', '/wp/v2/media/123/finalize' ) as $route ) {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_header( 'referer', $referer );

			self::assertSame(
				'en',
				$context->dispatch_rest(
					null,
					$request,
					$route,
					array(
						'callback' => static function () use ( $context, $scoped ): string {
							self::assertSame( 'en', $scoped->current()->code );
							self::assertSame( 'editor-rest', $scoped->current()->source );

							return $context->new_content_language( 'de', 0, null );
						},
					)
				)
			);
			self::assertTrue( $scoped->current()->all_languages );
		}

		$read_media = new WP_REST_Request( 'GET', '/wp/v2/media' );
		$read_media->set_header( 'referer', $referer );
		self::assertSame(
			'admin-rest',
			$context->dispatch_rest(
				null,
				$read_media,
				'/wp/v2/media',
				array( 'callback' => static fn(): string => $scoped->current()->source )
			)
		);

		$library_upload = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$library_upload->set_header( 'referer', admin_url( 'upload.php' ) );
		self::assertSame(
			'admin-rest',
			$context->dispatch_rest(
				null,
				$library_upload,
				'/wp/v2/media',
				array( 'callback' => static fn(): string => $scoped->current()->source )
			)
		);
	}

	public function test_quick_edit_creates_a_tag_in_the_edited_post_language(): void {
		[ $post_id ] = $this->native_tag_edit_context();
		$tag_name   = 'German quick-edit tag';

		$this->inline_save_post_tag( $post_id, $tag_name );
		$tag_id = $this->tag_id_for_name( $tag_name );

		self::assertSame( 'de', pwmlang_get_term_language( $tag_id ) );
		self::assertSame( array( $tag_id ), $this->tag_ids_for_post( $post_id ) );
	}

	public function test_bulk_edit_creates_a_tag_in_each_edited_post_language(): void {
		$post_ids = $this->native_tag_edit_context( 2 );
		$tag_name = 'German bulk-edit tag';

		$this->bulk_edit_post_tag( $post_ids, $tag_name );
		$tag_id = $this->tag_id_for_name( $tag_name );

		self::assertSame( 'de', pwmlang_get_term_language( $tag_id ) );
		foreach ( $post_ids as $post_id ) {
			self::assertSame( array( $tag_id ), $this->tag_ids_for_post( $post_id ) );
		}
	}

	public function test_quick_edit_reuses_an_existing_german_translated_tag(): void {
		[ $post_id ] = $this->native_tag_edit_context();
		$tag_id     = $this->german_translated_tag();
		$tag        = get_term( $tag_id, 'post_tag' );

		self::assertInstanceOf( WP_Term::class, $tag );
		$this->inline_save_post_tag( $post_id, $tag->name );

		self::assertSame( 'de', pwmlang_get_term_language( $tag_id ) );
		self::assertSame( array( $tag_id ), $this->tag_ids_for_post( $post_id ) );
	}

	public function test_linked_media_upload_from_editor_uses_the_exact_edited_post_language(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_post_type( 'attachment' );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$scoped      = new Scoped_Context( new Language_Context( null, true, 'admin' ) );
		$context     = new Admin_Context(
			$this->languages->catalog,
			$scoped,
			$modes,
			new Post_Language_Reader( $wpdb )
		);
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test restores the simulated request after exercising read-only context.
		$request = $_REQUEST;
		try {
			set_current_screen( 'async-upload' );
			$_SERVER['REQUEST_URI'] = '/wp-admin/async-upload.php';
			$_REQUEST               = array(
				'action'  => 'upload-attachment',
				'post_id' => (string) $post_id,
			);

			$context->apply();

			self::assertSame( 'en', $scoped->current()->code );
			self::assertSame( 'editor-upload', $scoped->current()->source );
			self::assertSame( 'en', $context->new_content_language( 'de', 0, null ) );
		} finally {
			$_REQUEST = $request;
			if ( null === $request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $request_uri;
			}
			set_current_screen( 'front' );
		}
	}

	public function test_rest_batch_shaped_nesting_restores_selected_and_request_contexts_after_an_exception(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_taxonomy( 'category' );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'request' ) );
		$context = new Admin_Context(
			$this->languages->catalog,
			$scoped,
			$modes,
			new Post_Language_Reader( $wpdb )
		);
		$outer   = new WP_REST_Request( 'POST', '/batch/v1' );
		$outer->set_header( 'referer', admin_url( 'edit.php' ) );
		$inner = new WP_REST_Request( 'GET', '/wp/v2/categories' );
		$inner->set_header( 'referer', admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );

		try {
			$context->dispatch_rest(
				null,
				$outer,
				'/batch/v1',
				array(
					'callback' => function () use ( $context, $inner, $scoped ): void {
						self::assertSame( array( null, true, 'admin-rest' ), $scoped->current()->to_array() );
						$result = $context->dispatch_rest(
							null,
							$inner,
							'/wp/v2/categories',
							array(
								'callback' => function () use ( $scoped ): string {
									self::assertSame( array( 'en', false, 'editor-rest' ), $scoped->current()->to_array() );

									return 'inner-result';
								},
							)
						);
						self::assertSame( 'inner-result', $result );
						self::assertSame( array( null, true, 'admin-rest' ), $scoped->current()->to_array() );
						throw new RuntimeException( 'batch failure' );
					},
				)
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'batch failure', $error->getMessage() );
		}

		self::assertSame( array( 'de', false, 'request' ), $scoped->current()->to_array() );
	}

	public function test_native_quick_edit_language_resolution_is_reentrant_and_uses_only_the_exact_operation_object(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, Admin_Context::USER_META, 'all' );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_taxonomy( 'post_tag' );
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $de ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $en ) );
		clean_post_cache( $de );
		clean_post_cache( $en );
		$context = new Admin_Context(
			$this->languages->catalog,
			new Scoped_Context( new Language_Context( null, true, 'admin' ) ),
			$modes,
			new Post_Language_Reader( $wpdb )
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test restores the simulated verified native request.
		$original_post = $_POST;
		try {
			$_POST = $this->quick_edit_request( $de );
			self::assertSame( 'de', $context->new_term_language( 'de', 'post_tag', array() ) );

			$_POST = $this->quick_edit_request( $en );
			self::assertSame( 'en', $context->new_term_language( 'de', 'post_tag', array() ) );

			$_POST = $this->quick_edit_request( $de );
			self::assertSame( 'de', $context->new_term_language( 'de', 'post_tag', array() ) );
		} finally {
			$_POST = $original_post;
		}
	}

	public function test_custom_post_type_edit_capability_can_use_admin_context(): void {
		try {
			register_post_type(
				'briefing',
				array(
					'show_ui'         => true,
					'capability_type' => 'briefing',
					'capabilities'    => array( 'edit_posts' => 'edit_briefings' ),
				)
			);
			$role = add_role(
				'briefing_editor',
				'Briefing editor',
				array(
					'read'           => true,
					'edit_briefings' => true,
				)
			);
			$user = self::factory()->user->create( array( 'role' => $role?->name ?? 'briefing_editor' ) );
			wp_set_current_user( $user );
			$context = new Admin_Context( $this->languages->catalog, new Scoped_Context( new Language_Context( null, true, 'admin' ) ) );

			self::assertTrue( $context->allowed() );
		} finally {
			unregister_post_type( 'briefing' );
			remove_role( 'briefing_editor' );
		}
	}

	/** @return array<int, int> */
	private function native_tag_edit_context( int $post_count = 1 ): array {
		global $wpdb;

		$this->languages->set_default( 'en' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$modes     = Test_Service_Factory::modes( $wpdb, $this->languages->settings );
		$activator = Test_Service_Factory::linked_activator(
			$this->languages,
			Job_Store_Test_Factory::create(),
			$wpdb,
			null,
			$this->languages->settings,
			$modes
		);
		$activator->activate_post_type( 'post' );
		$activator->activate_taxonomy( 'post_tag' );
		update_user_meta( $user, Admin_Context::USER_META, 'de' );
		$post_ids = array();
		for ( $index = 0; $index < $post_count; $index++ ) {
			$post_ids[] = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		}
		update_user_meta( $user, Admin_Context::USER_META, 'all' );

		return $post_ids;
	}

	private function inline_save_post_tag( int $post_id, string $tag_name ): void {
		if ( ! function_exists( 'edit_post' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		$original_post    = $_POST;
		$original_request = $_REQUEST;
		try {
			$_POST    = array(
				'action'      => 'inline-save',
				'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
				'post_ID'     => (string) $post_id,
				'post_type'   => 'post',
				'tax_input'   => array( 'post_tag' => $tag_name ),
				'_status'     => (string) get_post_status( $post_id ),
				'post_status' => (string) get_post_status( $post_id ),
			);
			$_REQUEST = $_POST;
			self::assertSame( $post_id, edit_post( $_POST ) );
		} finally {
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	/** @return array<string, string> */
	private function quick_edit_request( int $post_id ): array {
		return array(
			'action'       => 'inline-save',
			'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
			'post_ID'      => (string) $post_id,
			'post_type'    => 'post',
		);
	}

	/** @param array<int, int> $post_ids */
	private function bulk_edit_post_tag( array $post_ids, string $tag_name ): void {
		if ( ! function_exists( 'bulk_edit_posts' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		$original_post    = $_POST;
		$original_request = $_REQUEST;
		try {
			$_POST    = array(
				'action'    => 'edit',
				'_wpnonce'  => wp_create_nonce( 'bulk-posts' ),
				'_status'   => '-1',
				'post_type' => 'post',
				'post'      => $post_ids,
				'tax_input' => array( 'post_tag' => $tag_name ),
			);
			$_REQUEST = $_POST;
			bulk_edit_posts( $_POST );
		} finally {
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	private function tag_id_for_name( string $name ): int {
		global $wpdb;
		$tag_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.name = %s',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				'post_tag',
				$name
			)
		);
		self::assertGreaterThan( 0, $tag_id );

		return $tag_id;
	}

	/** @return array<int, int> */
	private function tag_ids_for_post( int $post_id ): array {
		global $wpdb;
		$query = $wpdb->prepare(
			'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id',
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$post_id,
			'post_tag'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $wpdb->get_col( $query ) );
	}

	private function german_translated_tag(): int {
		global $wpdb;

		$english = wp_insert_term( 'English translated quick-edit tag', 'post_tag' );
		$german  = wp_insert_term( 'German translated quick-edit tag', 'post_tag' );
		self::assertIsArray( $english );
		self::assertIsArray( $german );
		$english_id = (int) $english['term_id'];
		$german_id  = (int) $german['term_id'];
		$translations = Translation_Service_Test_Factory::terms(
			Explicit_Dependency_Test_Factory::terms( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$english_term = get_term( $english_id, 'post_tag' );
		$german_term  = get_term( $german_id, 'post_tag' );
		self::assertInstanceOf( WP_Term::class, $english_term );
		self::assertInstanceOf( WP_Term::class, $german_term );
		$translations->attach( (int) $english_term->term_taxonomy_id, $english_id, 'post_tag', 'en' );
		$translations->attach( (int) $german_term->term_taxonomy_id, $german_id, 'post_tag', 'de', (int) $english_term->term_taxonomy_id );

		return $german_id;
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'de' === $code ? 'de_DE' : 'en_GB',
			'name'        => 'de' === $code ? 'German' : 'English',
			'native_name' => 'de' === $code ? 'Deutsch' : 'English',
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	public function test_admin_boundaries_tolerate_array_superglobals_and_non_string_hook_values(): void {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user );

		$scoped  = new Scoped_Context( new Language_Context( 'de', false, 'admin' ) );
		$context = new Admin_Context( $this->languages->catalog, $scoped );
		$original_get = $_GET;
		$_GET         = array(
			'language'    => array( 'en' ),
			'lang'        => array( 'de' ),
			'pwmlang_lang' => array( 'de' ),
			'redirect_to' => array( 'https://example.org' ),
		);
		try {
			$context->apply();
			$rest_args = $context->new_term_language( 'de', 'category', 'edit' );
			self::assertSame( 'de', $rest_args );
		} finally {
			$_GET = $original_get;
		}

		$post = self::factory()->post->create_and_get( array( 'post_title' => 'Safe Title' ) );
		self::assertInstanceOf( WP_Post::class, $post );
		$projector = null;
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof Frontend_Field_Projector ) {
				$projector = $service;
				break;
			}
		}
		self::assertInstanceOf( Frontend_Field_Projector::class, $projector );
		self::assertSame( 123, $projector->project_title( 123, $post->ID ) );
		self::assertSame( '123', apply_filters( 'the_title', 123, $post->ID ) );
		self::assertFalse( apply_filters( 'wp_get_attachment_caption', false, $post->ID ) );

		$scoped_args = apply_filters( 'term_exists_default_query_args', array( 'hide_empty' => false ), 'News', 'category', '' );
		self::assertIsArray( $scoped_args );
	}
}
