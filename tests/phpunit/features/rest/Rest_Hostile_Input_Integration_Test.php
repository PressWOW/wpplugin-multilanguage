<?php
/**
 * REST hostile-input integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\REST\Resource_Fields;

/** Verifies bounded parsing and stable errors. */
final class Rest_Hostile_Input_Integration_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'de', 'en' ), 'de', array( 'post' => 'linked' ) );
		$this->ensure_rest_server();
	}

	/**
	 * @dataProvider hostile_request_provider
	 * @param array<string, mixed> $params   Request params.
	 * @param array<int, int>      $statuses Accepted error status codes.
	 */
	public function test_hostile_inputs_are_rejected_before_callbacks( string $method, string $route, array $params, bool $as_admin, array $statuses, ?string $code ): void {
		if ( $as_admin ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		}
		$response = $this->rest_json( $method, $route, $params, $as_admin );
		self::assertContains( $response->get_status(), $statuses );
		if ( null !== $code ) {
			self::assertSame( $code, $response->get_data()['code'] );
		}
	}

	/** @return array<string, array{string, string, array<string, mixed>, bool, array<int, int>, ?string}> */
	public function hostile_request_provider(): array {
		return array(
			'zero id'            => array( 'GET', '/pwmlang/v1/translations/post/0', array(), false, array( 400, 404 ), null ),
			'overflow id'        => array( 'GET', '/pwmlang/v1/translations/post/999999999999999999999999', array(), false, array( 400, 404 ), null ),
			'unknown kind'       => array( 'GET', '/pwmlang/v1/translations/comment/1', array(), false, array( 400, 404 ), null ),
			'path traversal'     => array( 'GET', '/pwmlang/v1/translations/..%2Fpost/1', array(), false, array( 400, 404 ), null ),
			'invalid field type' => array( 'GET', '/pwmlang/v1/fields', array_combine( array( 'kind', 'type' ), array( 'post', '../../post' ) ), true, array( 400 ), null ),
			'oversized settings' => array( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'language' ), array( 'add_language', array_fill( 0, 1000, array( 'nested' => array( 'x' ) ) ) ) ), true, array( 400 ), 'rest_invalid_param' ),
		);
	}

	public function test_invalid_or_inactive_language_has_the_stable_plugin_error(): void {
		foreach ( array( array( 'zz', false ), array( 'en', true ) ) as $case ) {
			if ( $case[1] ) {
				$this->seed_languages( array( self::language( 'de', position: 1 ), self::language( 'en', position: 2, active: false ) ), 'de', array( 'post' => 'linked' ) );
			}
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$response = $this->rest_json( 'POST', '/pwmlang/v1/objects/post/' . self::factory()->post->create() . '/language', array( 'language' => $case[0] ) );
			self::assertSame( 400, $response->get_status() );
			self::assertSame( 'pwmlang_invalid_language', $response->get_data()['code'] );
		}
	}

	public function test_resource_fields_tolerate_numeric_string_term_count_and_rest_api_init_is_idempotent(): void {
		global $wp_filter;

		foreach ( array( 1, 2 ) as $pass ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
			do_action( 'rest_api_init' );
		}
		$count = 0;
		foreach ( ( $wp_filter['rest_api_init'] ?? null ) instanceof WP_Hook ? $wp_filter['rest_api_init']->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$fn     = $entry['function'] ?? null;
				$count += ( is_array( $fn ) && ( $fn[0] ?? null ) instanceof Resource_Fields && 'register_fields' === ( $fn[1] ?? '' ) ) ? 1 : 0;
			}
		}
		self::assertSame( 1, $count );
		self::assertSame( '5', apply_filters( 'get_terms', '5', array( 'category' ), array( 'fields' => 'count' ), new WP_Term_Query() ) );
	}
}
