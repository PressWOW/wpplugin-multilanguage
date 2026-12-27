<?php
/**
 * REST language collection integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

/**
 * Verifies language is exposed and translated on core REST collections.
 */
final class Rest_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function test_editor_parent_collection_uses_the_exact_edited_page_language(): void {
		global $wp_rest_server;

		$this->set_language_settings( array( 'page' ), array() );
		$english_child = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$this->set_post_language( $english_child, 'en' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$request->set_query_params(
			array(
				'language'       => 'all',
				'parent_exclude' => array( $english_child ),
				'exclude'        => array( $english_child ),
				'per_page'       => 100,
			)
		);
		$args = apply_filters( 'rest_page_query', array(), $request );
		self::assertSame( 'en', $request->get_param( 'language' ) );
		self::assertSame( 'en', $args['language'] ?? null );
		self::assertTrue( $args['_pwmlang_rest_request'] ?? false );
	}

	public function test_post_collection_exposes_language_and_filters_results(): void {
		global $wp_rest_server;
		$en = self::factory()->post->create();
		$de = self::factory()->post->create();
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( 'language', 'de' );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( $de ), wp_list_pluck( $response->get_data(), 'id' ) );
		$options = rest_do_request( new WP_REST_Request( 'OPTIONS', '/wp/v2/posts' ) );
		self::assertArrayHasKey( 'language', $options->get_data()['endpoints'][0]['args'] );
	}

	public function test_anonymous_all_cannot_bypass_rest_filtering(): void {
		global $wp_rest_server;
		$en = self::factory()->post->create();
		$de = self::factory()->post->create();
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( 'language', 'all' );
		$data = rest_do_request( $request )->get_data();
		self::assertContains( $en, wp_list_pluck( $data, 'id' ) );
		self::assertNotContains( $de, wp_list_pluck( $data, 'id' ) );
	}

	public function test_unknown_and_hostile_rest_languages_are_rejected_without_changing_all_semantics(): void {
		global $wp_rest_server;
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		foreach ( array( 'zz', '../../de', 'de<script>' ) as $language ) {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
			$request->set_param( 'language', $language );
			$response = rest_do_request( $request );
			self::assertSame( 400, $response->get_status(), $language );
			self::assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}

		$all = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$all->set_param( 'language', 'all' );
		self::assertSame( 200, rest_do_request( $all )->get_status() );
	}

	public function test_staged_active_alias_is_accepted_while_inactive_language_remains_rejected(): void {
		global $wpdb, $wp_rest_server;

		$languages = Test_Service_Factory::languages();
		$post_id   = self::factory()->post->create();
		$languages->plan_code_change( 'de', 'it', 'rest-query-alias' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'it' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		$wp_rest_server = null;
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$alias = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$alias->set_param( 'language', 'it' );
		$response = rest_do_request( $alias );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( array( $post_id ), wp_list_pluck( $response->get_data(), 'id' ) );

		$inactive = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$inactive->set_param( 'language', 'fr' );
		self::assertSame( 400, rest_do_request( $inactive )->get_status() );
	}

	public function test_inactive_language_requires_one_exact_editable_post_or_term_in_edit_context(): void {
		global $wp_rest_server;

		$allowed_post = self::factory()->post->create();
		$denied_post  = self::factory()->post->create();
		$allowed_term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$denied_term  = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->set_post_language( $allowed_post, 'fr' );
		$this->set_post_language( $denied_post, 'fr' );
		$this->set_term_language( $allowed_term, 'fr' );
		$this->set_term_language( $denied_term, 'fr' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $denied_post, $denied_term, $user_id ): array {
			$object_id = (int) ( $args[0] ?? 0 );
			if (
				$user_id === $mapped_user_id
				&& (
					( 'edit_post' === $cap && $denied_post === $object_id )
					|| ( 'edit_term' === $cap && $denied_term === $object_id )
				)
			) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
		try {
			$options         = rest_do_request( new WP_REST_Request( 'OPTIONS', '/wp/v2/categories' ) );
			$language_schema = $options->get_data()['endpoints'][0]['args']['language'];
			self::assertArrayNotHasKey( 'enum', $language_schema );
			self::assertStringNotContainsString( 'fr', wp_json_encode( $language_schema ) );

			foreach (
				array(
					array( '/wp/v2/posts', $allowed_post, $denied_post ),
					array( '/wp/v2/categories', $allowed_term, $denied_term ),
				) as $case
			) {
				$allowed = new WP_REST_Request( 'GET', $case[0] );
				$allowed->set_query_params(
					array(
						'context'  => 'edit',
						'include'  => array( $case[1] ),
						'language' => 'fr',
					)
				);
				$allowed_response = rest_do_request( $allowed );
				self::assertSame( 200, $allowed_response->get_status(), wp_json_encode( $allowed_response->get_data() ) );
				self::assertSame( array( $case[1] ), wp_list_pluck( $allowed_response->get_data(), 'id' ) );

				$denied = new WP_REST_Request( 'GET', $case[0] );
				$denied->set_query_params(
					array(
						'context'  => 'edit',
						'include'  => array( $case[2] ),
						'language' => 'fr',
					)
				);
				self::assertSame( 400, rest_do_request( $denied )->get_status() );
			}

			$broad = new WP_REST_Request( 'GET', '/wp/v2/categories' );
			$broad->set_query_params(
				array(
					'context'  => 'edit',
					'language' => 'fr',
				)
			);
			self::assertSame( 400, rest_do_request( $broad )->get_status() );
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}
	}

	public function test_authenticated_editor_can_request_all_but_disabled_types_do_not_expose_language(): void {
		global $wp_rest_server;
		$en = self::factory()->post->create();
		$de = self::factory()->post->create();
		$this->set_post_language( $en, 'en' );
		$this->set_post_language( $de, 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_param( 'language', 'all' );
		$ids = wp_list_pluck( rest_do_request( $request )->get_data(), 'id' );
		self::assertContains( $en, $ids );
		self::assertContains( $de, $ids );

		$options = rest_do_request( new WP_REST_Request( 'OPTIONS', '/wp/v2/pages' ) );
		self::assertArrayNotHasKey( 'language', $options->get_data()['endpoints'][0]['args'] );
	}

	public function test_term_and_comment_rest_collections_translate_language_to_core_queries(): void {
		global $wp_rest_server;
		$post    = self::factory()->post->create();
		$en_term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$de_term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$en      = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de      = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_term_language( $en_term, 'en' );
		$this->set_term_language( $de_term, 'de' );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $de, 'de' );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );

		$terms = new WP_REST_Request( 'GET', '/wp/v2/categories' );
		$terms->set_param( 'language', 'de' );
		self::assertSame( array( $de_term ), wp_list_pluck( rest_do_request( $terms )->get_data(), 'id' ) );

		$comments = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$comments->set_param( 'language', 'de' );
		self::assertSame( array( $de ), wp_list_pluck( rest_do_request( $comments )->get_data(), 'id' ) );
	}
}
