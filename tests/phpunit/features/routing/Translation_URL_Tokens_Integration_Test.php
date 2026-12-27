<?php
/**
 * Translation URL token runtime integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;

/**
 * Covers mode-aware token resolution through the initialized plugin runtime.
 */
final class Translation_URL_Tokens_Integration_Test extends WP_UnitTestCase {

	private string $old_permalink;

	private ?string $old_request_uri = null;

	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();
		$this->old_request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI'] = '/';
		$this->old_permalink = (string) get_option( 'permalink_structure', '' );
		update_option( 'permalink_structure', '/%postname%/' );
		$wp_rewrite->init();
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 'en_US', 0 ),
					'de' => $this->language( 'de', 'de_DE', 1 ),
					'fr' => $this->language( 'fr', 'fr_FR', 2 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array( 'page' => 'linked' ),
				'taxonomy_modes'   => array(),
			),
			false
		);
		flush_rewrite_rules( false );
		wp_set_current_user( 0 );
		wp_cache_flush();
	}

	public function tear_down(): void {
		global $post, $wp_rewrite;

		wp_reset_postdata();
		$post                   = null;
		$_SERVER['REQUEST_URI'] = '/';
		do_action( 'init' );
		if ( null === $this->old_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		}
		delete_option( Test_Language_Runtime::OPTION );
		update_option( 'permalink_structure', $this->old_permalink );
		$wp_rewrite->init();
		wp_set_current_user( 0 );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_linked_mode_resolves_public_members_and_preserves_unknown_languages(): void {
		global $post;

		$members = $this->linked_group(
			array(
				'en' => 'publish',
				'de' => 'publish',
			)
		);
		$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );
		$buffer = $this->buffer();

		self::assertSame(
			esc_url( pwmlang_get_exact_post_url( $members['de'] ) ),
			$this->resolved_url( $buffer, '//translation-url-de' )
		);
		self::assertSame(
			esc_url( pwmlang_get_exact_post_url( $members['de'] ) ),
			$this->resolved_url( $buffer, 'http://translation-url-de' )
		);
		self::assertSame(
			esc_url( pwmlang_get_exact_post_url( $members['de'] ) ),
			$this->resolved_url( $buffer, 'https://translation-url-de' )
		);
		self::assertSame(
			esc_url( pwmlang_get_exact_post_url( $members['en'] ) ),
			$this->resolved_url( $buffer, '//translation-url-en' )
		);
		self::assertSame(
			esc_url( pwmlang_get_language_home_url( 'fr' ) ),
			$this->resolved_url( $buffer, '//translation-url-fr' )
		);
		self::assertSame( '//translation-url-xx', $this->resolved_url( $buffer, '//translation-url-xx' ) );

		$secondary = self::factory()->post->create_and_get(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'secondary-loop-page',
			)
		);
		$post      = $secondary;
		setup_postdata( $secondary );

		self::assertSame(
			esc_url( pwmlang_get_exact_post_url( $members['de'] ) ),
			$this->resolved_url( $buffer, '//translation-url-de' ),
			'Token resolution must use the queried object, not a secondary loop global.'
		);
	}

	public function test_linked_mode_falls_back_for_every_non_public_translation_status(): void {
		$buffer = $this->buffer();

		foreach ( array( 'draft', 'pending', 'future', 'private' ) as $status ) {
			$members = $this->linked_group(
				array(
					'en' => 'publish',
					'de' => $status,
				)
			);
			$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );

			self::assertSame(
				esc_url( pwmlang_get_language_home_url( 'de' ) ),
				$this->resolved_url( $buffer, '//translation-url-de' ),
				'Non-public linked status should fall back: ' . $status
			);
		}
	}

	public function test_linked_mode_falls_back_for_editable_non_public_translation_statuses(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$buffer = $this->buffer();

		foreach ( array( 'draft', 'pending', 'future', 'private' ) as $status ) {
			$members = $this->linked_group(
				array(
					'en' => 'publish',
					'de' => $status,
				)
			);
			$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );

			self::assertSame(
				$members['de'],
				pwmlang_get_post_translations( $members['en'] )['de'] ?? 0,
				'Administrators should receive the editable linked member: ' . $status
			);
			self::assertSame(
				esc_url( pwmlang_get_language_home_url( 'de' ) ),
				$this->resolved_url( $buffer, '//translation-url-de' ),
				'Editable non-public linked targets should still fall back: ' . $status
			);
		}
	}

	public function test_inactive_known_language_remains_unresolved_for_an_administrator(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_language_active( 'fr', false );
		$members = $this->linked_group( array( 'en' => 'publish' ) );
		$this->go_to( pwmlang_get_exact_post_url( $members['en'] ) );

		$record = pwmlang_get_language( 'fr' );
		self::assertIsArray( $record );
		self::assertFalse( (bool) $record['active'] );
		self::assertSame(
			'//translation-url-fr',
			$this->resolved_url( $this->buffer(), '//translation-url-fr' )
		);
	}

	public function test_integrated_mode_resolves_the_queried_post_and_off_mode_falls_back(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'integrated-token-page',
			)
		);
		$this->set_page_mode( 'integrated' );
		$this->go_to( get_permalink( $post_id ) );
		$buffer   = $this->buffer();
		$expected = pwmlang_with_language( 'de', static fn(): string => pwmlang_get_exact_post_url( $post_id ) );

		self::assertIsString( $expected );
		self::assertSame( esc_url( $expected ), $this->resolved_url( $buffer, '//translation-url-de' ) );

		$this->set_page_mode( 'off' );
		self::assertSame(
			esc_url( pwmlang_get_language_home_url( 'de' ) ),
			$this->resolved_url( $buffer, '//translation-url-de' )
		);

		$draft_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->set_page_mode( 'integrated' );
		$this->set_queried_post( $draft_id );
		self::assertSame(
			esc_url( pwmlang_get_language_home_url( 'de' ) ),
			$this->resolved_url( $buffer, '//translation-url-de' )
		);
	}

	public function test_integrated_mode_falls_back_for_an_editable_non_public_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_page_mode( 'integrated' );
		$draft_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$this->set_queried_post( $draft_id );

		self::assertNotSame( '', pwmlang_get_exact_post_url( $draft_id ) );
		self::assertSame(
			esc_url( pwmlang_get_language_home_url( 'de' ) ),
			$this->resolved_url( $this->buffer(), '//translation-url-de' )
		);
	}

	public function test_non_singular_requests_ignore_the_global_post_and_use_language_home(): void {
		global $post;

		$members = $this->linked_group(
			array(
				'en' => 'publish',
				'de' => 'publish',
			)
		);
		$this->go_to( home_url( '/?s=translation-token-no-results' ) );
		$post = get_post( $members['en'] );

		self::assertFalse( is_singular() );
		self::assertSame(
			esc_url( pwmlang_get_language_home_url( 'de' ) ),
			$this->resolved_url( $this->buffer(), '//translation-url-de' )
		);
	}

	private function buffer(): Translation_URL_Token_Buffer {
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof Translation_URL_Token_Buffer ) {
				return $service;
			}
		}

		self::fail( 'The initialized frontend runtime must compose Translation_URL_Token_Buffer.' );
	}

	private function resolved_url( Translation_URL_Token_Buffer $buffer, string $token ): string {
		return $buffer->replace( $token );
	}

	/**
	 * @param array<string,string> $statuses Language-to-status map.
	 * @return array<string,int>
	 */
	private function linked_group( array $statuses ): array {
		global $wpdb;

		$group_id = wp_generate_uuid4();
		$members  = array();
		foreach ( $statuses as $language => $status ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => $status,
					'post_name'   => $language . '-' . $status . '-' . wp_generate_password( 6, false ),
					'post_date'   => 'future' === $status ? '2035-01-01 12:00:00' : current_time( 'mysql' ),
				)
			);
			$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $post_id ) );
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group_id,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
			clean_post_cache( $post_id );
			$members[ $language ] = $post_id;
		}
		( new Cache_Versions() )->bump( 'posts' );

		return $members;
	}

	private function set_page_mode( string $mode ): void {
		$settings                            = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['page'] = $mode;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
	}

	private function set_language_active( string $language, bool $active ): void {
		$settings                                     = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['languages'][ $language ]['active'] = $active;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
	}

	private function set_queried_post( int $post_id ): void {
		$query                    = new WP_Query();
		$query->queried_object    = get_post( $post_id );
		$query->queried_object_id = $post_id;
		$query->is_page           = true;
		$query->is_singular       = true;
		$GLOBALS['wp_query']      = $query;
	}

	/** @return array<string,mixed> */
	private function language( string $code, string $locale, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $locale,
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
