<?php
/**
 * REST contract integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\REST\Object_Language_Controller;
use PressWOW\MultiLanguage\REST\Post_Translations_Controller;
use PressWOW\MultiLanguage\REST\Term_Translations_Controller;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

/**
 * Locks route schemas, resource fields, and public response shapes.
 */
final class Rest_Contracts_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private string $old_permalink_structure;

	private ?string $old_request_uri = null;

	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		$this->old_request_uri         = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
		$_SERVER['REQUEST_URI']        = '/';
		$this->old_permalink_structure = (string) get_option( 'permalink_structure', '' );
		update_option( 'permalink_structure', '/%postname%/' );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language_data( 'de', 0 ) );
		$this->languages->add( $this->language_data( 'en', 1 ) );
		$this->languages->set_default( 'de' );
		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		$settings['taxonomy_modes']  = array( 'category' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_URI'] = '/';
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

	public function test_every_frozen_route_is_registered_with_methods_args_and_permission_callbacks(): void {
		$routes = rest_get_server()->get_routes();
		foreach (
			array(
				'/pwmlang/v1/languages',
				'/pwmlang/v1/context',
				'/pwmlang/v1/translations/post/(?P<id>[0-9]+)',
				'/pwmlang/v1/translations/post/(?P<id>[0-9]+)/candidates',
				'/pwmlang/v1/translations/term/(?P<id>[0-9]+)',
				'/pwmlang/v1/translations/posts/(?P<id>[0-9]+)/create',
				'/pwmlang/v1/translations/terms/(?P<id>[0-9]+)/create',
				'/pwmlang/v1/translations/post/(?P<id>[0-9]+)/link',
				'/pwmlang/v1/translations/term/(?P<id>[0-9]+)/link',
				'/pwmlang/v1/objects/post/(?P<id>[0-9]+)/language',
				'/pwmlang/v1/objects/term/(?P<id>[0-9]+)/language',
				'/pwmlang/v1/settings',
				'/pwmlang/v1/fields',
				'/pwmlang/v1/jobs',
				'/pwmlang/v1/jobs/(?P<id>[A-Za-z0-9_-]+)/run',
				'/pwmlang/v1/jobs/(?P<id>[A-Za-z0-9_-]+)/retry',
			) as $route
		) {
			self::assertArrayHasKey( $route, $routes, $route );
			foreach ( $routes[ $route ] as $endpoint ) {
				if ( ! is_array( $endpoint ) || ! isset( $endpoint['methods'] ) ) {
					continue;
				}
				self::assertIsCallable( $endpoint['permission_callback'] );
				self::assertIsArray( $endpoint['args'] ?? array() );
				self::assertIsCallable( $endpoint['schema'] ?? null );
			}
		}
	}

	public function test_settings_rest_accepts_explicit_content_modes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'action'      => 'set_post_type_mode',
				'object_type' => 'page',
				'mode'        => 'integrated',
			)
		);

		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'integrated', $response->get_data()['post_type_modes']['page'] );
		self::assertArrayNotHasKey( 'enabled_post_types', get_option( Test_Language_Runtime::OPTION ) );
	}

	public function test_translation_routes_are_owned_by_focused_controllers(): void {
		$routes = rest_get_server()->get_routes();
		$owners = array(
			'/pwmlang/v1/translations/post/(?P<id>[0-9]+)' => array( 'GET' => Post_Translations_Controller::class ),
			'/pwmlang/v1/translations/post/(?P<id>[0-9]+)/candidates' => array( 'GET' => Post_Translations_Controller::class ),
			'/pwmlang/v1/translations/posts/(?P<id>[0-9]+)/create' => array( 'POST' => Post_Translations_Controller::class ),
			'/pwmlang/v1/translations/post/(?P<id>[0-9]+)/link' => array(
				'POST'   => Post_Translations_Controller::class,
				'DELETE' => Post_Translations_Controller::class,
			),
			'/pwmlang/v1/translations/term/(?P<id>[0-9]+)' => array( 'GET' => Term_Translations_Controller::class ),
			'/pwmlang/v1/translations/terms/(?P<id>[0-9]+)/create' => array( 'POST' => Term_Translations_Controller::class ),
			'/pwmlang/v1/translations/term/(?P<id>[0-9]+)/link' => array(
				'POST'   => Term_Translations_Controller::class,
				'DELETE' => Term_Translations_Controller::class,
			),
			'/pwmlang/v1/objects/post/(?P<id>[0-9]+)/language' => array( 'POST' => Object_Language_Controller::class ),
			'/pwmlang/v1/objects/term/(?P<id>[0-9]+)/language' => array( 'POST' => Object_Language_Controller::class ),
		);

		foreach ( $owners as $route => $methods ) {
			foreach ( $methods as $method => $owner ) {
				$callback = $this->callback_for( $routes[ $route ], $method );
				self::assertIsArray( $callback, $route . ' ' . $method );
				self::assertInstanceOf( $owner, $callback[0], $route . ' ' . $method );
			}
		}
	}

	public function test_every_response_schema_is_closed_and_fully_typed(): void {
		$routes = rest_get_server()->get_routes();
		foreach ( $routes as $route => $endpoints ) {
			if ( ! str_starts_with( $route, '/pwmlang/v1/' ) ) {
				continue;
			}
			foreach ( $endpoints as $endpoint ) {
				if ( ! is_array( $endpoint ) || ! isset( $endpoint['schema'] ) || ! is_callable( $endpoint['schema'] ) ) {
					continue;
				}
				$schema = call_user_func( $endpoint['schema'] );
				self::assertIsArray( $schema, $route );
				self::assertArrayHasKey( 'additionalProperties', $schema, $route );
				self::assertFalse( $schema['additionalProperties'], $route );
				self::assertArrayHasKey( 'required', $schema, $route );
			}
		}

		$translations = $this->schema_for( '/pwmlang/v1/translations/post/(?P<id>[0-9]+)', 'GET' );
		$entry        = $translations['properties']['translations']['items'];
		self::assertContains( 'grouped', $translations['required'] );
		self::assertContains( 'members', $translations['required'] );
		self::assertSame( array( 'boolean', 'null' ), $translations['properties']['grouped']['type'] );
		self::assertSame( 'array', $translations['properties']['members']['type'] );
		$member = $translations['properties']['members']['items'];
		self::assertSame( array( 'language', 'state' ), $member['required'] );
		self::assertSame(
			array( 'active_editable', 'active_viewable', 'occupied_hidden', 'trashed', 'stale_missing_object' ),
			$member['properties']['state']['enum']
		);
		self::assertFalse( $member['additionalProperties'] );
		self::assertSame( array( 'language', 'id', 'url', 'editable', 'edit_url' ), $entry['required'] );
		self::assertFalse( $entry['additionalProperties'] );

		$candidates = $this->schema_for( '/pwmlang/v1/translations/post/(?P<id>[0-9]+)/candidates', 'GET' );
		self::assertSame( 'array', $candidates['type'] );
		self::assertSame(
			array( 'id', 'title', 'language', 'language_name', 'flag_url', 'in_other_group' ),
			$candidates['items']['required']
		);
		self::assertFalse( $candidates['items']['additionalProperties'] );

		$settings = $this->schema_for( '/pwmlang/v1/settings', 'GET' );
		$language = $settings['properties']['languages']['items'];
		self::assertFalse( $language['additionalProperties'] );
		self::assertSame(
			array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' ),
			$language['required']
		);

		$jobs = $this->schema_for( '/pwmlang/v1/jobs', 'GET' );
		self::assertContains( 'pending', $jobs['properties']['status']['enum'] );
		self::assertSame( 0, $jobs['properties']['processed']['minimum'] );
		self::assertSame( 1, $jobs['properties']['failed_ids']['items']['minimum'] );
	}

	public function test_languages_context_and_fields_have_stable_complete_shapes(): void {
		$languages = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/languages' ) );
		self::assertSame( 200, $languages->get_status() );
		self::assertSame(
			array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag', 'flag_url', 'home_url', 'default', 'writable' ),
			array_keys( $languages->get_data()[0] )
		);

		$context = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/context' ) );
		self::assertSame( array( 'language', 'default_language', 'all_languages', 'source' ), array_keys( $context->get_data() ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$fields_request = new WP_REST_Request( 'GET', '/pwmlang/v1/fields' );
		$fields_request->set_query_params(
			array(
				'kind' => 'post',
				'type' => 'post',
			)
		);
		$fields = rest_do_request( $fields_request );
		self::assertSame( 200, $fields->get_status() );
		self::assertSame( array( 'key', 'label', 'copy', 'link', 'object_kind' ), array_keys( $fields->get_data()[0] ) );

		$options_request = new WP_REST_Request( 'GET', '/pwmlang/v1/fields' );
		$options_request->set_query_params( array( 'kind' => 'option' ) );
		$options = rest_do_request( $options_request );
		self::assertSame( 200, $options->get_status() );
		self::assertSame( array( 'key', 'option', 'path', 'type', 'object_kind' ), array_keys( $options->get_data()[0] ) );
	}

	public function test_languages_collection_enriches_many_languages_in_linear_work(): void {
		$codes = array( 'aa', 'ab', 'ac', 'ad', 'ae', 'af', 'ag', 'ah', 'ai', 'aj', 'ak', 'al' );
		foreach ( $codes as $position => $code ) {
			$data         = $this->language_data( $code, $position + 2 );
			$data['flag'] = 'de';
			$this->languages->add( $data );
		}
		$home_calls = 0;
		$count_home = static function ( string $url ) use ( &$home_calls ): string {
			++$home_calls;

			return $url;
		};
		add_filter( 'home_url', $count_home, PHP_INT_MAX );
		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/languages' ) );
		} finally {
			remove_filter( 'home_url', $count_home, PHP_INT_MAX );
		}

		self::assertSame( 200, $response->get_status() );
		self::assertCount( count( $codes ) + 2, $response->get_data() );
		self::assertLessThanOrEqual( count( $codes ) + 2, $home_calls );
	}

	public function test_editor_translation_context_reports_explicit_group_membership(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$nonce  = wp_create_nonce( 'wp_rest' );
		$source = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Grouped editor source',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$create = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create' );
		$create->set_header( 'X-WP-Nonce', $nonce );
		$create->set_body_params( array( 'language' => 'en' ) );
		$created = rest_do_request( $create );
		self::assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$target = (int) $created->get_data()['id'];

		$editor_state = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $target );
		$editor_state->set_header( 'X-WP-Nonce', $nonce );
		$editor_state->set_query_params( array( 'context' => 'edit' ) );
		self::assertTrue( rest_do_request( $editor_state )->get_data()['grouped'] );
		self::assertSame( array( 'de', 'en' ), wp_list_pluck( rest_do_request( $editor_state )->get_data()['members'], 'language' ) );

		$unlink = new WP_REST_Request( 'DELETE', '/pwmlang/v1/translations/post/' . $target . '/link' );
		$unlink->set_header( 'X-WP-Nonce', $nonce );
		$unlink_response = rest_do_request( $unlink );
		self::assertSame( 200, $unlink_response->get_status() );
		self::assertIsObject( $unlink_response->get_data()['translations'] );
		self::assertSame( array(), get_object_vars( $unlink_response->get_data()['translations'] ) );
		$ungrouped = rest_do_request( $editor_state )->get_data();
		self::assertFalse( $ungrouped['grouped'] );
		self::assertSame( array( $target ), wp_list_pluck( $ungrouped['translations'], 'id' ) );

		$public_state = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $target ) );
		self::assertNull( $public_state->get_data()['grouped'] );
		self::assertSame( array(), $public_state->get_data()['members'] );
	}

	public function test_enabled_core_post_resources_expose_exact_language_and_visibility_safe_translations(): void {
		global $wpdb;

		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post ) );
		$data = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) )->get_data();

		self::assertSame( 'de', $data['language'] );
		self::assertSame( array(), $data['translations'] );
	}

	public function test_large_core_collections_prime_post_and_term_resources_in_bounded_queries(): void {
		global $wpdb;

		$post_ids = array();
		$term_ids = array();
		foreach ( range( 1, 100 ) as $index ) {
			$post_id = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'REST primed post ' . $index,
				)
			);
			$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => wp_generate_uuid4(),
					'post_id'    => $post_id,
					'language'   => 'de',
					'created_at' => current_time( 'mysql', true ),
				)
			);
			$post_ids[] = $post_id;

			$term_id = self::factory()->term->create(
				array(
					'taxonomy' => 'category',
					'name'     => 'REST primed term ' . $index,
				)
			);
			$term    = get_term( $term_id, 'category' );
			self::assertInstanceOf( WP_Term::class, $term );
			$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term_id ) );
			$wpdb->update(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id' => wp_generate_uuid4(),
					'language' => 'de',
				),
				array( 'term_taxonomy_id' => $term->term_taxonomy_id )
			);
			$term_ids[] = $term_id;
		}
		( new Cache_Versions() )->bump( 'posts' );
		( new Cache_Versions() )->bump( 'terms' );
		wp_set_current_user( 0 );

		$post_request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$post_request->set_query_params(
			array(
				'include'  => $post_ids,
				'language' => 'de',
				'per_page' => 100,
				'_fields'  => 'id,language,translations',
			)
		);
		$post_sql      = array();
		$post_table    = $wpdb->posts;
		$query_watcher = static function ( string $query ) use ( &$post_sql ): string {
			$post_sql[] = $query;

			return $query;
		};
		add_filter( 'query', $query_watcher );
		$before        = $wpdb->num_queries;
		$post_response = rest_do_request( $post_request );
		$post_queries  = $wpdb->num_queries - $before;
		remove_filter( 'query', $query_watcher );

		self::assertSame( 200, $post_response->get_status() );
		self::assertCount( 100, $post_response->get_data() );
		self::assertLessThanOrEqual( 20, $post_queries, 'Core post REST resource fields exceeded their total query budget.' );
		self::assertCount(
			1,
			array_filter( $post_sql, static fn( string $query ): bool => str_contains( $query, 'pwmlang_post_translations' ) ),
			'Post memberships must be fetched once for the complete collection.'
		);
		self::assertCount(
			0,
			array_filter(
				$post_sql,
				static fn( string $query ): bool => str_contains( $query, 'SELECT language FROM' )
				&& str_contains( $query, $post_table )
			),
			'Selected post language columns must be reused without per-object SQL.'
		);
		foreach ( $post_response->get_data() as $resource ) {
			self::assertSame( 'de', $resource['language'] );
			self::assertSame( array( $resource['id'] ), wp_list_pluck( $resource['translations'], 'id' ) );
		}

		$term_request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
		$term_request->set_query_params(
			array(
				'include'  => $term_ids,
				'language' => 'de',
				'per_page' => 100,
				'_fields'  => 'id,language,translations',
			)
		);
		$term_sql      = array();
		$query_watcher = static function ( string $query ) use ( &$term_sql ): string {
			$term_sql[] = $query;

			return $query;
		};
		add_filter( 'query', $query_watcher );
		$before        = $wpdb->num_queries;
		$term_response = rest_do_request( $term_request );
		$term_queries  = $wpdb->num_queries - $before;
		remove_filter( 'query', $query_watcher );

		self::assertSame( 200, $term_response->get_status() );
		self::assertCount( 100, $term_response->get_data() );
		self::assertLessThanOrEqual( 20, $term_queries, 'Core term REST resource fields exceeded their total query budget.' );
		self::assertCount(
			1,
			array_filter( $term_sql, static fn( string $query ): bool => str_contains( $query, 'pwmlang_term_translations' ) ),
			'Term memberships must be fetched once for the complete collection.'
		);
		self::assertCount(
			1,
			array_filter( $term_sql, static fn( string $query ): bool => str_contains( $query, 'SELECT term_id, language FROM' ) ),
			'Term languages must be fetched once for the complete collection.'
		);
		foreach ( $term_response->get_data() as $resource ) {
			self::assertSame( 'de', $resource['language'] );
			self::assertSame( array( $resource['id'] ), wp_list_pluck( $resource['translations'], 'id' ) );
		}
	}

	public function test_php_language_contract_has_complete_properties_and_inactive_languages_are_privileged(): void {
		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['en']['active'] = false;
		$settings['default_language']          = 'de';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		wp_set_current_user( 0 );

		$languages = pwmlang_get_languages( false );
		self::assertSame( array( 'de' ), array_keys( $languages ) );
		self::assertSame(
			array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag', 'flag_url', 'home_url', 'default' ),
			array_keys( $languages['de'] )
		);
		self::assertSame( 'de', pwmlang_get_current_language() );
		self::assertSame( 'de', pwmlang_get_default_language() );
		self::assertNotSame( '', pwmlang_get_language_home_url( 'de' ) );

		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/languages' );
		$request->set_query_params( array( 'active' => false ) );
		self::assertSame( array( 'de' ), wp_list_pluck( rest_do_request( $request )->get_data(), 'code' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertSame( array( 'de', 'en' ), array_keys( pwmlang_get_languages( false ) ) );
	}

	public function test_public_post_map_prefetches_one_group_without_per_sibling_language_queries(): void {
		global $wpdb;

		$group = wp_generate_uuid4();
		$ids   = array();
		foreach ( array( 'de', 'en' ) as $language ) {
			$id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group,
					'post_id'    => $id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
			$ids[ $language ] = $id;
		}
		wp_set_current_user( 0 );
		$queries = array();
		$watcher = static function ( string $query ) use ( &$queries, $wpdb ): string {
			if ( str_contains( $query, 'pwmlang_post_translations' ) || str_contains( $query, 'language FROM `' . $wpdb->posts . '`' ) ) {
				$queries[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $watcher );
		try {
			self::assertSame( $ids, pwmlang_get_post_translations( $ids['de'] ) );
		} finally {
			remove_filter( 'query', $watcher );
		}

		self::assertLessThanOrEqual( 2, count( $queries ) );
		self::assertSame(
			1,
			count( array_filter( $queries, static fn( string $query ): bool => str_contains( $query, 'pwmlang_post_translations' ) ) ),
			'One bounded query must load the complete translation group.'
		);
		self::assertSame(
			1,
			count( array_filter( $queries, static fn( string $query ): bool => str_contains( $query, 'language FROM `' . $wpdb->posts . '`' ) ) ),
			'Only the selected post language may be read directly; sibling languages come from the group query.'
		);
	}

	public function test_supported_type_registration_filters_have_the_frozen_arguments(): void {
		$post_calls  = array();
		$term_calls  = array();
		$post_filter = static function ( array $types, bool $for_settings ) use ( &$post_calls ): array {
			$post_calls[] = $for_settings;
			$types[]      = 'page';
			return $types;
		};
		$term_filter = static function ( array $taxonomies, bool $for_settings ) use ( &$term_calls ): array {
			$term_calls[] = $for_settings;
			$taxonomies[] = 'category';
			return $taxonomies;
		};
		add_filter( 'pwmlang_supported_post_types', $post_filter, 10, 2 );
		add_filter( 'pwmlang_supported_taxonomies', $term_filter, 10, 2 );
		try {
			self::assertContains( 'page', ( new Type_Registry() )->registration_opt_ins() );
			self::assertContains( 'category', ( new Taxonomy_Registry() )->registration_opt_ins() );
			self::assertTrue( ( new Type_Registry() )->can_enable( 'page' ) );
			self::assertTrue( ( new Taxonomy_Registry() )->can_enable( 'category' ) );
		} finally {
			remove_filter( 'pwmlang_supported_post_types', $post_filter, 10 );
			remove_filter( 'pwmlang_supported_taxonomies', $term_filter, 10 );
		}
		self::assertSame( array( false, true ), $post_calls );
		self::assertSame( array( false, true ), $term_calls );
	}

	public function test_term_rest_boundaries_accept_and_return_term_ids_not_taxonomy_row_ids(): void {
		global $wpdb;

		$group = wp_generate_uuid4();
		$ids   = array();
		foreach ( array( 'de', 'en' ) as $language ) {
			$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
			$row  = get_term( $term, 'category' );
			self::assertInstanceOf( WP_Term::class, $row );
			$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term ) );
			$wpdb->update(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id' => $group,
					'language' => $language,
				),
				array( 'term_taxonomy_id' => $row->term_taxonomy_id )
			);
			$ids[ $language ] = $term;
		}
		( new Cache_Versions() )->bump( 'terms' );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/term/' . $ids['de'] );
		$request->set_query_params( array( 'taxonomy' => 'category' ) );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( $ids['de'], $response->get_data()['id'] );
		self::assertSame( $ids, array_column( $response->get_data()['translations'], 'id', 'language' ) );
		self::assertSame( $ids, pwmlang_get_term_translations( $ids['de'], 'category' ) );
	}

	public function test_term_translation_lookup_rejects_post_only_edit_context(): void {
		$term    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/term/' . $term );
		$request->set_query_params(
			array(
				'taxonomy' => 'category',
				'context'  => 'edit',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_public_helpers_cover_mutation_scopes_urls_hreflang_canonical_and_comments(): void {
		global $wpdb, $post;

		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$german  = self::factory()->post->create_and_get(
			array(
				'post_status' => 'publish',
				'post_name'   => 'de-helper',
			)
		);
		$english = self::factory()->post->create_and_get(
			array(
				'post_status' => 'publish',
				'post_name'   => 'en-helper',
			)
		);
		$group   = wp_generate_uuid4();
		foreach ( array(
			'de' => $german->ID,
			'en' => $english->ID,
		) as $language => $post_id ) {
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}
		clean_post_cache( $german->ID );
		clean_post_cache( $english->ID );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $german->ID ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment ) );
		wp_set_current_user( $admin );

		self::assertSame( 'de', pwmlang_get_comment_language( $comment ) );
		$before = pwmlang_get_current_language();
		self::assertSame( 'en', pwmlang_with_language( 'en', static fn(): string => pwmlang_get_current_language() ) );
		self::assertSame( $before, pwmlang_get_current_language() );
		self::assertNull( pwmlang_with_language( 'zz', static fn(): string => 'not-run' ) );
		try {
			pwmlang_with_language(
				'en',
				static function (): void {
					throw new RuntimeException( 'language scope failure' );
				}
			);
		} catch ( RuntimeException ) {
			// Expected: the restoration assertion below is the contract.
		}
		self::assertSame( $before, pwmlang_get_current_language() );
		try {
			pwmlang_with_all_languages(
				static function (): void {
					throw new RuntimeException( 'all-language scope failure' );
				}
			);
		} catch ( RuntimeException ) {
			// Expected: the restoration assertion below is the contract.
		}
		self::assertSame( $before, pwmlang_get_current_language() );
		self::assertStringContainsString( '/de/', pwmlang_get_exact_post_url( $german->ID ) );
		self::assertStringContainsString( '/en/', pwmlang_get_exact_post_url( $english->ID ) );
		self::assertSame(
			array(
				'de-DE' => pwmlang_get_exact_post_url( $german->ID ),
				'en-EN' => pwmlang_get_exact_post_url( $english->ID ),
			),
			pwmlang_get_hreflang_entries( $german->ID )
		);

		$post = $german;
		$this->go_to( pwmlang_get_exact_post_url( $german->ID ) );
		$filter = static fn( string $url ): string => $url . '?canonical=filtered';
		add_filter( 'pwmlang_canonical_url', $filter );
		try {
			self::assertStringEndsWith( '?canonical=filtered', pwmlang_get_canonical_url() );
		} finally {
			remove_filter( 'pwmlang_canonical_url', $filter );
		}

		$invalid = pwmlang_set_post_language( $german->ID, 'zz' );
		self::assertWPError( $invalid );
		self::assertSame( 'pwmlang_invalid_language', $invalid->get_error_code() );
	}

	public function test_rest_post_create_link_unlink_settings_context_jobs_and_term_resource_successes(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$nonce  = wp_create_nonce( 'wp_rest' );
		$source = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Copied title',
				'post_content' => '<!-- wp:paragraph --><p>Copied body</p><!-- /wp:paragraph -->',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$create = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create' );
		$create->set_header( 'X-WP-Nonce', $nonce );
		$create->set_body_params( array( 'language' => 'en' ) );
		$created = rest_do_request( $create );
		self::assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$target = (int) $created->get_data()['id'];
		self::assertSame( 'Copied title', get_post( $target )->post_title );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );

		$unlink = new WP_REST_Request( 'DELETE', '/pwmlang/v1/translations/post/' . $target . '/link' );
		$unlink->set_header( 'X-WP-Nonce', $nonce );
		self::assertSame( 200, rest_do_request( $unlink )->get_status() );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );

		$link = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$link->set_header( 'X-WP-Nonce', $nonce );
		$link->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'en',
			)
		);
		self::assertSame( 200, rest_do_request( $link )->get_status() );
		self::assertSame( $target, pwmlang_get_post_translation( $source, 'en' ) );

		$context = new WP_REST_Request( 'POST', '/pwmlang/v1/context' );
		$context->set_header( 'X-WP-Nonce', $nonce );
		$context->set_body_params( array( 'language' => 'en' ) );
		self::assertSame( 'en', rest_do_request( $context )->get_data()['language'] );

		$settings = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$settings->set_header( 'X-WP-Nonce', $nonce );
		$settings->set_body_params(
			array(
				'action' => 'reorder_languages',
				'codes'  => array( 'en', 'de' ),
			)
		);
		$settings_response = rest_do_request( $settings );
		self::assertSame( 200, $settings_response->get_status(), wp_json_encode( $settings_response->get_data() ) );
		self::assertSame( 'de', $settings_response->get_data()['default_language'] );
		self::assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/jobs' ) )->get_status() );

		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		self::assertTrue( pwmlang_set_term_language( $term, 'category', 'en' ) );
		$resource = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/categories/' . $term ) );
		self::assertSame( 200, $resource->get_status() );
		self::assertSame( 'en', $resource->get_data()['language'] );
		self::assertSame( array( $term ), wp_list_pluck( $resource->get_data()['translations'], 'id' ) );
		self::assertStringContainsString( '/en/', pwmlang_get_exact_term_url( $term, 'category' ) );

		$term_create = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/terms/' . $term . '/create' );
		$term_create->set_header( 'X-WP-Nonce', $nonce );
		$term_create->set_body_params(
			array(
				'language' => 'de',
				'taxonomy' => 'category',
			)
		);
		$term_created = rest_do_request( $term_create );
		self::assertSame( 201, $term_created->get_status(), wp_json_encode( $term_created->get_data() ) );
		self::assertSame( 'de', pwmlang_get_term_language( (int) $term_created->get_data()['id'] ) );
		self::assertStringContainsString(
			'/de/',
			pwmlang_get_exact_term_url( (int) $term_created->get_data()['id'], 'category' )
		);
	}

	public function test_term_occupied_slot_uses_the_stable_translation_exists_error(): void {
		global $wpdb;

		$terms = array();
		foreach ( array( 'de', 'en', 'en' ) as $index => $language ) {
			$term = self::factory()->term->create(
				array(
					'taxonomy' => 'category',
					'name'     => 'Slot ' . $index,
				)
			);
			$row  = get_term( $term, 'category' );
			self::assertInstanceOf( WP_Term::class, $row );
			$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term ) );
			$terms[] = array(
				'term_id'          => $term,
				'term_taxonomy_id' => (int) $row->term_taxonomy_id,
				'language'         => $language,
			);
		}
		$group = wp_generate_uuid4();
		foreach ( array_slice( $terms, 0, 2 ) as $term ) {
			$wpdb->update(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id' => $group,
					'language' => $term['language'],
				),
				array( 'term_taxonomy_id' => $term['term_taxonomy_id'] )
			);
		}
		( new Cache_Versions() )->bump( 'terms' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/term/' . $terms[0]['term_id'] . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'taxonomy'  => 'category',
				'target_id' => $terms[2]['term_id'],
				'language'  => 'en',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 409, $response->get_status() );
		self::assertSame( 'pwmlang_translation_exists', $response->get_data()['code'] );
	}

	public function test_language_mutation_failures_keep_the_frozen_public_error_taxonomy(): void {
		$normalizer = new \PressWOW\MultiLanguage\Integration\Mutation_Error_Normalizer();
		$cases      = array(
			'pwmlang_language_conflict'          => array( 'pwmlang_group_conflict', 409 ),
			'pwmlang_term_language_conflict'     => array( 'pwmlang_group_conflict', 409 ),
			'pwmlang_language_remapping_pending' => array( 'pwmlang_language_remapping_pending', 409 ),
			'pwmlang_language_change_failed'     => array( 'pwmlang_invalid_assignment', 500 ),
		);
		foreach ( $cases as $internal => $expected ) {
			$public     = $expected[0];
			$status     = $expected[1];
			$error      = new WP_Error( $internal, 'Stable message', array( 'status' => $status ) );
			$normalized = $normalizer->normalize( $error );
			self::assertSame( $public, $normalized->get_error_code() );
			self::assertSame( $status, $normalized->get_error_data()['status'] );
		}
	}

	public function test_php_and_rest_mutation_errors_have_complete_frozen_parity(): void {
		$api       = \PressWOW\MultiLanguage\Plugin::initialized()?->public_api();
		$normalize = new ReflectionMethod( $api, 'normalize_mutation_error' );
		$rest      = new \PressWOW\MultiLanguage\Integration\Mutation_Error_Normalizer();
		$cases     = array(
			'pwmlang_invalid_language'                     => 'pwmlang_invalid_language',
			'pwmlang_invalid_target_language'              => 'pwmlang_invalid_language',
			'pwmlang_forbidden'                            => 'pwmlang_forbidden',
			'pwmlang_translation_exists'                   => 'pwmlang_translation_exists',
			'pwmlang_term_replacement_confirmation_required' => 'pwmlang_translation_exists',
			'pwmlang_group_conflict'                       => 'pwmlang_group_conflict',
			'pwmlang_language_conflict'                    => 'pwmlang_group_conflict',
			'pwmlang_term_language_conflict'               => 'pwmlang_group_conflict',
			'pwmlang_invalid_assignment'                   => 'pwmlang_invalid_assignment',
			'pwmlang_language_remapping_pending'           => 'pwmlang_language_remapping_pending',
			'pwmlang_language_change_failed'               => 'pwmlang_invalid_assignment',
			'pwmlang_term_language_in_use'                 => 'pwmlang_invalid_assignment',
			'pwmlang_term_language_change_failed'          => 'pwmlang_invalid_assignment',
			'pwmlang_source_language_missing'              => 'pwmlang_invalid_assignment',
			'pwmlang_job_locked'                           => 'pwmlang_job_locked',
			'pwmlang_job_failed'                           => 'pwmlang_job_failed',
			'pwmlang_unclassified_mutation_failure'        => 'pwmlang_invalid_assignment',
		);

		foreach ( $cases as $internal => $public ) {
			$error       = new WP_Error( $internal, 'Stable helper error', array( 'status' => 418 ) );
			$php_result  = $normalize->invoke( $api, $error );
			$rest_result = $rest->normalize( $error );
			self::assertInstanceOf( WP_Error::class, $php_result );
			self::assertSame( $public, $php_result->get_error_code(), $internal );
			self::assertSame( $public, $rest_result->get_error_code(), $internal );
			self::assertSame( 'Stable helper error', $php_result->get_error_message() );
			self::assertSame( 'Stable helper error', $rest_result->get_error_message() );
			$expected_status = in_array(
				$internal,
				array(
					'pwmlang_term_replacement_confirmation_required',
					'pwmlang_language_conflict',
					'pwmlang_term_language_conflict',
				),
				true
			) ? 409 : 418;
			self::assertSame( $expected_status, $php_result->get_error_data()['status'], $internal );
			self::assertSame( $expected_status, $rest_result->get_error_data()['status'], $internal );
		}
	}

	private function language_data( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	private function schema_for( string $route, string $method ): array {
		foreach ( rest_get_server()->get_routes()[ $route ] as $endpoint ) {
			if ( is_array( $endpoint ) && ! empty( $endpoint['methods'][ $method ] ) ) {
				return call_user_func( $endpoint['schema'] );
			}
		}

		self::fail( 'Schema not found for ' . $route . ' ' . $method );
	}

	/**
	 * @param array<int|string, mixed> $endpoints
	 * @return array{0:object,1:string}
	 */
	private function callback_for( array $endpoints, string $method ): array {
		foreach ( $endpoints as $endpoint ) {
			if (
				is_array( $endpoint )
				&& ! empty( $endpoint['methods'][ $method ] )
				&& is_array( $endpoint['callback'] )
			) {
				return $endpoint['callback'];
			}
		}

		self::fail( 'Callback not found for ' . $method );
	}
}
