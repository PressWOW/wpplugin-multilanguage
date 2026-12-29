<?php
/**
 * Registered taxonomy-assignment synchronization through admin AJAX.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Sync\Sync_Engine;

/** @group ajax */
final class Post_Taxonomy_Assignment_Ajax_Integration_Test extends WP_Ajax_UnitTestCase {

	private const ACTION   = 'pwmlang_test_save_private_assignment';
	private const TAXONOMY = 'pwseo_cornerstone';

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Sync_Engine::OPTION );
		wp_cache_flush();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );

		$languages = Test_Service_Factory::languages();
		foreach ( array( 'en', 'de' ) as $position => $code ) {
			$languages->commands->add( array_combine( array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' ), array( $code, $code . '_CH', strtoupper( $code ), strtoupper( $code ), 'ltr', $position, true, $code ) ) );
		}
		$languages->commands->set_default( 'en' );
		register_taxonomy( self::TAXONOMY, array( 'post' ), array_combine( array( 'multilanguage', 'public', 'show_ui', 'show_in_rest' ), array( true, false, true, false ) ) );
		$modes = Test_Service_Factory::modes( $wpdb );
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( self::TAXONOMY, Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pwmlang_post_taxonomy_assignments', array( $this, 'register_assignment' ), 10, 2 );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'save_assignment' ) );
	}

	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'pwmlang_post_taxonomy_assignments', array( $this, 'register_assignment' ), 10 );
		remove_action( 'wp_ajax_' . self::ACTION, array( $this, 'save_assignment' ) );
		unregister_taxonomy( self::TAXONOMY );
		After_Commit_Publications::discard_deferred( $wpdb );
		parent::tear_down();
	}

	/** @return array<string, array{copy: bool, link: bool}> */
	public function register_assignment( array $registrations, string $post_type ): array {
		if ( 'post' === $post_type ) {
			$registrations[ self::TAXONOMY ] = array_combine( array( 'copy', 'link' ), array( true, true ) );
		}

		return $registrations;
	}

	public function save_assignment(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		$post_id  = absint( $_POST['post_id'] ?? 0 );
		$term_ids = array_values( array_filter( array_map( 'absint', (array) ( $_POST['term_ids'] ?? array() ) ) ) );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$result = wp_set_object_terms( $post_id, $term_ids, self::TAXONOMY );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 500 );
		}
		wp_send_json_success( array( 'ajax' => wp_doing_ajax() ) );
	}

	public function test_authenticated_ajax_assignment_maps_the_linked_private_taxonomy(): void {
		global $wpdb;

		$source      = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$target      = (int) $this->rest_post( '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'de' ), 201 )['id'];
		$source_term = self::factory()->term->create( array( 'taxonomy' => self::TAXONOMY ) );
		$target_term = self::factory()->term->create( array( 'taxonomy' => self::TAXONOMY ) );
		self::assertTrue( pwmlang_set_term_language( $source_term, self::TAXONOMY, 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $target_term, self::TAXONOMY, 'de' ) );
		$this->rest_post( '/pwmlang/v1/translations/term/' . $source_term . '/link', array_combine( array( 'taxonomy', 'target_id', 'language' ), array( self::TAXONOMY, $target_term, 'de' ) ), 200 );

		$_POST      = array_combine( array( 'nonce', 'post_id', 'term_ids' ), array( wp_create_nonce( self::ACTION ), $source, array( $source_term ) ) );
		$terminated = false;
		try {
			$this->_handleAjax( self::ACTION );
		} catch ( WPAjaxDieContinueException ) {
			$terminated = true;
		}

		$response = json_decode( $this->_last_response, true, 512, JSON_THROW_ON_ERROR );
		self::assertTrue( $terminated, 'The AJAX handler must terminate through wp_send_json_success().' );
		self::assertTrue( $response['success'] );
		self::assertTrue( $response['data']['ajax'] );
		$assigned = $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $target, self::TAXONOMY ) );
		self::assertSame( array( $target_term ), array_map( 'intval', $assigned ) );
	}

	/**
	 * @param array<string, mixed> $params Body params.
	 * @return array<string, mixed>
	 */
	private function rest_post( string $route, array $params, int $expected_status ): array {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( $params );
		$response = rest_do_request( $request );
		self::assertSame( $expected_status, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return (array) $response->get_data();
	}
}
