<?php
/**
 * Linked surface and mixed relationship boundaries.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Admin\Term_List;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Editor\Editor_Assets;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\REST\Object_Language_Controller;
use PressWOW\MultiLanguage\REST\Post_Translations_Controller;
use PressWOW\MultiLanguage\REST\Resource_Fields;
use PressWOW\MultiLanguage\REST\Term_Translations_Controller;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;

final class Mode_Boundary_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	/** @var array<string, array<string, mixed>> */
	private array $rest_fields = array();

	public function set_up(): void {
		global $wp_rest_additional_fields;

		parent::set_up();
		delete_option( Settings_Repository::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();

		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language( 'de', 0 ) );
		$this->languages->add( $this->language( 'en', 1 ) );
		$this->languages->set_default( 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->rest_fields = is_array( $wp_rest_additional_fields ?? null )
		? $wp_rest_additional_fields
		: array();
	}

	public function tear_down(): void {
		global $post, $wp_rest_additional_fields, $wp_rest_server;

		$post                      = null;
		$wp_rest_additional_fields = $this->rest_fields;
		$wp_rest_server            = null;
		wp_dequeue_script( 'pwmlang-editor' );
		wp_dequeue_style( 'pwmlang-editor' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_integrated_types_expose_no_linked_admin_or_editor_surfaces(): void {
		global $post;

		$this->set_modes( 'integrated', 'integrated' );
		$post_id = self::factory()->post->create();
		$post    = get_post( $post_id );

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

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture restores the request globals after exercising the guarded handler.
		$previous_get = $_GET;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture restores the request globals after exercising the guarded handler.
		$previous_request = $_REQUEST;
		$_GET             = array(
			'term_id'  => (string) $term_id,
			'taxonomy' => 'category',
			'language' => 'en',
		);
		$_REQUEST         = array();
		$creator          = ( new ReflectionClass( Term_Translation_Creation_Service::class ) )->newInstanceWithoutConstructor();
		$action           = Explicit_Dependency_Test_Factory::term_creation_action( Test_Service_Factory::modes(), $creator );
		try {
			$action->handle();
			self::fail( 'Integrated taxonomy reached term translation creation.' );
		} catch ( WPDieException ) {
			self::assertTrue( true );
		} finally {
			$_GET     = $previous_get;
			$_REQUEST = $previous_request;
		}

		set_current_screen( 'post' );
		$this->service( Editor_Assets::class )->enqueue();
		self::assertFalse( wp_script_is( 'pwmlang-editor', 'enqueued' ) );
		self::assertFalse( wp_style_is( 'pwmlang-editor', 'enqueued' ) );
	}

	public function test_integrated_types_register_no_linked_core_rest_fields(): void {
		global $wp_rest_additional_fields, $wp_rest_server;

		$this->set_modes( 'integrated', 'integrated' );
		unset( $wp_rest_additional_fields['post'], $wp_rest_additional_fields['category'] );
		$wp_rest_server = rest_get_server();
		$this->service( Resource_Fields::class )->register_fields();

		self::assertArrayNotHasKey( 'language', $wp_rest_additional_fields['post'] ?? array() );
		self::assertArrayNotHasKey( 'translations', $wp_rest_additional_fields['post'] ?? array() );
		self::assertArrayNotHasKey( 'language', $wp_rest_additional_fields['category'] ?? array() );
		self::assertArrayNotHasKey( 'translations', $wp_rest_additional_fields['category'] ?? array() );
	}

	/**
	 * @dataProvider integrated_post_routes
	 */
	public function test_integrated_posts_reject_linked_rest_routes( string $method, string $route, array $body = array() ): void {
		global $wp_rest_server;

		$this->set_modes( 'integrated', 'integrated' );
		$source         = self::factory()->post->create();
		$target         = self::factory()->post->create();
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( $method, sprintf( $route, $source ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$params = array_merge(
			array(
				'language'  => 'en',
				'target_id' => $target,
				'confirmed' => true,
			),
			$body
		);
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );

		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] ?? '' );
	}

	/**
	 * @return array<string, array{string,string,array<string,mixed>}>
	 */
	public function integrated_post_routes(): array {
		return array(
			'lookup'          => array( 'GET', '/pwmlang/v1/translations/post/%d', array( 'context' => 'view' ) ),
			'create'          => array( 'POST', '/pwmlang/v1/translations/posts/%d/create', array() ),
			'link'            => array( 'POST', '/pwmlang/v1/translations/post/%d/link', array() ),
			'unlink'          => array( 'DELETE', '/pwmlang/v1/translations/post/%d/link', array() ),
			'change language' => array( 'POST', '/pwmlang/v1/objects/post/%d/language', array() ),
		);
	}

	/**
	 * @dataProvider integrated_term_routes
	 */
	public function test_integrated_terms_reject_linked_rest_routes( string $method, string $route, array $body = array() ): void {
		global $wp_rest_server;

		$this->set_modes( 'integrated', 'integrated' );
		$source         = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$target         = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( $method, sprintf( $route, $source ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$params = array_merge(
			array(
				'taxonomy'  => 'category',
				'language'  => 'en',
				'target_id' => $target,
				'confirmed' => true,
			),
			$body
		);
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );

		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] ?? '' );
	}

	/**
	 * @return array<string, array{string,string,array<string,mixed>}>
	 */
	public function integrated_term_routes(): array {
		return array(
			'lookup'          => array( 'GET', '/pwmlang/v1/translations/term/%d', array() ),
			'create'          => array( 'POST', '/pwmlang/v1/translations/terms/%d/create', array() ),
			'link'            => array( 'POST', '/pwmlang/v1/translations/term/%d/link', array() ),
			'unlink'          => array( 'DELETE', '/pwmlang/v1/translations/term/%d/link', array() ),
			'change language' => array( 'POST', '/pwmlang/v1/objects/term/%d/language', array() ),
		);
	}

	/**
	 * @dataProvider mixed_relationship_modes
	 */
	public function test_mixed_mode_relationships_preserve_the_exact_requested_term(
		?string $post_mode,
		?string $taxonomy_mode
	): void {
		global $wpdb;

		$this->set_modes( $post_mode, $taxonomy_mode );
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term_id ) );

		$result = wp_set_object_terms( $post_id, array( $term_id ), 'category', false );

		self::assertIsArray( $result );
		self::assertSame( array( $term_id ), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
	}

	/**
	 * @return array<string, array{?string,?string}>
	 */
	public function mixed_relationship_modes(): array {
		return array(
			'integrated post and linked taxonomy'     => array( 'integrated', 'linked' ),
			'linked post and integrated taxonomy'     => array( 'linked', 'integrated' ),
			'integrated post and integrated taxonomy' => array( 'integrated', 'integrated' ),
			'off post and linked taxonomy'            => array( null, 'linked' ),
			'linked post and off taxonomy'            => array( 'linked', null ),
		);
	}

	public function test_integrated_post_relationship_does_not_block_linked_term_language_change(): void {
		global $wpdb;

		$this->set_modes( 'integrated', 'linked' );
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term_id ) );
		wp_set_object_terms( $post_id, array( $term_id ), 'category', false );
		$term_taxonomy_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				'category'
			)
		);
		$coordinator      = $this->service( Term_Assignment_Coordinator::class );

		self::assertTrue( $coordinator->can_change_term_language( $term_taxonomy_id, 'en' ) );
	}

	private function set_modes( ?string $post_mode, ?string $taxonomy_mode ): void {
		$settings                    = get_option( Settings_Repository::OPTION, array() );
		$settings['post_type_modes'] = null === $post_mode ? array() : array( 'post' => $post_mode );
		$settings['taxonomy_modes']  = null === $taxonomy_mode ? array() : array( 'category' => $taxonomy_mode );
		update_option( Settings_Repository::OPTION, $settings, false );
	}

	private function service( string $service_class ): object {
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof $service_class ) {
				return $service;
			}
		}

		self::fail( 'Missing service: ' . $service_class );
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_CH',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
