<?php
/**
 * REST permission integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Plugin;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/**
 * Verifies read and mutation permission boundaries.
 */
final class Rest_Permissions_Integration_Test extends WP_UnitTestCase {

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
		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		$settings['taxonomy_modes']  = array( 'category' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
		parent::tear_down();
	}

	public function test_public_reads_are_available_but_privileged_collections_are_not(): void {
		wp_set_current_user( 0 );
		self::assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/languages' ) )->get_status() );
		self::assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/context' ) )->get_status() );
		self::assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/settings' ) )->get_status() );
		$fields = new WP_REST_Request( 'GET', '/pwmlang/v1/fields' );
		$fields->set_query_params(
			array(
				'kind' => 'post',
				'type' => 'post',
			)
		);
		self::assertSame( 401, rest_do_request( $fields )->get_status() );
	}

	public function test_authenticated_settings_mutation_does_not_require_a_second_nonce_check(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_body_params(
			array(
				'action' => 'set_default',
				'code'   => 'de',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'de', $response->get_data()['default_language'] );
	}

	public function test_post_link_candidates_search_all_languages_and_unassigned_posts_without_disclosing_exclusions(): void {
		global $wpdb;

		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create( array( 'post_title' => 'Source article', 'post_author' => $administrator ) );
		$english       = self::factory()->post->create( array( 'post_title' => 'Candidate English', 'post_author' => $administrator ) );
		$german        = self::factory()->post->create( array( 'post_title' => 'Candidate German', 'post_author' => $administrator ) );
		$unassigned    = self::factory()->post->create( array( 'post_title' => 'Candidate Unassigned', 'post_author' => $administrator ) );
		$trash         = self::factory()->post->create( array( 'post_title' => 'Candidate Trash', 'post_status' => 'trash', 'post_author' => $administrator ) );
		$page          = self::factory()->post->create( array( 'post_title' => 'Candidate Page', 'post_type' => 'page', 'post_author' => $administrator ) );
		$group         = wp_generate_uuid4();
		foreach ( array( $source => 'en', $english => 'en', $german => 'de', $trash => 'de', $page => 'de' ) as $post_id => $language ) {
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
		}
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $source,
				'language'   => 'en',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );

		wp_set_current_user( $administrator );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source . '/candidates' );
		$request->set_query_params( array( 'search' => 'Candidate' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertSame( array( $english, $german, $unassigned ), wp_list_pluck( $data, 'id' ) );
		self::assertSame( array( 'en', 'de', '' ), wp_list_pluck( $data, 'language' ) );
		self::assertSame( array( 'EN', 'DE', '' ), wp_list_pluck( $data, 'language_name' ) );
		self::assertSame( array( false, false, false ), wp_list_pluck( $data, 'in_other_group' ) );

		$id_request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source . '/candidates' );
		$id_request->set_query_params( array( 'search' => (string) $german ) );
		$id_request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		self::assertSame( array( $german ), wp_list_pluck( rest_do_request( $id_request )->get_data(), 'id' ) );

		$without_nonce = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source . '/candidates' );
		$without_nonce->set_query_params( array( 'search' => 'Candidate' ) );
		self::assertSame( 200, rest_do_request( $without_nonce )->get_status() );
	}

	public function test_post_link_candidates_scan_past_inaccessible_matches_limit_results_and_project_other_groups(): void {
		global $wpdb;

		$author        = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_author  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create( array( 'post_title' => 'Source', 'post_status' => 'draft', 'post_author' => $author ) );
		$same_group    = self::factory()->post->create( array( 'post_title' => 'Candidate 000 same group', 'post_status' => 'draft', 'post_author' => $author ) );
		$group         = wp_generate_uuid4();
		foreach ( array( $source => 'de', $same_group => 'en' ) as $post_id => $language ) {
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
		( new Cache_Versions() )->bump( 'posts' );
		for ( $index = 1; $index <= 55; ++$index ) {
			self::factory()->post->create(
				array(
					'post_title'  => sprintf( 'Candidate %03d inaccessible', $index ),
					'post_status' => 'draft',
					'post_author' => $other_author,
				)
			);
		}
		$eligible = array();
		for ( $index = 100; $index < 125; ++$index ) {
			$eligible[] = self::factory()->post->create(
				array(
					'post_title'  => sprintf( 'Candidate %03d eligible', $index ),
					'post_status' => 'draft',
					'post_author' => $author,
				)
			);
		}
		$other_group_candidate = $eligible[0];
		$other_group           = wp_generate_uuid4();
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $other_group,
				'post_id'    => $other_group_candidate,
				'language'   => 'en',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$inaccessible_group_candidate = $eligible[1];
		$inaccessible_group_member    = self::factory()->post->create(
			array(
				'post_title'  => 'Unrelated inaccessible group member',
				'post_status' => 'draft',
				'post_author' => $other_author,
			)
		);
		$inaccessible_group = wp_generate_uuid4();
		foreach ( array( $inaccessible_group_candidate => 'de', $inaccessible_group_member => 'en' ) as $post_id => $language ) {
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $inaccessible_group,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}
		( new Cache_Versions() )->bump( 'posts' );

		wp_set_current_user( $author );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source . '/candidates' );
		$request->set_query_params( array( 'search' => 'Candidate' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertCount( 20, $data );
		$expected = array_values( array_slice( array_diff( $eligible, array( $inaccessible_group_candidate ) ), 0, 20 ) );
		self::assertSame( $expected, wp_list_pluck( $data, 'id' ) );
		self::assertTrue( $data[0]['in_other_group'] );
		self::assertNotContains( $same_group, wp_list_pluck( $data, 'id' ) );
	}

	public function test_translation_lookup_does_not_disclose_unreadable_draft_siblings(): void {
		global $wpdb;

		$public  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$trash   = self::factory()->post->create( array( 'post_status' => 'trash' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $public ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $draft ) );
		$group = wp_generate_uuid4();
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $public,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $draft,
				'language'   => 'en',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );
		wp_set_current_user( 0 );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $public ) );
		self::assertSame( 200, $response->get_status() );
		self::assertNotContains( $draft, wp_list_pluck( $response->get_data()['translations'], 'id' ) );
		self::assertFalse( $response->get_data()['translations'][0]['editable'] );
		self::assertNull( $response->get_data()['translations'][0]['edit_url'] );
		self::assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $private ) )->get_status() );
		self::assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $trash ) )->get_status() );
	}

	public function test_editor_context_reads_an_exact_editable_inactive_post_without_public_disclosure(): void {
		global $wpdb;

		$languages = Test_Service_Factory::languages();
		$languages->set_default( 'de' );
		$this->enable_post_translations();
		$source   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$inactive = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $inactive ) );
		clean_post_cache( $source );
		clean_post_cache( $inactive );
		$group = wp_generate_uuid4();
		foreach ( array(
			'de' => $source,
			'en' => $inactive,
		) as $language => $post_id ) {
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
		( new Cache_Versions() )->bump( 'posts' );
		$languages->activate( 'en', false );

		wp_set_current_user( 0 );
		self::assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $inactive ) )->get_status() );
		$public = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source ) );
		self::assertSame( array( $source ), wp_list_pluck( $public->get_data()['translations'], 'id' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$editor = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $inactive );
		$editor->set_query_params( array( 'context' => 'edit' ) );
		$editor->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $editor );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'en', $response->get_data()['language'] );
		self::assertEqualsCanonicalizing( array( $source, $inactive ), wp_list_pluck( $response->get_data()['translations'], 'id' ) );
		self::assertNotEmpty( wp_list_pluck( $response->get_data()['translations'], 'edit_url' ) );
	}

	public function test_editor_context_reserves_a_trashed_member_language_without_disclosing_its_post_id(): void {
		global $wpdb;

		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create(
			array(
				'post_author' => $administrator,
				'post_status' => 'draft',
			)
		);
		$trashed       = self::factory()->post->create(
			array(
				'post_author' => $administrator,
				'post_status' => 'trash',
			)
		);
		$group         = wp_generate_uuid4();
		foreach (
			array(
				'de' => $source,
				'en' => $trashed,
			) as $language => $post_id
		) {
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
			clean_post_cache( $post_id );
		}
		( new Cache_Versions() )->bump( 'posts' );

		wp_set_current_user( $administrator );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		self::assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		self::assertSame( array( 'de', 'en' ), wp_list_pluck( $data['members'], 'language' ) );
		self::assertSame( array( 'active_editable', 'trashed' ), wp_list_pluck( $data['members'], 'state' ) );
		self::assertArrayNotHasKey( 'id', $data['members'][1] );
		self::assertSame( array( $source ), wp_list_pluck( $data['translations'], 'id' ) );
	}

	public function test_editor_context_reports_stale_members_without_disclosing_the_missing_id(): void {
		global $wpdb;

		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create( array( 'post_author' => $administrator ) );
		$stale         = self::factory()->post->create( array( 'post_author' => $administrator ) );
		$group         = wp_generate_uuid4();
		foreach (
			array(
				'de' => $source,
				'en' => $stale,
			) as $language => $post_id
		) {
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
		$wpdb->delete( $wpdb->posts, array( 'ID' => $stale ) );
		clean_post_cache( $stale );
		( new Cache_Versions() )->bump( 'posts' );

		wp_set_current_user( $administrator );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $source );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$data = rest_do_request( $request )->get_data();

		self::assertSame( 'stale_missing_object', $data['members'][1]['state'] );
		self::assertArrayNotHasKey( 'id', $data['members'][1] );
	}

	public function test_trashed_post_cannot_create_or_mutate_translations_until_restored(): void {
		global $wpdb;

		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create(
			array(
				'post_author' => $administrator,
				'post_status' => 'trash',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		clean_post_cache( $source );
		wp_set_current_user( $administrator );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'en' ) );
		self::assertSame( 404, rest_do_request( $request )->get_status() );
		$language_request = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/post/' . $source . '/language' );
		$language_request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$language_request->set_body_params( array( 'language' => 'en' ) );
		self::assertSame( 404, rest_do_request( $language_request )->get_status() );

		wp_untrash_post( $source );
		clean_post_cache( $source );
		self::assertSame( 201, rest_do_request( $request )->get_status() );
	}

	public function test_editor_context_includes_visible_noneditable_siblings_without_disclosing_private_or_inactive_members(): void {
		global $wpdb;

		$languages = Test_Service_Factory::languages();
		$languages->set_default( 'de' );
		foreach ( array( 'fr', 'it' ) as $position => $code ) {
			$languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_' . strtoupper( $code ),
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position + 2,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->enable_post_translations();
		$languages->activate( 'it', false );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$posts  = array(
			'de' => self::factory()->post->create(
				array(
					'post_author' => $author,
					'post_status' => 'draft',
				)
			),
			'en' => self::factory()->post->create(
				array(
					'post_author' => $other,
					'post_status' => 'publish',
				)
			),
			'fr' => self::factory()->post->create(
				array(
					'post_author' => $other,
					'post_status' => 'private',
				)
			),
			'it' => self::factory()->post->create(
				array(
					'post_author' => $other,
					'post_status' => 'publish',
				)
			),
		);
		$group  = wp_generate_uuid4();
		foreach ( $posts as $language => $post_id ) {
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
			clean_post_cache( $post_id );
		}
		( new Cache_Versions() )->bump( 'posts' );

		wp_set_current_user( $author );
		$request = new WP_REST_Request( 'GET', '/pwmlang/v1/translations/post/' . $posts['de'] );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response  = rest_do_request( $request );
		$resources = $response->get_data()['translations'];
		$members   = $response->get_data()['members'];
		$ids       = wp_list_pluck( $resources, 'id' );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertContains( $posts['de'], $ids );
		self::assertContains( $posts['en'], $ids );
		self::assertNotContains( $posts['fr'], $ids );
		self::assertNotContains( $posts['it'], $ids );
		self::assertSame(
			array(
				'de' => 'active_editable',
				'en' => 'active_viewable',
				'fr' => 'occupied_hidden',
				'it' => 'occupied_hidden',
			),
			array_column( $members, 'state', 'language' )
		);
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

		$author       = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_author = self::factory()->user->create( array( 'role' => 'author' ) );
		$source       = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		$sibling      = self::factory()->post->create(
			array(
				'post_author' => $other_author,
				'post_status' => 'draft',
			)
		);
		$group        = wp_generate_uuid4();
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $sibling ) );
		foreach ( array(
			'de' => $source,
			'en' => $sibling,
		) as $language => $post_id ) {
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
		( new Cache_Versions() )->bump( 'posts' );
		wp_set_current_user( $author );
		$request = new WP_REST_Request( 'DELETE', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );

		self::assertSame( 403, $response->get_status() );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		self::assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_id = %s', $wpdb->prefix . 'pwmlang_post_translations', $group ) ) );
	}

	public function test_term_creation_requires_mapped_manage_and_edit_term_capabilities(): void {
		global $wpdb;
		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/terms/' . $term . '/create' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'language' => 'en',
				'taxonomy' => 'category',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 404, $response->get_status() );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
	}

	public function test_translation_create_routes_hide_inaccessible_and_nonexistent_sources_identically(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$user  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post  = self::factory()->post->create( array( 'post_author' => $owner ) );
		$term  = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		wp_set_current_user( $user );

		foreach (
			array(
				'post' => array( $post, 99999991 ),
				'term' => array( $term, 99999992 ),
			) as $kind => $ids
		) {
			$responses = array();
			foreach ( $ids as $id ) {
				$route   = 'post' === $kind ? '/translations/posts/' : '/translations/terms/';
				$request = new WP_REST_Request( 'POST', '/pwmlang/v1' . $route . $id . '/create' );
				$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
				$params = array( 'language' => 'en' );
				if ( 'term' === $kind ) {
					$params['taxonomy'] = 'category';
				}
				$request->set_body_params( $params );
				$responses[] = rest_do_request( $request );
			}
			self::assertSame( 404, $responses[0]->get_status() );
			self::assertSame( 404, $responses[1]->get_status() );
			self::assertSame( $responses[0]->get_data(), $responses[1]->get_data() );
		}
	}

	public function test_post_creation_requires_the_target_types_mapped_create_capability(): void {
		register_post_type(
			'pwmlang_book',
			array(
				'public'          => true,
				'show_in_rest'    => true,
				'show_ui'         => true,
				'supports'        => array( 'editor' ),
				'capability_type' => array( 'pwmlang_book', 'pwmlang_books' ),
				'map_meta_cap'    => true,
				'capabilities'    => array( 'create_posts' => 'create_pwmlang_books' ),
			)
		);
		$settings                                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes']['pwmlang_book'] = 'linked';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$user        = self::factory()->user->create( array( 'role' => 'author' ) );
		$user_object = get_user_by( 'id', $user );
		$user_object->add_cap( 'edit_pwmlang_books' );
		$user_object->add_cap( 'edit_published_pwmlang_books' );
		$source = self::factory()->post->create(
			array(
				'post_type'   => 'pwmlang_book',
				'post_status' => 'draft',
				'post_author' => $user,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		wp_set_current_user( $user );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source . '/create' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'en' ) );
		$response = rest_do_request( $request );

		self::assertSame( 403, $response->get_status() );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		unregister_post_type( 'pwmlang_book' );
	}

	public function test_post_creation_does_not_disclose_an_existing_unreadable_translation(): void {
		global $wpdb;

		$this->enable_post_translations();
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$source = self::factory()->post->create( array( 'post_author' => $user ) );
		$target = self::factory()->post->create(
			array(
				'post_author' => $other,
				'post_status' => 'draft',
			)
		);
		$group  = wp_generate_uuid4();
		foreach ( array(
			'de' => $source,
			'en' => $target,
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
		( new Cache_Versions() )->bump( 'posts' );
		wp_set_current_user( $user );

		$response = $this->create_post_translation_request( $source );

		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		self::assertArrayNotHasKey( 'id', $response->get_data() );
	}

	public function test_post_creation_race_does_not_disclose_an_unreadable_winner(): void {
		global $wpdb;

		$this->enable_post_translations();
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$source = self::factory()->post->create( array( 'post_author' => $user ) );
		$winner = self::factory()->post->create(
			array(
				'post_author' => $other,
				'post_status' => 'draft',
			)
		);
		$group  = wp_generate_uuid4();
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $winner ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $source,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );
		$joined = false;
		$race   = static function ( int $post_id ) use ( $wpdb, $winner, $group, &$joined ): void {
			if ( $joined || $post_id === $winner ) {
				return;
			}
			$joined = true;
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group,
					'post_id'    => $winner,
					'language'   => 'en',
					'created_at' => current_time( 'mysql', true ),
				)
			);
			( new Cache_Versions() )->bump( 'posts' );
		};
		add_action( 'wp_insert_post', $race, 1, 1 );
		wp_set_current_user( $user );
		try {
			$response = $this->create_post_translation_request( $source );
		} finally {
			remove_action( 'wp_insert_post', $race, 1 );
		}

		self::assertTrue( $joined );
		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		self::assertArrayNotHasKey( 'id', $response->get_data() );
	}

	public function test_all_language_context_accepts_an_applicable_page_edit_capability_without_edit_posts(): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'page' => 'linked' );
		$settings['taxonomy_modes']  = array();
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$role = add_role(
			'pwmlang_page_editor',
			'Page editor',
			array(
				'read'       => true,
				'edit_pages' => true,
			)
		);
		self::assertNotNull( $role );
		$user = self::factory()->user->create( array( 'role' => 'pwmlang_page_editor' ) );
		wp_set_current_user( $user );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/context' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'all' ) );
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertTrue( $response->get_data()['all_languages'] );
		self::assertSame( 'allowed', pwmlang_with_all_languages( static fn(): string => 'allowed' ) );
		remove_role( 'pwmlang_page_editor' );
	}

	public function test_all_language_context_rejects_a_logged_in_user_without_applicable_content_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/context' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'all' ) );
		$response = rest_do_request( $request );

		self::assertSame( 403, $response->get_status() );
		self::assertNull( pwmlang_with_all_languages( static fn(): string => 'forbidden' ) );
	}

	public function test_post_link_runs_safe_language_change_and_remaps_comments(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		$settings['taxonomy_modes']  = array();
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$target = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $target ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => wp_generate_uuid4(),
				'post_id'    => $source,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $target ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$events = array();
		$listen = static function () use ( &$events ): void {
			$events[] = current_action();
		};
		add_action( 'pwmlang_language_changed', $listen, 10, 5 );
		add_action( 'pwmlang_translation_linked', $listen, 10, 5 );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'en',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );
		self::assertSame( 'en', pwmlang_get_comment_language( $comment ) );
		self::assertSame( $target, pwmlang_get_post_translations( $source )['en'] );
		self::assertContains( 'pwmlang_language_changed', $events );
		self::assertContains( 'pwmlang_translation_linked', $events );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		remove_action( 'pwmlang_language_changed', $listen, 10 );
		remove_action( 'pwmlang_translation_linked', $listen, 10 );
		wp_delete_comment( $comment, true );
		wp_delete_post( $target, true );
		wp_delete_post( $source, true );
		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_post_link_changes_and_groups_compatible_direct_language_rows(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $target ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'en',
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );
		self::assertSame(
			array(
				'de' => $source,
				'en' => $target,
			),
			pwmlang_get_post_translations( $source )
		);
	}

	public function test_post_link_groups_compatible_standalone_posts_created_by_public_language_writes(): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		$source = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$target = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertTrue( pwmlang_set_post_language( $source, 'en' ) );
		self::assertTrue( pwmlang_set_post_language( $target, 'de' ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'de',
				'confirmed' => false,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame(
			array(
				'de' => $target,
				'en' => $source,
			),
			pwmlang_get_post_translations( $source )
		);
	}

	public function test_post_link_assigns_and_groups_an_unassigned_target(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_default_language( 'en' );
		$this->set_post_type_mode( 'post', 'integrated' );
		$target  = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$term_en = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$term_de = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		self::assertTrue( pwmlang_set_term_language( $term_en, 'category', 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $term_de, 'category', 'de' ) );
		$term_link = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/term/' . $term_en . '/link' );
		$term_link->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$term_link->set_body_params(
			array(
				'taxonomy'  => 'category',
				'target_id' => $term_de,
				'language'  => 'de',
				'confirmed' => true,
			)
		);
		$term_response = rest_do_request( $term_link );
		self::assertSame( 200, $term_response->get_status(), wp_json_encode( $term_response->get_data() ) );
		self::assertIsArray( wp_set_object_terms( $target, array( $term_en ), 'category' ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $target ) );
		self::assertSame( '', pwmlang_get_comment_language( $comment ) );
		$this->set_post_type_mode( 'post', 'linked' );
		$source = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		$events = array();
		$listen = static function ( mixed ...$arguments ) use ( &$events ): void {
			$events[] = array_merge( array( current_action() ), $arguments );
		};
		add_action( 'pwmlang_language_changed', $listen, 10, 5 );
		add_action( 'pwmlang_translation_linked', $listen, 10, 5 );

		try {
			$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_body_params(
				array(
					'target_id' => $target,
					'language'  => 'de',
					'confirmed' => true,
				)
			);
			$response = rest_do_request( $request );

			self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			self::assertSame( 'de', pwmlang_get_post_language( $target ) );
			self::assertSame(
				array(
					'de' => $target,
					'en' => $source,
				),
				pwmlang_get_post_translations( $source )
			);
			self::assertIsArray( get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
			self::assertSame( '', pwmlang_get_comment_language( $comment ) );
			self::assertSame( array( $term_en ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );
			self::assertSame( array(), $events );

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			wp_cache_delete( $target, 'post_meta' );
			self::assertSame( '', get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
			self::assertSame( 'de', pwmlang_get_comment_language( $comment ) );
			self::assertSame( array( $term_de ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );
			$this->assert_exact_post_link_events( $events, $source, $target, 'de' );
		} finally {
			remove_action( 'pwmlang_language_changed', $listen, 10 );
			remove_action( 'pwmlang_translation_linked', $listen, 10 );
			wp_delete_comment( $comment, true );
			wp_delete_post( $target, true );
			wp_delete_post( $source, true );
			wp_delete_term( $term_en, 'category' );
			wp_delete_term( $term_de, 'category' );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_post_link_assigns_and_groups_an_unassigned_attachment_target(): void {
		global $wpdb;

		$previous_settings        = get_option( Test_Language_Runtime::OPTION, false );
		$previous_jobs            = get_option( Job_Store::OPTION, false );
		$previous_default         = pwmlang_get_default_language();
		$previous_post_mode       = pwmlang_get_post_type_mode( 'post' );
		$previous_attachment_mode = pwmlang_get_post_type_mode( 'attachment' );
		$target                   = 0;
		$source                   = 0;
		$events                   = array();
		$listen                   = static function ( mixed ...$arguments ) use ( &$events ): void {
			$events[] = array_merge( array( current_action() ), $arguments );
		};
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		try {
			// Match the provider contract: linked attachment support is durably configured before this request transaction.
			$this->set_default_language( 'en' );
			$this->set_post_type_mode( 'post', 'linked' );
			$this->set_post_type_mode( 'attachment', 'linked' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );

			$this->set_post_type_mode( 'attachment', 'integrated' );
			$target = self::factory()->post->create(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image/jpeg',
				)
			);
			$this->set_default_language( 'en' );
			$this->set_post_type_mode( 'post', 'linked' );
			$this->set_post_type_mode( 'attachment', 'linked' );
			$source = self::factory()->post->create(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image/jpeg',
				)
			);
			self::assertSame( 'en', pwmlang_get_post_language( $source ) );
			self::assertSame( array(), pwmlang_get_post_translations( $source ) );
			self::assertSame( '', pwmlang_get_post_language( $target ) );
			self::assertSame( array(), pwmlang_get_post_translations( $target ) );
			add_action( 'pwmlang_language_changed', $listen, 10, 5 );
			add_action( 'pwmlang_translation_linked', $listen, 10, 5 );

			$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_body_params(
				array(
					'target_id' => $target,
					'language'  => 'de',
					'confirmed' => true,
				)
			);
			$response = rest_do_request( $request );

			$diagnostic = 200 === $response->get_status()
			? ''
			: $this->diagnose_post_replacement_failure( $source, $target, 'de' );
			self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) . $diagnostic );
			self::assertSame( 'de', pwmlang_get_post_language( $target ) );
			self::assertSame( $target, pwmlang_get_post_translations( $source )['de'] );
			self::assertSame( array(), $events );

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			$this->assert_exact_post_link_events( $events, $source, $target, 'de' );
		} finally {
			remove_action( 'pwmlang_language_changed', $listen, 10 );
			remove_action( 'pwmlang_translation_linked', $listen, 10 );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			if ( 0 < $target ) {
				wp_delete_post( $target, true );
			}
			if ( 0 < $source ) {
				wp_delete_post( $source, true );
			}
			try {
				$this->restore_option_snapshot( Test_Language_Runtime::OPTION, $previous_settings );
				$this->restore_option_snapshot( Job_Store::OPTION, $previous_jobs );
				\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( $previous_default, pwmlang_get_default_language() );
				self::assertSame( $previous_post_mode, pwmlang_get_post_type_mode( 'post' ) );
				self::assertSame( $previous_attachment_mode, pwmlang_get_post_type_mode( 'attachment' ) );
			} finally {
				$wpdb->query( 'SET autocommit = 0' );
				$wpdb->query( 'START TRANSACTION' );
			}
		}
	}

	public function test_post_link_rejects_a_malformed_existing_target_language_without_mutation(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'zz' ), array( 'ID' => $target ) );
		clean_post_cache( $source );
		clean_post_cache( $target );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pending_before = \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'de',
				'confirmed' => true,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_invalid_assignment', $response->get_data()['code'] );
		self::assertSame( 'zz', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		self::assertSame( $pending_before, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
	}

	public function test_post_link_rejects_an_unregistered_requested_language_without_mutation(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $target ) );
		clean_post_cache( $source );
		clean_post_cache( $target );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'fr',
				'confirmed' => true,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_invalid_language', $response->get_data()['code'] );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source ) );
	}

	public function test_post_link_confirmation_failure_rolls_back_unassigned_target_preparation(): void {
		global $wpdb;

		$source   = self::factory()->post->create();
		$occupied = self::factory()->post->create();
		$target   = self::factory()->post->create();
		$group    = wp_generate_uuid4();
		foreach (
			array(
				'en' => $source,
				'de' => $occupied,
			) as $language => $post_id
		) {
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
		( new Cache_Versions() )->bump( 'posts' );
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $target ) );
		clean_post_cache( $source );
		clean_post_cache( $occupied );
		clean_post_cache( $target );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pending_before = \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'de',
				'confirmed' => false,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_confirmation_required', $response->get_data()['code'] );
		self::assertSame( array( 'replace_occupied_language' ), $response->get_data()['data']['effects'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $response->get_data()['data']['confirmation_token'] );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
		self::assertSame( '', get_post_meta( $target, Pending_Remapping_Migrator::META_KEY, true ) );
		self::assertSame( $pending_before, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame(
			array(
				'de' => $occupied,
				'en' => $source,
			),
			pwmlang_get_post_translations( $source )
		);

		$request['confirmation_token'] = $response->get_data()['data']['confirmation_token'];
		$response             = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'de', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $occupied ) );
		self::assertSame(
			array(
				'de' => $target,
				'en' => $source,
			),
			pwmlang_get_post_translations( $source )
		);
	}

	public function test_post_link_rejects_a_confirmation_token_when_the_occupied_participant_changes(): void {
		global $wpdb;

		$administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$source        = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $administrator ) );
		$old_occupied  = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $administrator ) );
		$new_occupied  = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $administrator ) );
		$target        = self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $administrator ) );
		$group         = wp_generate_uuid4();
		foreach ( array( $source => 'en', $old_occupied => 'de' ) as $post_id => $language ) {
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
		( new Cache_Versions() )->bump( 'posts' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $new_occupied ) );
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $target ) );
		wp_set_current_user( $administrator );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'target_id' => $target, 'language' => 'de' ) );
		$first       = rest_do_request( $request );
		$first_token = $first->get_data()['data']['confirmation_token'];
		self::assertSame( 409, $first->get_status() );

		$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $old_occupied ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $new_occupied,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );
		wp_cache_flush();

		$request['confirmation_token'] = $first_token;
		$stale                         = rest_do_request( $request );
		self::assertSame( 409, $stale->get_status(), wp_json_encode( $stale->get_data() ) );
		self::assertSame( 'pwmlang_confirmation_required', $stale->get_data()['code'] );
		self::assertNotSame( $first_token, $stale->get_data()['data']['confirmation_token'] );
		self::assertSame( '', pwmlang_get_post_language( $target ) );
		self::assertSame( $new_occupied, pwmlang_get_post_translations( $source )['de'] );

		$request['confirmation_token'] = $stale->get_data()['data']['confirmation_token'];
		$confirmed                     = rest_do_request( $request );
		self::assertSame( 200, $confirmed->get_status(), wp_json_encode( $confirmed->get_data() ) );
		self::assertSame( $target, pwmlang_get_post_translations( $source )['de'] );
		self::assertNotNull( get_post( $new_occupied ) );
	}

	public function test_post_link_group_conflict_rolls_back_new_source_membership(): void {
		global $wpdb;

		$source   = self::factory()->post->create();
		$target   = self::factory()->post->create();
		$sibling  = self::factory()->post->create();
		$group_id = wp_generate_uuid4();
		foreach (
			array(
				'en' => $target,
				'de' => $sibling,
			) as $language => $post_id
		) {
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
		}
		( new Cache_Versions() )->bump( 'posts' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $source ) );
		clean_post_cache( $source );
		clean_post_cache( $target );
		clean_post_cache( $sibling );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pending_before = \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb );

		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'de',
				'confirmed' => true,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_group_conflict', $response->get_data()['code'] );
		self::assertSame( 'en', pwmlang_get_post_language( $source ) );
		self::assertSame( 'en', pwmlang_get_post_language( $target ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source ) );
		self::assertSame( $pending_before, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame(
			array(
				'de' => $sibling,
				'en' => $target,
			),
			pwmlang_get_post_translations( $target )
		);
	}

	public function test_post_link_rejects_a_target_from_another_post_type_without_mutation(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array(
			'post' => 'linked',
			'page' => 'linked',
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		$source = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$target = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $target ) );
		clean_post_cache( $source );
		clean_post_cache( $target );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => wp_generate_uuid4(),
				'post_id'    => $source,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		( new Cache_Versions() )->bump( 'posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target,
				'language'  => 'en',
			)
		);

		$response = rest_do_request( $request );

		self::assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_invalid_assignment', $response->get_data()['code'] );
		self::assertSame( 'de', pwmlang_get_post_language( $target ) );
		self::assertSame( array( 'de' => $source ), pwmlang_get_post_translations( $source ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target ) );
	}

	public function test_post_language_mutation_hides_nonexistent_and_inaccessible_posts_before_lookup(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = self::factory()->post->create( array( 'post_author' => $other ) );
		wp_set_current_user( $author );

		$responses = array();
		foreach ( array( $post, 99999999 ) as $post_id ) {
			$request = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/post/' . $post_id . '/language' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_body_params( array( 'language' => 'en' ) );
			$responses[] = rest_do_request( $request );
		}

		self::assertSame( 404, $responses[0]->get_status() );
		self::assertSame( 404, $responses[1]->get_status() );
		self::assertSame( $responses[0]->get_data(), $responses[1]->get_data() );
	}

	public function test_term_language_mutation_uses_stable_validation_and_permission_errors(): void {
		$term = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$forbidden = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/term/' . $term . '/language' );
		$forbidden->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$forbidden->set_body_params(
			array(
				'taxonomy' => 'category',
				'language' => 'en',
			)
		);
		$response = rest_do_request( $forbidden );
		self::assertSame( 404, $response->get_status() );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$invalid = new WP_REST_Request( 'POST', '/pwmlang/v1/objects/term/' . $term . '/language' );
		$invalid->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$invalid->set_body_params(
			array(
				'taxonomy' => 'category',
				'language' => 'fr',
			)
		);
		$response = rest_do_request( $invalid );
		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'pwmlang_invalid_language', $response->get_data()['code'] );
	}

	public function test_authoritative_post_authorization_serializes_a_concurrent_group_join(): void {
		global $wpdb;

		$source   = self::factory()->post->create();
		$sibling  = self::factory()->post->create();
		$newcomer = self::factory()->post->create();
		$group    = wp_generate_uuid4();
		foreach ( array(
			'de' => $source,
			'en' => $sibling,
		) as $language => $post_id ) {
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
		( new Cache_Versions() )->bump( 'posts' );
		$wpdb->query( 'COMMIT' );
		$languages   = Test_Service_Factory::languages();
		$service     = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$languages->catalog,
			$languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$ready_file  = tempnam( sys_get_temp_dir(), 'pwml-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwml-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );
		$worker  = null;
		$members = array();
		try {
			$service->unlink(
				$source,
				function ( array $authoritative ) use ( &$worker, &$members, $newcomer, $group, $ready_file, $result_file ): bool {
					$members = $authoritative;
					$worker  = $this->start_membership_worker( $newcomer, $group, 'fr', $ready_file, $result_file );
					$this->wait_for_file( $ready_file, $worker );
					usleep( 100000 );

					return true;
				}
			);
			self::assertSame( array( $source, $sibling ), $members );
			self::assertIsArray( $worker );
			$this->finish_worker( $worker );
			$result = json_decode( (string) file_get_contents( $result_file ), true );
			self::assertArrayHasKey( 'error', $result, wp_json_encode( $result ) );
			self::assertNull( ( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->find_by_object( $newcomer ) );
		} finally {
			foreach ( array( $newcomer, $sibling, $source ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			foreach ( array( $ready_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function create_post_translation_request( int $source_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source_id . '/create' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'en' ) );

		return rest_do_request( $request );
	}

	private function enable_post_translations(): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
	}

	private function set_post_type_mode( string $post_type, string $mode ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'action'      => 'set_post_type_mode',
				'object_type' => $post_type,
				'mode'        => $mode,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/** @param array<int,array<int,mixed>> $events */
	private function assert_exact_post_link_events( array $events, int $source_id, int $target_id, string $language ): void {
		$language_events = array_filter(
			$events,
			static fn( array $event ): bool => array( 'pwmlang_language_changed', 'post', $target_id, '', $language, '' ) === $event
		);
		$target_links    = array_filter(
			$events,
			static fn( array $event ): bool => 'pwmlang_translation_linked' === ( $event[0] ?? '' )
				&& 'post' === ( $event[1] ?? '' )
				&& ( $event[3] ?? 0 ) === $target_id
				&& ( $event[4] ?? '' ) === $language
				&& '' === ( $event[5] ?? '' )
		);
		$source_links    = array_filter(
			$events,
			static fn( array $event ): bool => 'pwmlang_translation_linked' === ( $event[0] ?? '' )
				&& 'post' === ( $event[1] ?? '' )
				&& ( $event[3] ?? 0 ) === $source_id
				&& 'en' === ( $event[4] ?? '' )
				&& '' === ( $event[5] ?? '' )
		);

		self::assertCount( 1, $language_events, wp_json_encode( $events ) );
		self::assertCount( 1, $target_links, wp_json_encode( $events ) );
		self::assertCount( 1, $source_links, wp_json_encode( $events ) );
	}

	private function restore_option_snapshot( string $option, mixed $value ): void {
		if ( false === $value ) {
			delete_option( $option );
			return;
		}

		update_option( $option, $value, false );
	}

	private function set_default_language( string $language ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'action' => 'set_default',
				'code'   => $language,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function diagnose_post_replacement_failure( int $source_id, int $target_id, string $language ): string {
		$plugin = Plugin::initialized();
		if ( null === $plugin ) {
			return ' [diagnostic: runtime unavailable]';
		}
		$reflection = new ReflectionObject( $plugin );
		$runtime    = $reflection->getProperty( 'runtime' )->getValue( $plugin );
		foreach ( $runtime->service_groups as $group ) {
			foreach ( $group->services() as $service ) {
				if ( ! $service instanceof Post_Translations ) {
					continue;
				}
				try {
					$service->coordinated_replace(
						$source_id,
						$target_id,
						$language,
						true,
						static fn(): bool => true,
						static fn(): bool => true
					);

					return ' [diagnostic: direct coordinated replacement succeeded]';
				} catch ( Throwable $error ) {
					$failures = array();
					do {
						$failures[] = get_class( $error ) . ': ' . $error->getMessage();
						$error      = $error->getPrevious();
					} while ( $error instanceof Throwable );

					return ' [diagnostic: ' . implode( ' <- ', $failures ) . ']';
				}
			}
		}

		return ' [diagnostic: translation service unavailable]';
	}

	/** @return array{process:resource,pipes:array<int,resource>} */
	private function start_membership_worker( int $post_id, string $group, string $language, string $ready, string $result ): array {
		global $wpdb;
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-post-membership-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			'barrier_replace',
			(string) $post_id,
			$group,
			$language,
			$ready,
			$result,
			'-',
			'-',
		);
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		fclose( $pipes[0] );

		return array(
			'process' => $process,
			'pipes'   => $pipes,
		);
	}

	/** @param array{process:resource,pipes:array<int,resource>} $worker */
	private function wait_for_file( string $file, array $worker ): void {
		$deadline = microtime( true ) + 5;
		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			if ( ! proc_get_status( $worker['process'] )['running'] ) {
				self::fail( stream_get_contents( $worker['pipes'][2] ) );
			}
			usleep( 20000 );
		}
		self::assertFileExists( $file );
	}

	/** @param array{process:resource,pipes:array<int,resource>} $worker */
	private function finish_worker( array $worker ): void {
		$deadline = microtime( true ) + 10;
		while ( proc_get_status( $worker['process'] )['running'] && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		foreach ( $worker['pipes'] as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		self::assertSame( 0, proc_close( $worker['process'] ) );
	}
}
