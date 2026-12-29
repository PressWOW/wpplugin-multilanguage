<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Admin\Term_List;
use PressWOW\MultiLanguage\Editor\Editor_Assets;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\REST\Resource_Fields;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;

final class Mode_Boundary_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	/** @var array<string, array<string, mixed>> */
	private array $rest_fields = array();

	public function set_up(): void {
		global $wp_rest_additional_fields;

		parent::set_up();
		$this->seed_languages( array( 'de', 'en' ), default: 'de' );
		wp_cache_flush();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->rest_fields = is_array( $wp_rest_additional_fields ?? null ) ? $wp_rest_additional_fields : array();
	}

	public function tear_down(): void {
		global $post, $wp_rest_additional_fields;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resets test global state.
		$post                      = null;
		$wp_rest_additional_fields = $this->rest_fields;
		wp_dequeue_script( 'pwmlang-editor' );
		wp_dequeue_style( 'pwmlang-editor' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_integrated_types_expose_no_linked_admin_editor_rest_or_admin_post_surfaces(): void {
		global $post, $wp_rest_additional_fields;

		$this->set_modes( 'integrated', 'integrated' );
		$post_id = self::factory()->post->create();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates edit screen global post.
		$post      = get_post( $post_id );
		$post_list = $this->service( Post_List::class );
		set_current_screen( 'edit-post' );
		self::assertSame( array( 'title' => 'Title' ), $post_list->columns( array( 'title' => 'Title' ) ) );
		self::assertSame( array( 'edit' => 'Edit' ), $post_list->row_actions( array( 'edit' => 'Edit' ), $post ) );

		$term_list = $this->service( Term_List::class );
		set_current_screen( 'edit-category' );
		$term_list->register_screen_hooks( get_current_screen() );
		self::assertFalse( has_filter( 'manage_edit-category_columns', array( $term_list, 'columns' ) ) );
		self::assertFalse( has_filter( 'category_row_actions', array( $term_list, 'row_actions' ) ) );
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$term    = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $term );
		self::assertSame( array( 'edit' => 'Edit' ), $term_list->row_actions( array( 'edit' => 'Edit' ), $term ) );

		set_current_screen( 'post' );
		$this->service( Editor_Assets::class )->enqueue();
		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		self::assertFalse( wp_style_is( 'pwmlang-editor', 'enqueued' ) );

		unset( $wp_rest_additional_fields['post'], $wp_rest_additional_fields['category'] );
		$this->ensure_rest_server();
		$this->service( Resource_Fields::class )->register_fields();
		foreach ( array( 'post', 'category' ) as $type ) {
			self::assertArrayNotHasKey( 'language', $wp_rest_additional_fields[ $type ] ?? array() );
			self::assertArrayNotHasKey( 'translations', $wp_rest_additional_fields[ $type ] ?? array() );
		}

		$this->assert_admin_post_mode_guard(
			'admin_post_pwmlang_create_term_translation',
			'pwmlang_create_term_translation_' . $term_id . '_category_en',
			array( 'term_id' => (string) $term_id ) + array( 'taxonomy' => 'category' ) + array( 'language' => 'en' ),
			static fn(): array => get_terms( array( 'taxonomy' => 'category' ) + array( 'hide_empty' => false ) + array( 'fields' => 'ids' ) )
		);
		$this->assert_admin_post_mode_guard(
			'admin_post_pwmlang_create_post_translation',
			'pwmlang_create_post_translation_' . $post_id . '_en',
			array( 'post_id' => (string) $post_id ) + array( 'language' => 'en' ),
			static fn(): array => get_posts( array( 'post_type' => 'post' ) + array( 'post_status' => 'any' ) + array( 'posts_per_page' => -1 ) + array( 'fields' => 'ids' ) )
		);
	}

	public function test_integrated_objects_reject_all_linked_rest_routes(): void {
		$this->set_modes( 'integrated', 'integrated' );
		$post_src = self::factory()->post->create();
		$post_dst = self::factory()->post->create();
		$term_src = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$term_dst = self::factory()->term->create( array( 'taxonomy' => 'category' ) );

		foreach (
			array(
				array( 'post', 'GET', '/pwmlang/v1/translations/post/%d', array( 'context' => 'view' ) ),
				array( 'post', 'POST', '/pwmlang/v1/translations/posts/%d/create', array() ),
				array( 'post', 'POST', '/pwmlang/v1/translations/post/%d/link', array() ),
				array( 'post', 'DELETE', '/pwmlang/v1/translations/post/%d/link', array() ),
				array( 'post', 'POST', '/pwmlang/v1/objects/post/%d/language', array() ),
				array( 'term', 'GET', '/pwmlang/v1/translations/term/%d', array() ),
				array( 'term', 'POST', '/pwmlang/v1/translations/terms/%d/create', array() ),
				array( 'term', 'POST', '/pwmlang/v1/translations/term/%d/link', array() ),
				array( 'term', 'DELETE', '/pwmlang/v1/translations/term/%d/link', array() ),
				array( 'term', 'POST', '/pwmlang/v1/objects/term/%d/language', array() ),
			) as $case
		) {
			$source   = 'post' === $case[0] ? $post_src : $term_src;
			$target   = 'post' === $case[0] ? $post_dst : $term_dst;
			$params   = array_merge( array( 'language' => 'en' ) + array( 'target_id' => $target ) + array( 'confirmed' => true ), 'term' === $case[0] ? array( 'taxonomy' => 'category' ) : array(), $case[3] );
			$response = $this->rest_json( $case[1], sprintf( $case[2], $source ), $params );
			self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
			self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] ?? '' );
		}
	}

	public function test_mixed_mode_relationships_preserve_term_and_allow_linked_term_retag(): void {
		foreach ( array( array( 'integrated', 'linked' ), array( 'linked', 'integrated' ), array( 'integrated', 'integrated' ), array( null, 'linked' ), array( 'linked', null ) ) as $modes ) {
			$this->set_modes( $modes[0], $modes[1] );
			$post_id = self::factory()->post->create();
			$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
			$this->set_post_language( $post_id, 'en' );
			$this->set_term_language( $term_id, 'category', 'de' );

			self::assertIsArray( wp_set_object_terms( $post_id, array( $term_id ), 'category', false ) );
			self::assertSame( array( $term_id ), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
			if ( 'integrated' === $modes[0] && 'linked' === $modes[1] ) {
				self::assertTrue( $this->service( Term_Assignment_Coordinator::class )->can_change_term_language( $this->term_taxonomy_id( $term_id, 'category' ), 'en' ) );
			}
		}
	}

	private function set_modes( ?string $post_mode, ?string $taxonomy_mode ): void {
		$settings                    = get_option( Settings_Repository::OPTION, array() );
		$settings['post_type_modes'] = null === $post_mode ? array() : array( 'post' => $post_mode );
		$settings['taxonomy_modes']  = null === $taxonomy_mode ? array() : array( 'category' => $taxonomy_mode );
		update_option( Settings_Repository::OPTION, $settings, false );
	}

	/**
	 * @param array<string, string> $get      Simulated GET parameters (nonce added automatically).
	 * @param callable(): array     $snapshot Captures existing object IDs before/after request.
	 */
	private function assert_admin_post_mode_guard( string $hook, string $nonce_action, array $get, callable $snapshot ): void {
		self::assertNotFalse( has_action( $hook ) );
		$nonce = wp_create_nonce( $nonce_action );
		self::assertSame( 1, wp_verify_nonce( $nonce, $nonce_action ) );
		$before = $snapshot();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Restores request globals after testing admin-post guard.
		$previous_get     = $_GET;
		$previous_request = $_REQUEST;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$_GET             = array_merge( $get, array( '_wpnonce' => $nonce ) );
		$_REQUEST         = array( '_wpnonce' => $nonce );
		$die_status       = null;
		$nonce_failed     = false;
		$referer_listener = static function ( mixed $action, mixed $result ) use ( &$nonce_failed ): void {
			unset( $action );
			if ( false === $result ) {
				$nonce_failed = true;
			}
		};
		add_action( 'check_admin_referer', $referer_listener, 10, 2 );

		try {
			$this->with_filter(
				'wp_die_handler',
				static function () use ( &$die_status ): callable {
					return static function ( mixed $message, mixed $title = '', mixed $args = array() ) use ( &$die_status ): never {
						unset( $title );
						$die_status = is_array( $args ) ? (int) ( $args['response'] ?? 500 ) : ( is_int( $args ) ? $args : 500 );
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-raises WP test die exception.
						throw new WPDieException( is_string( $message ) ? $message : '' );
					};
				},
				static function () use ( $hook ): void {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress admin_post_{action} hook.
					do_action( $hook );
				}
			);
			self::fail( 'Expected mode guard to reject ' . $hook );
		} catch ( WPDieException $exception ) {
			self::assertSame( 403, $die_status );
			self::assertNotSame( '', $exception->getMessage() );
			self::assertFalse( $nonce_failed, 'Rejection must come from the content-mode guard, not nonce failure.' );
		} finally {
			remove_action( 'check_admin_referer', $referer_listener, 10 );
			$_GET     = $previous_get;
			$_REQUEST = $previous_request;
		}
		self::assertSame( $before, $snapshot() );
	}

	private function service( string $service_class ): object {
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof $service_class ) {
				return $service;
			}
		}
		self::fail( 'Missing service: ' . $service_class );
	}
}
