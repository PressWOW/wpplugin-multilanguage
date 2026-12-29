<?php
/**
 * REST language collection integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

final class Rest_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function set_up(): void {
		parent::set_up();
		$this->ensure_rest_server();
	}

	public function test_editor_parent_collection_uses_the_exact_edited_page_language(): void {
		$this->set_language_settings( array( 'page' ), array() );
		$child = $this->seed_post( 'en', 'page' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$request->set_query_params(
			array(
				'language'       => 'all',
				'parent_exclude' => array( $child ),
				'exclude'        => array( $child ),
				'per_page'       => 100,
			)
		);
		$args = apply_filters( 'rest_page_query', array(), $request );
		self::assertSame( 'en', $request->get_param( 'language' ) );
		self::assertSame( 'en', $args['language'] ?? null );
		self::assertTrue( $args['_pwmlang_rest_request'] ?? false );
	}

	/** @dataProvider rest_collection_cases */
	public function test_collections_expose_language_and_enforce_filter_and_all_boundaries( string $route, string $language, ?string $role, array $present, array $absent, bool $exact ): void {
		$en_post = $this->seed_post( 'en' );
		$de_post = $this->seed_post( 'de' );
		$en_cat  = $this->seed_term( 'category', 'en' );
		$de_cat  = $this->seed_term( 'category', 'de' );
		$en_c    = self::factory()->comment->create( array( 'comment_post_ID' => $en_post ) );
		$de_c    = self::factory()->comment->create( array( 'comment_post_ID' => $en_post ) );
		$this->set_comment_language( $en_c, 'en' );
		$this->set_comment_language( $de_c, 'de' );
		$seeded = array(
			'en_post' => $en_post,
			'de_post' => $de_post,
			'en_cat'  => $en_cat,
			'de_cat'  => $de_cat,
			'en_c'    => $en_c,
			'de_c'    => $de_c,
		);
		if ( null !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}

		$response = $this->rest_json( 'GET', $route, array( 'language' => $language ), null !== $role );
		self::assertSame( 200, $response->get_status() );
		$ids = wp_list_pluck( $response->get_data(), 'id' );
		if ( $exact ) {
			self::assertSame( array_map( static fn( string $k ): int => $seeded[ $k ], $present ), $ids );
			return;
		}
		foreach ( $present as $key ) {
			self::assertContains( $seeded[ $key ], $ids );
		}
		foreach ( $absent as $key ) {
			self::assertNotContains( $seeded[ $key ], $ids );
		}
	}

	/** @return array<string, array{string, string, ?string, array<int, string>, array<int, string>, bool}> */
	public static function rest_collection_cases(): array {
		return array(
			'posts filtered by language'  => array( '/wp/v2/posts', 'de', null, array( 'de_post' ), array(), true ),
			'anonymous all stays default' => array( '/wp/v2/posts', 'all', null, array( 'en_post' ), array( 'de_post' ), false ),
			'editor all sees all posts'   => array( '/wp/v2/posts', 'all', 'editor', array( 'en_post', 'de_post' ), array(), false ),
			'categories filtered'         => array( '/wp/v2/categories', 'de', null, array( 'de_cat' ), array(), true ),
			'comments filtered'           => array( '/wp/v2/comments', 'de', null, array( 'de_c' ), array(), true ),
		);
	}

	public function test_schema_hostile_rejection_and_staged_alias_handling(): void {
		self::assertArrayHasKey( 'language', $this->rest_json( 'OPTIONS', '/wp/v2/posts', array(), false )->get_data()['endpoints'][0]['args'] );
		self::assertArrayNotHasKey( 'language', $this->rest_json( 'OPTIONS', '/wp/v2/pages', array(), false )->get_data()['endpoints'][0]['args'] );

		foreach ( array( 'zz', '../../de', 'de<script>' ) as $language ) {
			$response = $this->rest_json( 'GET', '/wp/v2/posts', array( 'language' => $language ), false );
			self::assertSame( 400, $response->get_status(), $language );
			self::assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
		self::assertSame( 200, $this->rest_json( 'GET', '/wp/v2/posts', array( 'language' => 'all' ), false )->get_status() );

		Test_Service_Factory::languages()->mutations->plan_code_change( 'de', 'it', 'rest-query-alias' );
		$post_id  = $this->seed_post( 'it' );
		$response = $this->rest_json( 'GET', '/wp/v2/posts', array( 'language' => 'it' ), false );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( array( $post_id ), wp_list_pluck( $response->get_data(), 'id' ) );
		self::assertSame( 400, $this->rest_json( 'GET', '/wp/v2/posts', array( 'language' => 'fr' ), false )->get_status() );
	}

	public function test_inactive_language_requires_one_exact_editable_post_or_term_in_edit_context(): void {
		$allowed_post = $this->seed_post( 'fr' );
		$denied_post  = $this->seed_post( 'fr' );
		$allowed_term = $this->seed_term( 'category', 'fr' );
		$denied_term  = $this->seed_term( 'category', 'fr' );
		$user_id      = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$deny_exact = static fn( array $caps, string $cap, int $uid, array $args ): array => $user_id === $uid && ( ( 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $denied_post ) || ( 'edit_term' === $cap && (int) ( $args[0] ?? 0 ) === $denied_term ) )
			? array( 'do_not_allow' )
			: $caps;

		$this->with_filter(
			'map_meta_cap',
			$deny_exact,
			function () use ( $allowed_post, $denied_post, $allowed_term, $denied_term ): void {
				$schema = $this->rest_json( 'OPTIONS', '/wp/v2/categories', array(), false )->get_data()['endpoints'][0]['args']['language'];
				self::assertArrayNotHasKey( 'enum', $schema );
				self::assertStringNotContainsString( 'fr', (string) wp_json_encode( $schema ) );

				foreach ( array( array( '/wp/v2/posts', $allowed_post, $denied_post ), array( '/wp/v2/categories', $allowed_term, $denied_term ) ) as list( $route, $allowed_id, $denied_id ) ) {
					$ok = $this->edit_fr( $route, $allowed_id );
					self::assertSame( 200, $ok->get_status(), wp_json_encode( $ok->get_data() ) );
					self::assertSame( array( $allowed_id ), wp_list_pluck( $ok->get_data(), 'id' ) );
					self::assertSame( 400, $this->edit_fr( $route, $denied_id )->get_status() );
				}
				self::assertSame( 400, $this->edit_fr( '/wp/v2/categories' )->get_status() );
			},
			10,
			4
		);
	}

	private function edit_fr( string $route, ?int $id = null ): WP_REST_Response {
		$params = array(
			'context'  => 'edit',
			'language' => 'fr',
		);
		if ( null !== $id ) {
			$params['include'] = array( $id );
		}
		return $this->rest_json( 'GET', $route, $params );
	}
}
