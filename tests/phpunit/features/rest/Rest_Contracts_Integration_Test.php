<?php
/**
 * REST contract integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;

/** Locks route schemas, resource fields, and public response shapes. */
final class Rest_Contracts_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private string $old_permalink_structure;
	private ?string $old_request_uri = null;

	public function set_up(): void {
		parent::set_up();
		$this->old_request_uri         = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI']        = '/';
		$this->old_permalink_structure = (string) get_option( 'permalink_structure', '' );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->seed_languages( array( 'de', 'en' ), 'de', array( 'post' => 'linked' ), array( 'category' => 'linked' ) );
		$this->languages = Test_Service_Factory::languages();
		$this->ensure_rest_server();
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_URI'] = '/';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
		do_action( 'init' );
		if ( null === $this->old_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->old_request_uri;
		}
		restore_current_locale();
		update_option( 'permalink_structure', $this->old_permalink_structure );
		parent::tear_down();
	}

	public function test_frozen_routes_and_closed_response_schemas_are_registered_and_typed(): void {
		$routes = $this->ensure_rest_server()->get_routes();
		foreach ( array( 'languages', 'context', 'translations/post/(?P<id>[0-9]+)', 'translations/post/(?P<id>[0-9]+)/candidates', 'translations/term/(?P<id>[0-9]+)', 'translations/posts/(?P<id>[0-9]+)/create', 'translations/terms/(?P<id>[0-9]+)/create', 'translations/post/(?P<id>[0-9]+)/link', 'translations/term/(?P<id>[0-9]+)/link', 'objects/post/(?P<id>[0-9]+)/language', 'objects/term/(?P<id>[0-9]+)/language', 'settings', 'fields', 'jobs', 'jobs/(?P<id>[A-Za-z0-9_-]+)/run', 'jobs/(?P<id>[A-Za-z0-9_-]+)/retry' ) as $suffix ) {
			$route = '/pwmlang/v1/' . $suffix;
			self::assertArrayHasKey( $route, $routes, $route );
			foreach ( $routes[ $route ] as $ep ) {
				if ( is_array( $ep ) && isset( $ep['methods'] ) ) {
					self::assertIsCallable( $ep['permission_callback'] );
					self::assertIsArray( $ep['args'] ?? array() );
					self::assertIsCallable( $ep['schema'] ?? null );
				}
			}
		}

		foreach ( $routes as $route => $endpoints ) {
			if ( ! str_starts_with( $route, '/pwmlang/v1/' ) ) {
				continue;
			}
			foreach ( $endpoints as $ep ) {
				if ( is_array( $ep ) && isset( $ep['schema'] ) && is_callable( $ep['schema'] ) ) {
					$schema = call_user_func( $ep['schema'] );
					self::assertIsArray( $schema, $route );
					self::assertArrayHasKey( 'additionalProperties', $schema, $route );
					self::assertFalse( $schema['additionalProperties'], $route );
					self::assertArrayHasKey( 'required', $schema, $route );
				}
			}
		}

		$translations = $this->schema_for( '/pwmlang/v1/translations/post/(?P<id>[0-9]+)', 'GET' );
		$member       = $translations['properties']['members']['items'];
		$entry        = $translations['properties']['translations']['items'];
		self::assertContains( 'grouped', $translations['required'] );
		self::assertContains( 'members', $translations['required'] );
		self::assertSame( array( 'boolean', 'null' ), $translations['properties']['grouped']['type'] );
		self::assertSame( 'array', $translations['properties']['members']['type'] );
		self::assertSame( array( 'active_editable', 'active_viewable', 'occupied_hidden', 'trashed', 'stale_missing_object' ), $member['properties']['state']['enum'] );

		$candidates = $this->schema_for( '/pwmlang/v1/translations/post/(?P<id>[0-9]+)/candidates', 'GET' );
		self::assertSame( 'array', $candidates['type'] );

		$settings = $this->schema_for( '/pwmlang/v1/settings', 'GET' );
		foreach (
			array(
				array( $member, array( 'language', 'state' ) ),
				array( $entry, array( 'language', 'id', 'url', 'editable', 'edit_url' ) ),
				array( $candidates['items'], array( 'id', 'title', 'language', 'language_name', 'flag_url', 'in_other_group' ) ),
				array( $settings['properties']['languages']['items'], array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' ) ),
			) as $check
		) {
			self::assertSame( $check[1], $check[0]['required'] );
			self::assertFalse( $check[0]['additionalProperties'] );
		}

		$jobs = $this->schema_for( '/pwmlang/v1/jobs', 'GET' );
		self::assertContains( 'pending', $jobs['properties']['status']['enum'] );
		self::assertSame( 0, $jobs['properties']['processed']['minimum'] );
		self::assertSame( 1, $jobs['properties']['failed_ids']['items']['minimum'] );
	}

	/**
	 * @dataProvider response_shape_provider
	 * @param array<string, mixed> $params        Query params.
	 * @param array<int, string>   $expected_keys Expected top-level or item keys.
	 */
	public function test_public_and_privileged_collections_have_stable_complete_shapes( string $route, array $params, bool $as_admin, bool $list_item, array $expected_keys ): void {
		if ( $as_admin ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		}
		$response = $this->rest_json( 'GET', $route, $params, $as_admin );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( $expected_keys, array_keys( $list_item ? $response->get_data()[0] : $response->get_data() ) );
	}

	/** @return array<string, array{string, array<string, mixed>, bool, bool, array<int, string>}> */
	public function response_shape_provider(): array {
		return array(
			'languages'   => array( '/pwmlang/v1/languages', array(), false, true, array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag', 'flag_url', 'home_url', 'default', 'writable' ) ),
			'context'     => array( '/pwmlang/v1/context', array(), false, false, array( 'language', 'default_language', 'all_languages', 'source' ) ),
			'post fields' => array( '/pwmlang/v1/fields', array_combine( array( 'kind', 'type' ), array( 'post', 'post' ) ), true, true, array( 'key', 'label', 'copy', 'link', 'object_kind' ) ),
			'options'     => array( '/pwmlang/v1/fields', array( 'kind' => 'option' ), true, true, array( 'key', 'option', 'path', 'type', 'object_kind' ) ),
		);
	}

	public function test_settings_rest_accepts_explicit_content_modes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->rest_json( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'object_type', 'mode' ), array( 'set_post_type_mode', 'page', 'integrated' ) ) );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'integrated', $response->get_data()['post_type_modes']['page'] );
		self::assertArrayNotHasKey( 'enabled_post_types', get_option( Test_Language_Runtime::OPTION ) );
	}

	public function test_languages_collection_enriches_many_languages_in_linear_work(): void {
		$codes = array( 'aa', 'ab', 'ac', 'ad', 'ae', 'af', 'ag', 'ah', 'ai', 'aj', 'ak', 'al' );
		foreach ( $codes as $position => $code ) {
			$this->languages->commands->add( self::language( $code, position: $position + 2, flag: 'de' ) );
		}
		$home_calls = 0;
		$response   = $this->with_filter(
			'home_url',
			static function ( string $url ) use ( &$home_calls ): string {
				++$home_calls;
				return $url;
			},
			fn(): WP_REST_Response => $this->rest_json( 'GET', '/pwmlang/v1/languages', array(), false ),
			PHP_INT_MAX
		);

		self::assertSame( 200, $response->get_status() );
		self::assertCount( count( $codes ) + 2, $response->get_data() );
		self::assertLessThanOrEqual( count( $codes ) + 2, $home_calls );
	}

	public function test_editor_translation_context_reports_explicit_group_membership(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->post->create( array_combine( array( 'post_status', 'post_title' ), array( 'draft', 'Grouped editor source' ) ) );
		$this->set_post_language( $source, 'de' );

		$created = $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) );
		self::assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$target = (int) $created->get_data()['id'];
		$route  = '/pwmlang/v1/translations/post/' . $target;

		$editor_data = $this->rest_json( 'GET', $route, array( 'context' => 'edit' ) )->get_data();
		self::assertTrue( $editor_data['grouped'] );
		self::assertSame( array( 'de', 'en' ), wp_list_pluck( $editor_data['members'], 'language' ) );

		$unlink = $this->rest_json( 'DELETE', $route . '/link' );
		self::assertSame( 200, $unlink->get_status() );
		self::assertIsObject( $unlink->get_data()['translations'] );
		self::assertSame( array(), get_object_vars( $unlink->get_data()['translations'] ) );

		$ungrouped = $this->rest_json( 'GET', $route, array( 'context' => 'edit' ) )->get_data();
		self::assertFalse( $ungrouped['grouped'] );
		self::assertSame( array( $target ), wp_list_pluck( $ungrouped['translations'], 'id' ) );

		$public_state = $this->rest_json( 'GET', $route, array(), false )->get_data();
		self::assertNull( $public_state['grouped'] );
		self::assertSame( array(), $public_state['members'] );
	}

	public function test_enabled_core_post_resources_expose_exact_language_and_visibility_safe_translations(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->set_post_language( $post, 'de' );
		$data = $this->rest_json( 'GET', '/wp/v2/posts/' . $post, array(), false )->get_data();

		self::assertSame( 'de', $data['language'] );
		self::assertSame( array(), $data['translations'] );
	}

	public function test_large_core_collections_prime_post_and_term_resources_in_bounded_queries(): void {
		global $wpdb;

		$item_count = 30;
		$post_ids   = array();
		$term_ids   = array();
		foreach ( range( 1, $item_count ) as $index ) {
			$post_id    = self::factory()->post->create( array_combine( array( 'post_status', 'post_title' ), array( 'publish', 'REST primed post ' . $index ) ) );
			$post_ids[] = $post_id;
			$this->seed_post_group( array( 'de' => $post_id ) );

			$term_id    = self::factory()->term->create( array_combine( array( 'taxonomy', 'name' ), array( 'category', 'REST primed term ' . $index ) ) );
			$term_ids[] = $term_id;
			$this->seed_term_group( 'category', array( 'de' => $term_id ) );
		}
		( new Cache_Versions() )->bump( 'posts' );
		( new Cache_Versions() )->bump( 'terms' );
		wp_set_current_user( 0 );

		$post_table = $wpdb->posts;
		$checks     = array(
			array( '/wp/v2/posts', $post_ids, 'pwmlang_post_translations', 0, static fn( string $q ): bool => str_contains( $q, 'SELECT language FROM' ) && str_contains( $q, $post_table ), 'Selected post language columns must be reused without per-object SQL.' ),
			array( '/wp/v2/categories', $term_ids, 'pwmlang_term_translations', 1, static fn( string $q ): bool => 1 === preg_match( '/SELECT\s+`?term_id`?,\s*language\s+FROM/i', $q ), 'Term languages must be fetched once for the complete collection.' ),
		);
		foreach ( $checks as $check ) {
			$params   = array_combine( array( 'include', 'language', 'per_page', '_fields' ), array( $check[1], 'de', $item_count, 'id,language,translations' ) );
			$measured = $this->count_queries( fn(): WP_REST_Response => $this->rest_json( 'GET', $check[0], $params, false ) );
			$response = $measured['result'];
			$sql      = $measured['queries'];
			self::assertSame( 200, $response->get_status() );
			self::assertCount( $item_count, $response->get_data() );
			self::assertLessThanOrEqual( 20, $measured['count'], $check[0] . ' exceeded total query budget.' );
			self::assertCount( 1, array_filter( $sql, static fn( string $q ): bool => str_contains( $q, $check[2] ) ), $check[2] . ' must be fetched once.' );
			self::assertCount( $check[3], array_filter( $sql, $check[4] ), $check[5] );
			foreach ( $response->get_data() as $resource ) {
				self::assertSame( 'de', $resource['language'] );
				self::assertSame( array( $resource['id'] ), wp_list_pluck( $resource['translations'], 'id' ) );
			}
		}
	}

	public function test_php_language_contract_has_complete_properties_and_inactive_languages_are_privileged(): void {
		$this->seed_languages( array( self::language( 'de', position: 1 ), self::language( 'en', position: 2, active: false ) ), 'de', array( 'post' => 'linked' ), array( 'category' => 'linked' ) );
		wp_set_current_user( 0 );

		$languages = pwmlang_get_languages( false );
		self::assertSame( array( 'de' ), array_keys( $languages ) );
		self::assertSame( array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag', 'flag_url', 'home_url', 'default' ), array_keys( $languages['de'] ) );
		self::assertSame( 'de', pwmlang_get_current_language() );
		self::assertSame( 'de', pwmlang_get_default_language() );
		self::assertNotSame( '', pwmlang_get_language_home_url( 'de' ) );
		self::assertSame( array( 'de' ), wp_list_pluck( $this->rest_json( 'GET', '/pwmlang/v1/languages', array( 'active' => false ), false )->get_data(), 'code' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertSame( array( 'de', 'en' ), array_keys( pwmlang_get_languages( false ) ) );
	}

	public function test_public_post_map_prefetches_one_group_without_per_sibling_language_queries(): void {
		global $wpdb;

		$ids = array_combine( array( 'de', 'en' ), array( self::factory()->post->create( array( 'post_status' => 'publish' ) ), self::factory()->post->create( array( 'post_status' => 'publish' ) ) ) );
		$this->seed_post_group( $ids );
		wp_set_current_user( 0 );

		$measured = $this->count_queries( static fn(): array => pwmlang_get_post_translations( $ids['de'] ) );
		$queries  = array_filter( $measured['queries'], static fn( string $q ): bool => str_contains( $q, 'pwmlang_post_translations' ) || str_contains( $q, 'language FROM `' . $wpdb->posts . '`' ) );

		self::assertSame( $ids, $measured['result'] );
		self::assertLessThanOrEqual( 2, count( $queries ) );
		self::assertCount( 1, array_filter( $queries, static fn( string $q ): bool => str_contains( $q, 'pwmlang_post_translations' ) ) );
		self::assertCount( 1, array_filter( $queries, static fn( string $q ): bool => str_contains( $q, 'language FROM `' . $wpdb->posts . '`' ) ) );
	}

	public function test_supported_type_registration_filters_have_the_frozen_arguments(): void {
		foreach (
			array(
				array( 'pwmlang_supported_post_types', 'page', Type_Registry::class ),
				array( 'pwmlang_supported_taxonomies', 'category', Taxonomy_Registry::class ),
			) as $case
		) {
			$calls = array();
			$this->with_filter(
				$case[0],
				static function ( array $items, bool $for_settings ) use ( &$calls, $case ): array {
					$calls[] = $for_settings;
					$items[] = $case[1];
					return $items;
				},
				static function () use ( $case ): void {
					$registry = new $case[2]();
					self::assertContains( $case[1], $registry->registration_opt_ins() );
					self::assertTrue( $registry->can_enable( $case[1] ) );
				},
				10,
				2
			);
			self::assertSame( array( false, true ), $calls );
		}
	}

	public function test_term_rest_boundaries_edit_context_rejection_and_occupied_slot_conflict(): void {
		$ids = array_combine( array( 'de', 'en' ), array( self::factory()->term->create( array( 'taxonomy' => 'category' ) ), self::factory()->term->create( array( 'taxonomy' => 'category' ) ) ) );
		$this->seed_term_group( 'category', $ids );

		$lookup = $this->rest_json( 'GET', '/pwmlang/v1/translations/term/' . $ids['de'], array( 'taxonomy' => 'category' ), false );
		self::assertSame( 200, $lookup->get_status() );
		self::assertSame( $ids['de'], $lookup->get_data()['id'] );
		self::assertSame( $ids, array_column( $lookup->get_data()['translations'], 'id', 'language' ) );
		self::assertSame( $ids, pwmlang_get_term_translations( $ids['de'], 'category' ) );

		$bad_ctx = $this->rest_json( 'GET', '/pwmlang/v1/translations/term/' . $ids['de'], array_combine( array( 'taxonomy', 'context' ), array( 'category', 'edit' ) ), false );
		self::assertSame( 400, $bad_ctx->get_status() );
		self::assertSame( 'rest_invalid_param', $bad_ctx->get_data()['code'] );

		$second = self::factory()->term->create( array_combine( array( 'taxonomy', 'name' ), array( 'category', 'Slot 2' ) ) );
		$this->set_term_language( $second, 'category', 'en' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$conflict = $this->rest_json( 'POST', '/pwmlang/v1/translations/term/' . $ids['de'] . '/link', array_combine( array( 'taxonomy', 'target_id', 'language' ), array( 'category', $second, 'en' ) ) );
		self::assertSame( 409, $conflict->get_status() );
		self::assertSame( 'pwmlang_translation_exists', $conflict->get_data()['code'] );
	}

	public function test_public_helpers_cover_mutation_scopes_urls_hreflang_canonical_and_comments(): void {
		global $wpdb, $post;

		$german  = self::factory()->post->create_and_get( array_combine( array( 'post_status', 'post_name' ), array( 'publish', 'de-helper' ) ) );
		$english = self::factory()->post->create_and_get( array_combine( array( 'post_status', 'post_name' ), array( 'publish', 'en-helper' ) ) );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $german->ID, $english->ID ) ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $german->ID ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		self::assertSame( 'de', pwmlang_get_comment_language( $comment ) );
		$before = pwmlang_get_current_language();
		self::assertSame( 'en', pwmlang_with_language( 'en', static fn(): string => pwmlang_get_current_language() ) );
		self::assertSame( $before, pwmlang_get_current_language() );
		self::assertNull( pwmlang_with_language( 'zz', static fn(): string => 'not-run' ) );

		foreach (
			array(
				static fn() => pwmlang_with_language( 'en', static fn() => throw new RuntimeException( 'language scope failure' ) ),
				static fn() => pwmlang_with_all_languages( static fn() => throw new RuntimeException( 'all-language scope failure' ) ),
			) as $failing_scope
		) {
			try {
				$failing_scope();
				self::fail( 'Expected scope exception.' );
			} catch ( RuntimeException $error ) {
				self::assertStringContainsString( 'scope failure', $error->getMessage() );
			}
			self::assertSame( $before, pwmlang_get_current_language() );
		}

		$de_url = pwmlang_get_exact_post_url( $german->ID );
		$en_url = pwmlang_get_exact_post_url( $english->ID );
		self::assertStringContainsString( '/de/', $de_url );
		self::assertStringContainsString( '/en/', $en_url );
		self::assertSame( array_combine( array( 'de-DE', 'en-US' ), array( $de_url, $en_url ) ), pwmlang_get_hreflang_entries( $german->ID ) );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Setting global post for canonical URL lookup.
		$post = $german;
		$this->go_to( $de_url );
		self::assertStringEndsWith( '?canonical=filtered', $this->with_filter( 'pwmlang_canonical_url', static fn( string $url ): string => $url . '?canonical=filtered', static fn(): string => pwmlang_get_canonical_url() ) );

		$invalid = pwmlang_set_post_language( $german->ID, 'zz' );
		self::assertWPError( $invalid );
		self::assertSame( 'pwmlang_invalid_language', $invalid->get_error_code() );
	}

	public function test_rest_post_create_link_unlink_settings_context_jobs_and_term_resource_successes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->post->create( array_combine( array( 'post_status', 'post_title', 'post_content' ), array( 'draft', 'Copied title', '<!-- wp:paragraph --><p>Copied body</p><!-- /wp:paragraph -->' ) ) );
		$this->set_post_language( $source, 'de' );

		$created = $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) );
		self::assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$target = (int) $created->get_data()['id'];
		self::assertSame( 'Copied title', get_post( $target )->post_title );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );

		self::assertSame( 200, $this->rest_json( 'DELETE', '/pwmlang/v1/translations/post/' . $target . '/link' )->get_status() );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		self::assertSame( 200, $this->rest_json( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link', array_combine( array( 'target_id', 'language' ), array( $target, 'en' ) ) )->get_status() );
		self::assertSame( $target, pwmlang_get_post_translation( $source, 'en' ) );
		self::assertSame( 'en', $this->rest_json( 'POST', '/pwmlang/v1/context', array( 'language' => 'en' ) )->get_data()['language'] );

		$settings = $this->rest_json( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'codes' ), array( 'reorder_languages', array( 'en', 'de' ) ) ) );
		self::assertSame( 200, $settings->get_status(), wp_json_encode( $settings->get_data() ) );
		self::assertSame( 'de', $settings->get_data()['default_language'] );
		self::assertSame( 200, $this->rest_json( 'GET', '/pwmlang/v1/jobs', array(), false )->get_status() );

		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		self::assertTrue( pwmlang_set_term_language( $term, 'category', 'en' ) );
		$resource = $this->rest_json( 'GET', '/wp/v2/categories/' . $term, array(), false );
		self::assertSame( 200, $resource->get_status() );
		self::assertSame( 'en', $resource->get_data()['language'] );
		self::assertSame( array( $term ), wp_list_pluck( $resource->get_data()['translations'], 'id' ) );
		self::assertStringContainsString( '/en/', pwmlang_get_exact_term_url( $term, 'category' ) );

		$term_created = $this->rest_json( 'POST', '/pwmlang/v1/translations/terms/' . $term . '/create', array_combine( array( 'language', 'taxonomy' ), array( 'de', 'category' ) ) );
		self::assertSame( 201, $term_created->get_status(), wp_json_encode( $term_created->get_data() ) );
		self::assertSame( 'de', pwmlang_get_term_language( (int) $term_created->get_data()['id'] ) );
		self::assertStringContainsString( '/de/', pwmlang_get_exact_term_url( (int) $term_created->get_data()['id'], 'category' ) );
	}

	/** @return array<string, mixed> */
	private function schema_for( string $route, string $method ): array {
		foreach ( $this->ensure_rest_server()->get_routes()[ $route ] as $ep ) {
			if ( is_array( $ep ) && ! empty( $ep['methods'][ $method ] ) ) {
				return call_user_func( $ep['schema'] );
			}
		}
		self::fail( 'Schema not found for ' . $route . ' ' . $method );
	}
}
