<?php
/**
 * Translation URL token runtime integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;

final class Translation_URL_Tokens_Integration_Test extends Integration_Test_Case {

	private string $old_permalink;
	private ?string $old_request_uri = null;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_request_uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/';
		$this->old_permalink    = (string) get_option( 'permalink_structure', '' );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		delete_option( 'rewrite_rules' );
		$this->seed_languages( array( 'en', 'de', 'fr' ), 'en', array( 'page' => 'linked' ) );
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $wp_rewrite;

		wp_reset_postdata();
		$this->set_global_post( null );
		$_SERVER['REQUEST_URI'] = '/';
		do_action( 'init' );
		if ( null === $this->old_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		}
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_linked_mode_resolves_public_members_ignores_secondary_loop_and_keeps_unknowns(): void {
		$members = $this->linked_pair( 'publish' );
		$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );
		$buffer = $this->buffer();
		$de_url = esc_url( pwmlang_get_exact_post_url( $members['de'] ) );

		foreach ( array( '//translation-url-de', 'http://translation-url-de', 'https://translation-url-de' ) as $token ) {
			self::assertSame( $de_url, $buffer->replace( $token ) );
		}
		self::assertSame( esc_url( pwmlang_get_exact_post_url( $members['en'] ) ), $buffer->replace( '//translation-url-en' ) );
		self::assertSame( esc_url( pwmlang_get_language_home_url( 'fr' ) ), $buffer->replace( '//translation-url-fr' ) );
		self::assertSame( '//translation-url-xx', $buffer->replace( '//translation-url-xx' ) );

		$secondary = get_post( $this->make_page( 'publish', 'secondary-loop-page' ) );
		$this->set_global_post( $secondary );
		setup_postdata( $secondary );
		self::assertSame( $de_url, $buffer->replace( '//translation-url-de' ) );
	}

	/**
	 * @dataProvider non_public_linked_roles
	 */
	public function test_linked_mode_falls_back_for_every_non_public_status_regardless_of_role( bool $as_admin ): void {
		if ( $as_admin ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		}
		$buffer = $this->buffer();
		foreach ( array( 'draft', 'pending', 'future', 'private' ) as $status ) {
			$members = $this->linked_pair( $status );
			$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );
			if ( $as_admin ) {
				self::assertSame( $members['de'], pwmlang_get_post_translations( $members['en'] )['de'] ?? 0 );
			}
			self::assertSame( esc_url( pwmlang_get_language_home_url( 'de' ) ), $buffer->replace( '//translation-url-de' ) );
		}
	}

	/** @return array<string, array{bool}> */
	public static function non_public_linked_roles(): array {
		return array(
			'anonymous visitor' => array( false ),
			'administrator'     => array( true ),
		);
	}

	public function test_inactive_known_language_and_non_singular_requests_follow_visibility_rules(): void {
		$members = $this->linked_pair( 'publish' );
		$this->go_to( home_url( '/?s=translation-token-no-results' ) );
		$this->set_global_post( get_post( $members['en'] ) );
		self::assertFalse( is_singular() );
		self::assertSame( esc_url( pwmlang_get_language_home_url( 'de' ) ), $this->buffer()->replace( '//translation-url-de' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->update_setting( 'languages', 'fr', false );
		$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );
		$record = pwmlang_get_language( 'fr' );
		self::assertIsArray( $record );
		self::assertFalse( (bool) $record['active'] );
		self::assertSame( '//translation-url-fr', $this->buffer()->replace( '//translation-url-fr' ) );
	}

	public function test_integrated_and_off_modes_resolve_public_and_fallback_non_public_posts(): void {
		$post_id = $this->make_page( 'publish', 'integrated-token-page' );
		$this->update_setting( 'post_type_modes', 'page', 'integrated' );
		$this->go_to( get_permalink( $post_id ) );
		$buffer   = $this->buffer();
		$expected = pwmlang_with_language( 'de', static fn(): string => pwmlang_get_exact_post_url( $post_id ) );
		self::assertIsString( $expected );
		self::assertSame( esc_url( $expected ), $buffer->replace( '//translation-url-de' ) );

		$this->update_setting( 'post_type_modes', 'page', 'off' );
		self::assertSame( esc_url( pwmlang_get_language_home_url( 'de' ) ), $buffer->replace( '//translation-url-de' ) );

		$draft_id = $this->make_page( 'draft' );
		$this->update_setting( 'post_type_modes', 'page', 'integrated' );
		$this->set_queried_post( $draft_id );
		self::assertSame( esc_url( pwmlang_get_language_home_url( 'de' ) ), $buffer->replace( '//translation-url-de' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertNotSame( '', pwmlang_get_exact_post_url( $draft_id ) );
		self::assertSame( esc_url( pwmlang_get_language_home_url( 'de' ) ), $buffer->replace( '//translation-url-de' ) );
	}

	private function buffer(): Translation_URL_Token_Buffer {
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof Translation_URL_Token_Buffer ) {
				return $service;
			}
		}
		self::fail( 'The initialized frontend runtime must compose Translation_URL_Token_Buffer.' );
	}

	private function make_page( string $status = 'publish', string $slug = '' ): int {
		$args = array_combine( array( 'post_type', 'post_status', 'post_date' ), array( 'page', $status, 'future' === $status ? '2035-01-01 12:00:00' : current_time( 'mysql' ) ) );
		if ( '' !== $slug ) {
			$args['post_name'] = $slug;
		}
		return self::factory()->post->create( $args );
	}

	/** @return array{en: int, de: int} */
	private function linked_pair( string $de_status ): array {
		global $wpdb;

		$members = array_combine(
			array( 'en', 'de' ),
			array( $this->make_page( 'publish', 'en-publish-' . wp_generate_password( 6, false ) ), $this->make_page( $de_status, 'de-' . $de_status . '-' . wp_generate_password( 6, false ) ) )
		);
		foreach ( $members as $post_id ) {
			$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $post_id ) );
		}
		$this->seed_post_group( $members );
		return $members;
	}

	private function update_setting( string $section, string $key, mixed $value ): void {
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		if ( 'languages' === $section ) {
			$settings['languages'][ $key ]['active'] = $value;
		} else {
			$settings[ $section ][ $key ] = $value;
		}
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
	}

	private function set_queried_post( int $post_id ): void {
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_page           = true;
		$query->is_singular       = true;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates queried post for token buffer test.
		$GLOBALS['wp_query'] = $query;
	}

	private function set_global_post( ?WP_Post $target ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates secondary-loop global post.
		$GLOBALS['post'] = $target;
	}
}
