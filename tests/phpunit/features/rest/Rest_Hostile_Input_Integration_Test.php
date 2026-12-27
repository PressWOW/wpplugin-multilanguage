<?php
/**
 * REST hostile-input integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Content_Mode;

/**
 * Verifies bounded parsing and stable errors.
 */
final class Rest_Hostile_Input_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		pwmlang_activate();
		$languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en' ) as $position => $code ) {
			$languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_' . strtoupper( $code ),
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		Test_Service_Factory::modes()->set_post_mode( 'post', Content_Mode::LINKED );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
	}

	public function test_hostile_language_codes_ids_kinds_and_paths_are_rejected(): void {
		foreach (
			array(
				'/pwmlang/v1/translations/post/0',
				'/pwmlang/v1/translations/post/999999999999999999999999',
				'/pwmlang/v1/translations/comment/1',
				'/pwmlang/v1/translations/..%2Fpost/1',
			) as $route
		) {
			self::assertContains( rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status(), array( 400, 404 ) );
		}
	}

	public function test_oversized_nested_settings_and_invalid_field_identifiers_are_rejected_before_callbacks(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$fields_request = new WP_REST_Request( 'GET', '/pwmlang/v1/fields' );
		$fields_request->set_query_params(
			array(
				'kind' => 'post',
				'type' => '../../post',
			)
		);
		$fields = rest_do_request( $fields_request );
		self::assertSame( 400, $fields->get_status() );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'action'   => 'add_language',
				'language' => array_fill( 0, 1000, array( 'nested' => array( 'x' ) ) ),
			)
		);
		$response = rest_do_request( $request );
		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_semantically_invalid_language_has_the_stable_plugin_error(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post    = self::factory()->post->create();
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/post/' . $post . '/language' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'zz' ) );
		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'pwmlang_invalid_language', $response->get_data()['code'] );
	}

	public function test_inactive_language_has_the_stable_plugin_error(): void {
		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['en']['active'] = false;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post    = self::factory()->post->create();
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/post/' . $post . '/language' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'en' ) );
		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'pwmlang_invalid_language', $response->get_data()['code'] );
	}

	public function test_resource_fields_tolerate_numeric_string_term_count_and_rest_api_init_is_idempotent(): void {
		global $wp_filter;

		do_action( 'rest_api_init' );
		do_action( 'rest_api_init' );

		$register_fields_count = 0;
		if ( isset( $wp_filter['rest_api_init'] ) && $wp_filter['rest_api_init'] instanceof WP_Hook ) {
			foreach ( $wp_filter['rest_api_init']->callbacks as $priority_callbacks ) {
				foreach ( $priority_callbacks as $entry ) {
					$function = $entry['function'] ?? null;
					if (
						is_array( $function )
						&& ( $function[0] ?? null ) instanceof \PressWOW\MultiLanguage\REST\Resource_Fields
						&& 'register_fields' === ( $function[1] ?? '' )
					) {
						++$register_fields_count;
					}
				}
			}
		}
		self::assertSame( 1, $register_fields_count );
		self::assertSame( '5', apply_filters( 'get_terms', '5', array( 'category' ), array( 'fields' => 'count' ), new WP_Term_Query() ) );
	}
}
