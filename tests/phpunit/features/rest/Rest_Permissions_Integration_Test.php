<?php
/**
 * REST permission integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job_Store;

/** Verifies read and mutation permission boundaries. */
final class Rest_Permissions_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'de', 'en' ), 'de', array( 'post' => 'linked' ), array( 'category' => 'linked' ) );
		$this->ensure_rest_server();
	}

	public function tear_down(): void {
		After_Commit_Publications::finish_request();
		parent::tear_down();
	}

	/**
	 * @dataProvider public_read_and_jobs_auth_provider
	 * @param array<string, mixed> $params Query params.
	 */
	public function test_public_reads_and_jobs_auth_boundaries( string $role, string $method, string $route, array $params, int $status, string $code ): void {
		$with_nonce = '' !== $role;
		wp_set_current_user( $with_nonce ? $this->seed_user_role( $role, false ) : 0 );
		$this->assert_rest_error( $this->rest_json( $method, $route, $params, $with_nonce ), $status, $code );
	}

	/** @return array<string, array{string, string, string, array<string, mixed>, int, string}> */
	public function public_read_and_jobs_auth_provider(): array {
		return array(
			'public languages'      => array( '', 'GET', '/pwmlang/v1/languages', array(), 200, '' ),
			'public context'        => array( '', 'GET', '/pwmlang/v1/context', array(), 200, '' ),
			'anon settings'         => array( '', 'GET', '/pwmlang/v1/settings', array(), 401, '' ),
			'anon fields'           => array( '', 'GET', '/pwmlang/v1/fields', array_combine( array( 'kind', 'type' ), array( 'post', 'post' ) ), 401, '' ),
			'anon jobs list'        => array( '', 'GET', '/pwmlang/v1/jobs', array(), 401, 'pwmlang_forbidden' ),
			'anon jobs run'         => array( '', 'POST', '/pwmlang/v1/jobs/sample-job/run', array(), 401, 'pwmlang_forbidden' ),
			'anon jobs retry'       => array( '', 'POST', '/pwmlang/v1/jobs/sample-job/retry', array(), 401, 'pwmlang_forbidden' ),
			'subscriber jobs list'  => array( 'subscriber', 'GET', '/pwmlang/v1/jobs', array(), 403, 'pwmlang_forbidden' ),
			'subscriber jobs run'   => array( 'subscriber', 'POST', '/pwmlang/v1/jobs/sample-job/run', array(), 403, 'pwmlang_forbidden' ),
			'subscriber jobs retry' => array( 'subscriber', 'POST', '/pwmlang/v1/jobs/sample-job/retry', array(), 403, 'pwmlang_forbidden' ),
		);
	}

	/** @dataProvider hostile_job_id_provider */
	public function test_jobs_routes_reject_nonexistent_and_hostile_job_ids( string $route, int $status, string $code ): void {
		$this->seed_user_role( 'administrator' );
		$this->assert_rest_error( $this->rest_json( 'POST', $route ), $status, $code );
	}

	/** @return array<string, array{string, int, string}> */
	public function hostile_job_id_provider(): array {
		return array(
			'missing retry'   => array( '/pwmlang/v1/jobs/missing-job/retry', 404, 'pwmlang_job_failed' ),
			'missing run'     => array( '/pwmlang/v1/jobs/missing-job/run', 409, 'pwmlang_job_locked' ),
			'traversal run'   => array( '/pwmlang/v1/jobs/..%2Fsecret/run', 404, '' ),
			'traversal retry' => array( '/pwmlang/v1/jobs/..%2Fsecret/retry', 404, '' ),
			'oversized run'   => array( '/pwmlang/v1/jobs/' . str_repeat( 'a', 129 ) . '/run', 400, 'rest_invalid_param' ),
			'oversized retry' => array( '/pwmlang/v1/jobs/' . str_repeat( 'a', 129 ) . '/retry', 400, 'rest_invalid_param' ),
		);
	}

	public function test_authenticated_settings_mutation_does_not_require_a_second_nonce_check(): void {
		$this->seed_user_role( 'administrator' );
		$response = $this->rest_json( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'code' ), array( 'set_default', 'de' ) ), false );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'de', $response->get_data()['default_language'] );
	}

	public function test_application_password_basic_auth_mutates_without_nonce_and_enforces_capabilities(): void {
		global $wp_rest_auth_cookie, $wp_rest_application_password_status, $wp_rest_application_password_uuid;

		$admin_id      = $this->seed_user_role( 'administrator', false );
		$subscriber_id = $this->seed_user_role( 'subscriber', false );
		$admin         = get_user_by( 'id', $admin_id );
		$subscriber    = get_user_by( 'id', $subscriber_id );
		self::assertInstanceOf( WP_User::class, $admin );
		self::assertInstanceOf( WP_User::class, $subscriber );

		$admin_created      = WP_Application_Passwords::create_new_application_password( $admin_id, array( 'name' => 'pwmlang-rest-admin' ) );
		$subscriber_created = WP_Application_Passwords::create_new_application_password( $subscriber_id, array( 'name' => 'pwmlang-rest-subscriber' ) );
		self::assertIsArray( $admin_created );
		self::assertIsArray( $subscriber_created );

		$prev_user   = $_SERVER['PHP_AUTH_USER'] ?? null;
		$prev_pw     = $_SERVER['PHP_AUTH_PW'] ?? null;
		$prev_https  = $_SERVER['HTTPS'] ?? null;
		$prev_cookie = $wp_rest_auth_cookie;
		$prev_status = $wp_rest_application_password_status;
		$prev_uuid   = $wp_rest_application_password_uuid;

		$authenticate = static function ( string $login, string $password ) use ( &$wp_rest_auth_cookie, &$wp_rest_application_password_status, &$wp_rest_application_password_uuid ): mixed {
			wp_set_current_user( 0 );
			$wp_rest_auth_cookie                 = null;
			$wp_rest_application_password_status = null;
			$wp_rest_application_password_uuid   = null;
			$_SERVER['PHP_AUTH_USER']            = $login;
			$_SERVER['PHP_AUTH_PW']              = $password;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress authentication hook.
			$resolved = apply_filters( 'determine_current_user', false );
			wp_set_current_user( is_int( $resolved ) ? $resolved : 0 );
			return $resolved;
		};

		$_SERVER['HTTPS'] = 'on';
		try {
			$this->with_filter(
				'application_password_is_api_request',
				'__return_true',
				function () use ( $authenticate, $admin_id, $admin, $admin_created, $subscriber_id, $subscriber, $subscriber_created ): void {
					self::assertSame( $admin_id, $authenticate( $admin->user_login, $admin_created[0] ) );
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress REST auth hook.
					self::assertTrue( apply_filters( 'rest_authentication_errors', null ) );
					$response = $this->rest_json( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'code' ), array( 'set_default', 'en' ) ), false );
					self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
					self::assertSame( 'en', $response->get_data()['default_language'] );

					self::assertSame( $subscriber_id, $authenticate( $subscriber->user_login, $subscriber_created[0] ) );
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress REST auth hook.
					self::assertTrue( apply_filters( 'rest_authentication_errors', null ) );
					$denied = $this->rest_json( 'POST', '/pwmlang/v1/settings', array_combine( array( 'action', 'code' ), array( 'set_default', 'de' ) ), false );
					$this->assert_rest_error( $denied, 403, 'pwmlang_forbidden' );
					self::assertSame( 'en', pwmlang_get_default_language() );
				}
			);
		} finally {
			foreach (
				array(
					'PHP_AUTH_USER' => $prev_user,
					'PHP_AUTH_PW'   => $prev_pw,
					'HTTPS'         => $prev_https,
				) as $key => $value
			) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
			$wp_rest_auth_cookie                 = $prev_cookie;
			$wp_rest_application_password_status = $prev_status;
			$wp_rest_application_password_uuid   = $prev_uuid;
			WP_Application_Passwords::delete_application_password( $admin_id, $admin_created[1]['uuid'] );
			WP_Application_Passwords::delete_application_password( $subscriber_id, $subscriber_created[1]['uuid'] );
			wp_set_current_user( 0 );
		}
	}

	public function test_post_link_candidates_search_all_languages_and_unassigned_posts_without_disclosing_exclusions(): void {
		$admin      = $this->seed_user_role( 'administrator' );
		$source     = $this->seed_post( 'publish', $admin, 'Source article' );
		$english    = $this->seed_post( 'publish', $admin, 'Candidate English' );
		$german     = $this->seed_post( 'publish', $admin, 'Candidate German' );
		$unassigned = $this->seed_post( 'publish', $admin, 'Candidate Unassigned' );
		$trash      = $this->seed_post( 'trash', $admin, 'Candidate Trash' );
		$page       = $this->seed_post( 'publish', $admin, 'Candidate Page', 'page' );

		$this->seed_post_group( array( 'en' => $source ) );
		foreach ( array_combine( array( $english, $german, $unassigned, $trash, $page ), array( 'en', 'de', null, 'de', 'de' ) ) as $post_id => $language ) {
			$this->set_post_language( (int) $post_id, $language );
		}

		$route    = '/pwmlang/v1/translations/post/' . $source . '/candidates';
		$response = $this->rest_json( 'GET', $route, array( 'search' => 'Candidate' ) );
		$data     = $response->get_data();
		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertSame( array( $english, $german, $unassigned ), wp_list_pluck( $data, 'id' ) );
		self::assertSame( array( 'en', 'de', '' ), wp_list_pluck( $data, 'language' ) );
		self::assertSame( array( 'English', 'Deutsch', '' ), wp_list_pluck( $data, 'language_name' ) );
		self::assertSame( array( false, false, false ), wp_list_pluck( $data, 'in_other_group' ) );
		self::assertSame( array( $german ), wp_list_pluck( $this->rest_json( 'GET', $route, array( 'search' => (string) $german ) )->get_data(), 'id' ) );
		self::assertSame( 200, $this->rest_json( 'GET', $route, array( 'search' => 'Candidate' ), false )->get_status() );
	}

	public function test_post_link_candidates_scan_past_inaccessible_matches_limit_results_and_project_other_groups(): void {
		$author       = $this->seed_user_role( 'author' );
		$other_author = $this->seed_user_role( 'administrator', false );
		$source       = $this->seed_post( 'draft', $author, 'Source' );
		$same_group   = $this->seed_post( 'draft', $author, 'Candidate 000 same group' );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $same_group ) ) );
		for ( $i = 1; $i <= 55; ++$i ) {
			$this->seed_post( 'draft', $other_author, sprintf( 'Candidate %03d inaccessible', $i ) );
		}
		$eligible               = array_map( fn( int $i ): int => $this->seed_post( 'draft', $author, sprintf( 'Candidate %03d eligible', $i ) ), range( 100, 124 ) );
		$inaccessible_candidate = $eligible[1];
		$this->seed_post_group( array( 'en' => $eligible[0] ) );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $inaccessible_candidate, $this->seed_post( 'draft', $other_author, 'Unrelated inaccessible group member' ) ) ) );

		$response = $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $source . '/candidates', array( 'search' => 'Candidate' ) );
		$data     = $response->get_data();

		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertCount( 20, $data );
		self::assertSame( array_values( array_slice( array_diff( $eligible, array( $inaccessible_candidate ) ), 0, 20 ) ), wp_list_pluck( $data, 'id' ) );
		self::assertTrue( $data[0]['in_other_group'] );
		self::assertNotContains( $same_group, wp_list_pluck( $data, 'id' ) );
	}

	public function test_translation_lookup_does_not_disclose_unreadable_draft_siblings(): void {
		$public  = $this->seed_post( 'publish' );
		$draft   = $this->seed_post( 'draft' );
		$private = $this->seed_post( 'private' );
		$trash   = $this->seed_post( 'trash' );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $public, $draft ) ) );
		wp_set_current_user( 0 );

		$response = $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $public, array(), false );
		self::assertSame( 200, $response->get_status() );
		self::assertNotContains( $draft, wp_list_pluck( $response->get_data()['translations'], 'id' ) );
		self::assertFalse( $response->get_data()['translations'][0]['editable'] );
		self::assertNull( $response->get_data()['translations'][0]['edit_url'] );
		self::assertSame( 404, $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $private, array(), false )->get_status() );
		self::assertSame( 404, $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $trash, array(), false )->get_status() );
	}

	public function test_editor_context_reads_an_exact_editable_inactive_post_without_public_disclosure(): void {
		$languages = Test_Service_Factory::languages();
		$languages->commands->set_default( 'de' );
		list( $source, $inactive ) = $this->seed_post_pair();
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $inactive ) ) );
		$languages->commands->activate( 'en', false );

		wp_set_current_user( 0 );
		self::assertSame( 404, $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $inactive, array(), false )->get_status() );
		self::assertSame( array( $source ), wp_list_pluck( $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $source, array(), false )->get_data()['translations'], 'id' ) );

		$this->seed_user_role( 'administrator' );
		$response = $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $inactive, array( 'context' => 'edit' ) );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'en', $response->get_data()['language'] );
		self::assertEqualsCanonicalizing( array( $source, $inactive ), wp_list_pluck( $response->get_data()['translations'], 'id' ) );
		self::assertNotEmpty( wp_list_pluck( $response->get_data()['translations'], 'edit_url' ) );
	}

	/** @dataProvider editor_hidden_member_state_provider */
	public function test_editor_context_reserves_trashed_or_stale_members_without_disclosing_id( bool $delete_from_db, string $expected_state ): void {
		global $wpdb;

		$admin  = $this->seed_user_role( 'administrator' );
		$source = $this->seed_post( 'draft', $admin );
		$other  = $this->seed_post( $delete_from_db ? 'publish' : 'trash', $admin );
		$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $other ) ) );
		if ( $delete_from_db ) {
			$wpdb->delete( $wpdb->posts, array( 'ID' => $other ) );
			clean_post_cache( $other );
			( new Cache_Versions() )->bump( 'posts' );
		}

		$response = $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $source, array( 'context' => 'edit' ) );
		$data     = $response->get_data();
		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertSame( array( 'de', 'en' ), wp_list_pluck( $data['members'], 'language' ) );
		self::assertSame( array( 'active_editable', $expected_state ), wp_list_pluck( $data['members'], 'state' ) );
		self::assertArrayNotHasKey( 'id', $data['members'][1] );
		self::assertSame( array( $source ), wp_list_pluck( $data['translations'], 'id' ) );
	}

	/** @return array<string, array{bool, string}> */
	public function editor_hidden_member_state_provider(): array {
		return array(
			'trashed member'       => array( false, 'trashed' ),
			'stale missing member' => array( true, 'stale_missing_object' ),
		);
	}

	public function test_trashed_post_cannot_create_or_mutate_translations_until_restored(): void {
		$admin  = $this->seed_user_role( 'administrator' );
		$source = $this->seed_post( 'trash', $admin );
		$this->set_post_language( $source, 'de' );

		self::assertSame( 404, $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) )->get_status() );
		self::assertSame( 404, $this->rest_json( 'POST', '/pwmlang/v1/objects/post/' . $source . '/language', array( 'language' => 'en' ) )->get_status() );

		wp_untrash_post( $source );
		clean_post_cache( $source );
		self::assertSame( 201, $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) )->get_status() );
	}

	public function test_editor_context_includes_visible_noneditable_siblings_without_disclosing_private_or_inactive_members(): void {
		$this->seed_languages( array( self::language( 'de', position: 1 ), self::language( 'en', position: 2 ), self::language( 'fr', position: 3 ), self::language( 'it', position: 4, active: false ) ), 'de', array( 'post' => 'linked' ) );
		$author = $this->seed_user_role( 'author' );
		$other  = $this->seed_user_role( 'author', false );
		$posts  = array_combine( array( 'de', 'en', 'fr', 'it' ), array( $this->seed_post( 'draft', $author ), $this->seed_post( 'publish', $other ), $this->seed_post( 'private', $other ), $this->seed_post( 'publish', $other ) ) );
		$this->seed_post_group( $posts );

		$response  = $this->rest_json( 'GET', '/pwmlang/v1/translations/post/' . $posts['de'], array( 'context' => 'edit' ) );
		$resources = $response->get_data()['translations'];
		$members   = $response->get_data()['members'];
		$ids       = wp_list_pluck( $resources, 'id' );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertContains( $posts['de'], $ids );
		self::assertContains( $posts['en'], $ids );
		self::assertNotContains( $posts['fr'], $ids );
		self::assertNotContains( $posts['it'], $ids );
		self::assertSame( array_combine( array( 'de', 'en', 'fr', 'it' ), array( 'active_editable', 'active_viewable', 'occupied_hidden', 'occupied_hidden' ) ), array_column( $members, 'state', 'language' ) );
		self::assertArrayNotHasKey( 'id', $members[2] );
		self::assertArrayNotHasKey( 'id', $members[3] );
		$public = current( array_filter( $resources, static fn( array $item ): bool => $posts['en'] === $item['id'] ) );
		self::assertIsArray( $public );
		self::assertFalse( $public['editable'] );
		self::assertNull( $public['edit_url'] );
		self::assertNotSame( '', $public['url'] );
	}

	public function test_group_mutation_requires_edit_capability_for_every_existing_member(): void {
		global $wpdb;

		$author = $this->seed_user_role( 'author' );
		$other  = $this->seed_user_role( 'author', false );
		$source = $this->seed_post( 'draft', $author );
		$group  = $this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $this->seed_post( 'draft', $other ) ) ) );

		$this->assert_rest_error( $this->rest_json( 'DELETE', '/pwmlang/v1/translations/post/' . $source . '/link' ), 403, 'pwmlang_forbidden' );
		self::assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_id = %s', $wpdb->prefix . 'pwmlang_post_translations', $group ) ) );
	}

	public function test_term_unlink_happy_path_cleans_group_and_enforces_per_member_edit_capability(): void {
		global $wpdb;

		$de    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$en    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$group = $this->seed_term_group( 'category', array_combine( array( 'de', 'en' ), array( $de, $en ) ) );
		$table = $wpdb->prefix . 'pwmlang_term_translations';
		$count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_id = %s', $table, $group ) );

		$this->seed_user_role( 'subscriber' );
		$this->assert_rest_error( $this->rest_json( 'DELETE', '/pwmlang/v1/translations/term/' . $de . '/link', array( 'taxonomy' => 'category' ) ), 404, 'pwmlang_forbidden' );
		self::assertSame( 2, $count() );

		$this->seed_user_role( 'administrator' );
		$denied = $this->with_filter( 'map_meta_cap', static fn( array $caps, string $cap, int $user_id, array $args ): array => ( 'edit_term' === $cap && (int) ( $args[0] ?? 0 ) === $en ) ? array( 'do_not_allow' ) : $caps, fn(): WP_REST_Response => $this->rest_json( 'DELETE', '/pwmlang/v1/translations/term/' . $de . '/link', array( 'taxonomy' => 'category' ) ), 10, 4 );
		$this->assert_rest_error( $denied, 403, 'pwmlang_forbidden' );
		self::assertSame( 2, $count() );

		$first = $this->rest_json( 'DELETE', '/pwmlang/v1/translations/term/' . $de . '/link', array( 'taxonomy' => 'category' ) );
		self::assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		self::assertIsObject( $first->get_data()['translations'] );
		self::assertSame( array(), get_object_vars( $first->get_data()['translations'] ) );
		self::assertSame( array(), pwmlang_get_term_translations( $de, 'category' ) );
		self::assertSame( array( 'en' => $en ), pwmlang_get_term_translations( $en, 'category' ) );
		self::assertInstanceOf( WP_Term::class, get_term( $de, 'category' ) );
		self::assertInstanceOf( WP_Term::class, get_term( $en, 'category' ) );

		$second = $this->rest_json( 'DELETE', '/pwmlang/v1/translations/term/' . $en . '/link', array( 'taxonomy' => 'category' ) );
		self::assertSame( 200, $second->get_status(), wp_json_encode( $second->get_data() ) );
		self::assertSame( 0, $count() );
		self::assertSame( array(), pwmlang_get_term_translations( $en, 'category' ) );
	}

	/** @dataProvider term_mutation_error_provider */
	public function test_term_mutations_enforce_capabilities_and_language_validation( string $role, string $prefix, string $suffix, string $language, int $status, string $code ): void {
		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->set_term_language( $term, 'category', 'de' );
		$this->seed_user_role( $role );
		$this->assert_rest_error( $this->rest_json( 'POST', $prefix . $term . $suffix, array_combine( array( 'language', 'taxonomy' ), array( $language, 'category' ) ) ), $status, $code );
	}

	/** @return array<string, array{string, string, string, string, int, string}> */
	public function term_mutation_error_provider(): array {
		return array(
			'subscriber term create'      => array( 'subscriber', '/pwmlang/v1/translations/terms/', '/create', 'en', 404, 'pwmlang_forbidden' ),
			'subscriber term language'    => array( 'subscriber', '/pwmlang/v1/objects/term/', '/language', 'en', 404, 'pwmlang_forbidden' ),
			'admin invalid term language' => array( 'administrator', '/pwmlang/v1/objects/term/', '/language', 'fr', 400, 'pwmlang_invalid_language' ),
		);
	}

	/**
	 * @dataProvider hidden_404_probe_provider
	 * @param array<string, mixed> $params Request body.
	 */
	public function test_mutation_routes_hide_inaccessible_and_nonexistent_objects_identically( string $kind, string $prefix, string $suffix, int $missing_id, array $params ): void {
		$owner = $this->seed_user_role( 'author', false );
		$this->seed_user_role( 'author' );
		$object_id = 'post' === $kind ? $this->seed_post( 'publish', $owner ) : self::factory()->term->create( array( 'taxonomy' => 'category' ) );

		$first  = $this->rest_json( 'POST', $prefix . $object_id . $suffix, $params );
		$second = $this->rest_json( 'POST', $prefix . $missing_id . $suffix, $params );
		self::assertSame( 404, $first->get_status() );
		self::assertSame( 404, $second->get_status() );
		self::assertSame( $first->get_data(), $second->get_data() );
	}

	/** @return array<string, array{string, string, string, int, array<string, mixed>}> */
	public function hidden_404_probe_provider(): array {
		return array(
			'post create'   => array( 'post', '/pwmlang/v1/translations/posts/', '/create', 99999991, array( 'language' => 'en' ) ),
			'term create'   => array( 'term', '/pwmlang/v1/translations/terms/', '/create', 99999992, array_combine( array( 'language', 'taxonomy' ), array( 'en', 'category' ) ) ),
			'post language' => array( 'post', '/pwmlang/v1/objects/post/', '/language', 99999999, array( 'language' => 'en' ) ),
		);
	}

	public function test_post_creation_requires_the_target_types_mapped_create_capability(): void {
		register_post_type( 'pwmlang_book', array_combine( array( 'public', 'show_in_rest', 'show_ui', 'supports', 'capability_type', 'map_meta_cap', 'capabilities' ), array( true, true, true, array( 'editor' ), array( 'pwmlang_book', 'pwmlang_books' ), true, array( 'create_posts' => 'create_pwmlang_books' ) ) ) );
		$settings                                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes']['pwmlang_book'] = 'linked';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$user = $this->seed_user_role( 'author', false );
		get_user_by( 'id', $user )->add_cap( 'edit_pwmlang_books' );
		get_user_by( 'id', $user )->add_cap( 'edit_published_pwmlang_books' );
		$source = $this->seed_post( 'draft', $user, '', 'pwmlang_book' );
		$this->set_post_language( $source, 'de' );
		wp_set_current_user( $user );

		try {
			$this->assert_rest_error( $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) ), 403, 'pwmlang_forbidden' );
		} finally {
			unregister_post_type( 'pwmlang_book' );
		}
	}

	/** @dataProvider unreadable_creation_collision_provider */
	public function test_post_creation_does_not_disclose_unreadable_existing_or_raced_winner( bool $via_race ): void {
		global $wpdb;

		$user   = $this->seed_user_role( 'author' );
		$other  = $this->seed_user_role( 'author', false );
		$source = $this->seed_post( 'publish', $user );
		$target = $this->seed_post( 'draft', $other );
		$joined = false;
		$race   = null;

		if ( $via_race ) {
			$group = $this->seed_post_group( array( 'de' => $source ) );
			$this->set_post_language( $target, 'en' );
			$race = static function ( int $post_id ) use ( $wpdb, $target, $group, &$joined ): void {
				if ( $joined || $post_id === $target ) {
					return;
				}
				$joined = true;
				$wpdb->insert( $wpdb->prefix . 'pwmlang_post_translations', array_combine( array( 'group_id', 'post_id', 'language', 'created_at' ), array( $group, $target, 'en', current_time( 'mysql', true ) ) ) );
				( new Cache_Versions() )->bump( 'posts' );
			};
			add_action( 'wp_insert_post', $race, 1, 1 );
		} else {
			$this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $target ) ) );
		}

		try {
			$response = $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create', array( 'language' => 'en' ) );
		} finally {
			if ( null !== $race ) {
				remove_action( 'wp_insert_post', $race, 1 );
			}
		}

		if ( $via_race ) {
			self::assertTrue( $joined );
		}
		$this->assert_rest_error( $response, 404, 'pwmlang_forbidden' );
		self::assertArrayNotHasKey( 'id', $response->get_data() );
	}

	/** @return array<string, array{bool}> */
	public function unreadable_creation_collision_provider(): array {
		return array(
			'existing unreadable sibling' => array( false ),
			'concurrent unreadable race'  => array( true ),
		);
	}

	/** @dataProvider all_language_context_provider */
	public function test_all_language_context_enforces_applicable_content_capabilities( bool $page_editor, int $status ): void {
		if ( $page_editor ) {
			$this->seed_languages( array( 'de', 'en' ), 'de', array( 'page' => 'linked' ) );
			self::assertNotNull( add_role( 'pwmlang_page_editor', 'Page editor', array_combine( array( 'read', 'edit_pages' ), array( true, true ) ) ) );
			$this->seed_user_role( 'pwmlang_page_editor' );
		} else {
			$this->seed_user_role( 'subscriber' );
		}

		try {
			$response = $this->rest_json( 'POST', '/pwmlang/v1/context', array( 'language' => 'all' ) );
			self::assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
			if ( 200 === $status ) {
				self::assertTrue( $response->get_data()['all_languages'] );
				self::assertSame( 'allowed', pwmlang_with_all_languages( static fn(): string => 'allowed' ) );
			} else {
				self::assertNull( pwmlang_with_all_languages( static fn(): string => 'forbidden' ) );
			}
		} finally {
			if ( $page_editor ) {
				remove_role( 'pwmlang_page_editor' );
			}
		}
	}

	/** @return array<string, array{bool, int}> */
	public function all_language_context_provider(): array {
		return array(
			'page editor allowed' => array( true, 200 ),
			'subscriber denied'   => array( false, 403 ),
		);
	}

	public function test_post_link_runs_safe_language_change_and_remaps_comments(): void {
		global $wpdb;

		list( $source, $target ) = $this->seed_post_pair();
		$this->seed_post_group( array( 'de' => $source ) );
		$this->set_post_language( $target, 'de' );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $target ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment ) );
		$this->seed_user_role( 'administrator' );

		$this->without_test_transaction(
			function () use ( $wpdb, $source, $target, $comment ): void {
				$response = null;
				$events   = $this->record_actions(
					array( 'pwmlang_language_changed', 'pwmlang_translation_linked' ),
					function () use ( $source, $target, &$response ): void {
						$response = $this->link_post( $source, $target, 'en' );
					}
				);
				self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
				self::assertSame( 'en', pwmlang_get_post_language( $target ) );
				self::assertSame( 'en', pwmlang_get_comment_language( $comment ) );
				self::assertSame( $target, pwmlang_get_post_translations( $source )['en'] );
				self::assertContains( 'pwmlang_language_changed', array_column( $events, 'hook' ) );
				self::assertContains( 'pwmlang_translation_linked', array_column( $events, 'hook' ) );
				self::assertSame( 0, After_Commit_Publications::pending_deferred( $wpdb ) );
			},
			static function () use ( $comment, $target, $source ): void {
				wp_delete_comment( $comment, true );
				foreach ( array( $target, $source ) as $id ) {
					wp_delete_post( $id, true );
				}
			}
		);
	}

	/** @dataProvider compatible_post_link_provider */
	public function test_post_link_groups_compatible_direct_and_standalone_posts( bool $via_public_api, string $source_lang, string $target_lang, string $link_lang, ?bool $confirmed ): void {
		$this->seed_user_role( 'administrator' );
		list( $source, $target ) = $this->seed_post_pair( $via_public_api ? 'draft' : 'publish' );
		if ( $via_public_api ) {
			self::assertTrue( pwmlang_set_post_language( $source, $source_lang ) );
			self::assertTrue( pwmlang_set_post_language( $target, $target_lang ) );
			self::assertSame( array(), pwmlang_get_post_translations( $source ) );
			self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		} else {
			$this->set_post_language( $source, $source_lang );
			$this->set_post_language( $target, $target_lang );
		}

		$response = $this->link_post( $source, $target, $link_lang, null === $confirmed ? array() : array( 'confirmed' => $confirmed ) );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( $link_lang, pwmlang_get_post_language( $target ) );
		$expected = array_combine( array( $source_lang, $link_lang ), array( $source, $target ) );
		ksort( $expected );
		self::assertSame( $expected, pwmlang_get_post_translations( $source ) );
	}

	/** @return array<string, array{bool, string, string, string, ?bool}> */
	public function compatible_post_link_provider(): array {
		return array(
			'direct language rows'  => array( false, 'de', 'de', 'en', null ),
			'public API standalone' => array( true, 'en', 'de', 'de', false ),
		);
	}

	public function test_post_link_assigns_and_groups_an_unassigned_target(): void {
		global $wpdb;

		$this->seed_user_role( 'administrator' );
		$this->set_settings( array_combine( array( 'action', 'code' ), array( 'set_default', 'en' ) ) );
		$this->set_settings( array_combine( array( 'action', 'object_type', 'mode' ), array( 'set_post_type_mode', 'post', 'integrated' ) ) );
		$target  = $this->seed_post( 'draft' );
		$term_en = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$term_de = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		self::assertTrue( pwmlang_set_term_language( $term_en, 'category', 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $term_de, 'category', 'de' ) );
		self::assertSame( 200, $this->rest_json( 'POST', '/pwmlang/v1/translations/term/' . $term_en . '/link', array_combine( array( 'taxonomy', 'target_id', 'language', 'confirmed' ), array( 'category', $term_de, 'de', true ) ) )->get_status() );
		self::assertIsArray( wp_set_object_terms( $target, array( $term_en ), 'category' ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $target ) );
		self::assertSame( '', pwmlang_get_comment_language( $comment ) );
		$this->set_settings( array_combine( array( 'action', 'object_type', 'mode' ), array( 'set_post_type_mode', 'post', 'linked' ) ) );
		$source = $this->seed_post( 'draft' );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );

		try {
			$this->assert_deferred_post_link_commit(
				$source,
				$target,
				'de',
				static function () use ( $source, $target, $comment, $term_en ): void {
					self::assertSame( array_combine( array( 'de', 'en' ), array( $target, $source ) ), pwmlang_get_post_translations( $source ) );
					self::assertIsArray( get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
					self::assertSame( '', pwmlang_get_comment_language( $comment ) );
					self::assertSame( array( $term_en ), array_map( 'intval', pwmlang_with_all_languages( static fn() => wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) ) );
				}
			);
			wp_cache_delete( $target, 'post_meta' );
			self::assertSame( '', get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
			self::assertSame( 'de', pwmlang_get_comment_language( $comment ) );
			self::assertSame( array( $term_de ), array_map( 'intval', pwmlang_with_all_languages( static fn() => wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) ) );
		} finally {
			wp_delete_comment( $comment, true );
			foreach ( array( $target, $source ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			foreach ( array( $term_en, $term_de ) as $term_id ) {
				wp_delete_term( $term_id, 'category' );
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_post_link_assigns_and_groups_an_unassigned_attachment_target(): void {
		global $wpdb;

		$prev_settings = get_option( Test_Language_Runtime::OPTION, false );
		$prev_jobs     = get_option( Job_Store::OPTION, false );
		$prev_default  = pwmlang_get_default_language();
		$prev_post     = pwmlang_get_post_type_mode( 'post' );
		$prev_attach   = pwmlang_get_post_type_mode( 'attachment' );
		$target        = 0;
		$source        = 0;
		$this->seed_user_role( 'administrator' );
		$enable_linked = function (): void {
			$this->set_settings( array_combine( array( 'action', 'code' ), array( 'set_default', 'en' ) ) );
			foreach ( array( 'post', 'attachment' ) as $type ) {
				$this->set_settings( array_combine( array( 'action', 'object_type', 'mode' ), array( 'set_post_type_mode', $type, 'linked' ) ) );
			}
		};

		try {
			$enable_linked();
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );

			$this->set_settings( array_combine( array( 'action', 'object_type', 'mode' ), array( 'set_post_type_mode', 'attachment', 'integrated' ) ) );
			$target = $this->seed_post( 'inherit', 0, '', 'attachment', array( 'post_mime_type' => 'image/jpeg' ) );
			$enable_linked();
			$source = $this->seed_post( 'inherit', 0, '', 'attachment', array( 'post_mime_type' => 'image/jpeg' ) );
			self::assertSame( 'en', pwmlang_get_post_language( $source ) );
			self::assertSame( array(), pwmlang_get_post_translations( $source ) );
			self::assertSame( '', pwmlang_get_post_language( $target ) );
			self::assertSame( array(), pwmlang_get_post_translations( $target ) );

			$this->assert_deferred_post_link_commit(
				$source,
				$target,
				'de',
				static function () use ( $source, $target ): void {
					self::assertSame( $target, pwmlang_get_post_translations( $source )['de'] );
				}
			);
		} finally {
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			foreach ( array_filter( array( $target, $source ) ) as $id ) {
				wp_delete_post( $id, true );
			}
			try {
				foreach ( array_combine( array( Test_Language_Runtime::OPTION, Job_Store::OPTION ), array( $prev_settings, $prev_jobs ) ) as $opt => $val ) {
					false === $val ? delete_option( $opt ) : update_option( $opt, $val, false );
				}
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( array( $prev_default, $prev_post, $prev_attach ), array( pwmlang_get_default_language(), pwmlang_get_post_type_mode( 'post' ), pwmlang_get_post_type_mode( 'attachment' ) ) );
			} finally {
				$wpdb->query( 'SET autocommit = 0' );
				$wpdb->query( 'START TRANSACTION' );
			}
		}
	}

	/** @dataProvider invalid_post_link_provider */
	public function test_post_link_rejects_invalid_targets_without_mutation( string $target_type, ?string $target_lang, string $requested_lang, bool $seed_source_group, string $expected_code ): void {
		global $wpdb;

		if ( 'page' === $target_type ) {
			$this->seed_languages( array( 'de', 'en' ), 'de', array_combine( array( 'post', 'page' ), array( 'linked', 'linked' ) ) );
		}
		$source = $this->seed_post();
		$target = $this->seed_post( 'publish', 0, '', $target_type );
		$seed_source_group ? $this->seed_post_group( array( 'de' => $source ) ) : $this->set_post_language( $source, 'en' );
		$this->set_post_language( $target, $target_lang );

		$this->seed_user_role( 'administrator' );
		$pending_before = After_Commit_Publications::pending_publications( $wpdb );
		$this->assert_rest_error( $this->link_post( $source, $target, $requested_lang, array( 'confirmed' => true ) ), 400, $expected_code );
		self::assertSame( $target_lang ?? '', pwmlang_get_post_language( $target ) );
		self::assertSame( $seed_source_group ? array( 'de' => $source ) : array(), pwmlang_get_post_translations( $source ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		self::assertSame( $pending_before, After_Commit_Publications::pending_publications( $wpdb ) );
	}

	/** @return array<string, array{string, ?string, string, bool, string}> */
	public function invalid_post_link_provider(): array {
		return array(
			'malformed existing target language' => array( 'post', 'zz', 'de', false, 'pwmlang_invalid_assignment' ),
			'unregistered requested language'    => array( 'post', null, 'fr', false, 'pwmlang_invalid_language' ),
			'cross post-type target'             => array( 'page', 'de', 'en', true, 'pwmlang_invalid_assignment' ),
		);
	}

	public function test_post_link_confirmation_failure_rolls_back_and_rejects_stale_participant_token(): void {
		global $wpdb;

		$admin = $this->seed_user_role( 'administrator' );
		list( $source, $old_occupied, $new_occupied, $target ) = array_map( fn(): int => $this->seed_post( 'draft', $admin ), range( 1, 4 ) );
		$group = $this->seed_post_group( array_combine( array( 'en', 'de' ), array( $source, $old_occupied ) ) );
		$this->set_post_language( $new_occupied, 'de' );
		$this->set_post_language( $target, null );
		$pending_before = After_Commit_Publications::pending_publications( $wpdb );

		$first = $this->link_post( $source, $target, 'de', array( 'confirmed' => false ) );
		$this->assert_rest_error( $first, 409, 'pwmlang_confirmation_required' );
		$first_token = $first->get_data()['data']['confirmation_token'];
		self::assertSame( array( 'replace_occupied_language' ), $first->get_data()['data']['effects'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $first_token );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		self::assertSame( '', get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
		self::assertSame( $pending_before, After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $old_occupied, $source ) ), pwmlang_get_post_translations( $source ) );

		$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $old_occupied ) );
		$wpdb->insert( $wpdb->prefix . 'pwmlang_post_translations', array_combine( array( 'group_id', 'post_id', 'language', 'created_at' ), array( $group, $new_occupied, 'de', current_time( 'mysql', true ) ) ) );
		( new Cache_Versions() )->bump( 'posts' );
		wp_cache_flush();

		$stale = $this->link_post( $source, $target, 'de', array( 'confirmation_token' => $first_token ) );
		$this->assert_rest_error( $stale, 409, 'pwmlang_confirmation_required' );
		$fresh_token = $stale->get_data()['data']['confirmation_token'];
		self::assertNotSame( $first_token, $fresh_token );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( $new_occupied, pwmlang_get_post_translations( $source )['de'] );

		$confirmed = $this->link_post( $source, $target, 'de', array( 'confirmation_token' => $fresh_token ) );
		self::assertSame( 200, $confirmed->get_status(), wp_json_encode( $confirmed->get_data() ) );
		self::assertSame( 'de', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $new_occupied ) );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $target, $source ) ), pwmlang_get_post_translations( $source ) );
		self::assertNotNull( get_post( $new_occupied ) );
	}

	public function test_post_link_group_conflict_rolls_back_new_source_membership(): void {
		global $wpdb;

		list( $source, $target ) = $this->seed_post_pair();
		$sibling                 = $this->seed_post();
		$this->seed_post_group( array_combine( array( 'en', 'de' ), array( $target, $sibling ) ) );
		$this->set_post_language( $source, 'en' );
		$this->seed_user_role( 'administrator' );
		$pending_before = After_Commit_Publications::pending_publications( $wpdb );

		$this->assert_rest_error( $this->link_post( $source, $target, 'de', array( 'confirmed' => true ) ), 409, 'pwmlang_group_conflict' );
		self::assertSame( 'en', pwmlang_get_post_language( $source ) );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source ) );
		self::assertSame( $pending_before, After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $sibling, $target ) ), pwmlang_get_post_translations( $target ) );
	}

	public function test_authoritative_post_authorization_serializes_a_concurrent_group_join(): void {
		global $wpdb;

		list( $source, $sibling ) = $this->seed_post_pair();
		$newcomer                 = $this->seed_post();
		$group                    = $this->seed_post_group( array_combine( array( 'de', 'en' ), array( $source, $sibling ) ) );
		$wpdb->query( 'COMMIT' );
		$languages = Test_Service_Factory::languages();
		$service   = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $languages->catalog, $languages->availability, new Cache_Versions(), $wpdb );
		$script    = dirname( __DIR__, 3 ) . '/helpers/concurrent-post-membership-worker.php';

		$this->with_temp_files(
			2,
			function ( string $ready_file, string $result_file ) use ( $wpdb, $service, $script, $source, $sibling, $newcomer, $group ): void {
				$worker  = null;
				$members = array();
				try {
					$service->unlink(
						$source,
						function ( array $authoritative ) use ( &$worker, &$members, $wpdb, $script, $newcomer, $group, $ready_file, $result_file ): bool {
							$members = $authoritative;
							$worker  = $this->start_worker( $script, array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix, 'barrier_replace', (string) $newcomer, $group, 'fr', $ready_file, $result_file, '-', '-' ) );
							$this->wait_for_file( $ready_file );
							$this->wait_for_mysql_lock_waiter( 'pwmlang_language_mutation_barrier' );
							return true;
						}
					);
					self::assertSame( array( $source, $sibling ), $members );
					self::assertIsArray( $worker );
					$completed = $this->finish_worker( $worker );
					$worker    = null;
					self::assertSame( 0, $completed['exit_code'], $completed['stderr'] );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC worker output file.
					$result = json_decode( (string) file_get_contents( $result_file ), true );
					self::assertArrayHasKey( 'error', $result, wp_json_encode( $result ) );
					self::assertNull( ( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->find_by_object( $newcomer ) );
				} finally {
					if ( is_array( $worker ) ) {
						$this->terminate_worker( $worker );
					}
					$wpdb->query( 'ROLLBACK' );
					After_Commit_Publications::discard_deferred( $wpdb );
					foreach ( array( $newcomer, $sibling, $source ) as $post_id ) {
						wp_delete_post( $post_id, true );
					}
					$wpdb->query( 'COMMIT' );
					After_Commit_Publications::discard_deferred( $wpdb );
					$wpdb->query( 'START TRANSACTION' );
				}
			}
		);
	}

	private function seed_user_role( string $role = 'administrator', bool $activate = true ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		if ( $activate ) {
			wp_set_current_user( $user_id );
		}
		return $user_id;
	}

	/** @param array<string, mixed> $extra Additional post args. */
	private function seed_post( string $status = 'publish', int $author = 0, string $title = '', string $type = 'post', array $extra = array() ): int {
		$args = array_merge( array_combine( array( 'post_status', 'post_type' ), array( $status, $type ) ), $extra );
		if ( 0 < $author ) {
			$args['post_author'] = $author;
		}
		if ( '' !== $title ) {
			$args['post_title'] = $title;
		}
		return self::factory()->post->create( $args );
	}

	/** @return array{int, int} */
	private function seed_post_pair( string $status = 'publish', int $author = 0 ): array {
		return array( $this->seed_post( $status, $author ), $this->seed_post( $status, $author ) );
	}

	private function assert_rest_error( WP_REST_Response $response, int $status, string $code = '' ): void {
		self::assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		if ( '' !== $code ) {
			self::assertSame( $code, $response->get_data()['code'] );
		}
	}

	/** @param array<string, mixed> $extra Additional link body fields. */
	private function link_post( int $source, int $target, string $language, array $extra = array() ): WP_REST_Response {
		return $this->rest_json( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link', array_merge( array_combine( array( 'target_id', 'language' ), array( $target, $language ) ), $extra ) );
	}

	/** @param array<string, mixed> $params Settings payload. */
	private function set_settings( array $params ): void {
		$response = $this->rest_json( 'POST', '/pwmlang/v1/settings', $params );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function assert_deferred_post_link_commit( int $source, int $target, string $language, callable $before_commit_assert ): void {
		global $wpdb;

		$hooks         = array( 'pwmlang_language_changed', 'pwmlang_translation_linked' );
		$response      = null;
		$before_commit = $this->record_actions(
			$hooks,
			function () use ( $source, $target, $language, &$response ): void {
				$response = $this->link_post( $source, $target, $language, array( 'confirmed' => true ) );
			}
		);
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( $language, pwmlang_get_post_language( $target ) );
		$before_commit_assert();
		self::assertSame( array(), $before_commit );

		$after_commit = $this->record_actions(
			$hooks,
			static function () use ( $wpdb ): void {
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				$wpdb->query( 'SET autocommit = 1' );
			}
		);
		self::assertCount( 1, array_filter( $after_commit, static fn( array $e ): bool => 'pwmlang_language_changed' === $e['hook'] && array( 'post', $target, '', $language, '' ) === $e['args'] ), wp_json_encode( $after_commit ) );
		self::assertCount( 1, array_filter( $after_commit, static fn( array $e ): bool => 'pwmlang_translation_linked' === $e['hook'] && 'post' === ( $e['args'][0] ?? '' ) && ( $e['args'][2] ?? 0 ) === $target && ( $e['args'][3] ?? '' ) === $language && '' === ( $e['args'][4] ?? '' ) ), wp_json_encode( $after_commit ) );
		self::assertCount( 1, array_filter( $after_commit, static fn( array $e ): bool => 'pwmlang_translation_linked' === $e['hook'] && 'post' === ( $e['args'][0] ?? '' ) && ( $e['args'][2] ?? 0 ) === $source && 'en' === ( $e['args'][3] ?? '' ) && '' === ( $e['args'][4] ?? '' ) ), wp_json_encode( $after_commit ) );
	}
}
