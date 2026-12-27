<?php
/**
 * Term assignment and translation creation tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use PressWOW\MultiLanguage\Query\Term_Query_Filter;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;

/**
 * Verifies same-language validation and target-language remapping.
 */
final class Term_Assignment_Integration_Test extends Term_Test_Case {

	private ?Term_Query_Filter $term_query_filter = null;

	public function tear_down(): void {
		if ( null !== $this->term_query_filter ) {
			remove_action( 'pre_get_terms', array( $this->term_query_filter, 'prepare_query' ), 1 );
			remove_filter( 'terms_clauses', array( $this->term_query_filter, 'filter_clauses' ), 10 );
			$this->term_query_filter = null;
		}

		parent::tear_down();
	}

	public function test_reusable_policy_validates_without_the_hook_boundary(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'Policy English', 'category', 'en' );
		$german  = $this->insert_term( 'Policy German', 'category', 'de' );

		self::assertTrue( $this->assignments->validate( $post_id, array( $english['term_id'] ), 'category' ) );
		$result = $this->assignments->validate( $post_id, array( $german['term_id'] ), 'category' );
		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_language_mismatch', $result->get_error_code() );
	}

	public function test_term_translation_created_event_uses_public_ids_and_taxonomy(): void {
		global $wpdb;

		$source = $this->insert_term( 'Created event source', 'category', 'de' );
		$events = array();
		$listen = static function ( string $kind, int $from, int $to, string $language, string $taxonomy ) use ( &$events ): void {
			$events[] = compact( 'kind', 'from', 'to', 'language', 'taxonomy' );
		};
		add_action( 'pwmlang_translation_created', $listen, 10, 5 );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		try {
			$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
			self::assertIsInt( $target_tt );
			if ( ( new \PressWOW\MultiLanguage\Database\Transaction( $wpdb ) )->is_active() ) {
				$wpdb->query( 'COMMIT' );
			}
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$target = $this->term_by_taxonomy_id( $target_tt, 'category' );
			self::assertSame(
				array(
					array(
						'kind'     => 'term',
						'from'     => $source['term_id'],
						'to'       => $target->term_id,
						'language' => 'en',
						'taxonomy' => 'category',
					),
				),
				$events
			);
			wp_delete_term( $target->term_id, 'category' );
			wp_delete_term( $source['term_id'], 'category' );
		} finally {
			remove_action( 'pwmlang_translation_created', $listen, 10 );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_gutenberg_rest_create_rejects_terms_outside_the_explicit_new_post_language(): void {
		global $wpdb;

		$german = $this->insert_term( 'REST create German', 'category', 'de' );
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post'" );

		$this->assignments->register_rest_validation();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_param( 'title', 'Rejected REST creation' );
		$request->set_param( 'status', 'draft' );
		$request->set_param( 'pwmlang_language', 'en' );
		$request->set_param( 'categories', array( $german['term_id'] ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_term_language_mismatch', $response->get_data()['code'] ?? '' );
		self::assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post'" ) );
	}

	public function test_gutenberg_rest_create_assigns_terms_and_persists_the_explicit_new_post_language(): void {
		global $wpdb;

		$english = $this->insert_term( 'REST create English', 'category', 'en' );

		$this->assignments->register_rest_validation();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_param( 'title', 'Accepted REST creation' );
		$request->set_param( 'status', 'draft' );
		$request->set_param( 'pwmlang_language', 'en' );
		$request->set_param( 'categories', array( $english['term_id'] ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$post_id = (int) ( $response->get_data()['id'] ?? 0 );
		self::assertGreaterThan( 0, $post_id );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
		self::assertSame(
			array( $english['term_id'] ),
			array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s',
						$wpdb->term_relationships,
						$wpdb->term_taxonomy,
						$post_id,
						'category'
					)
				)
			)
		);
	}

	public function test_gutenberg_rest_create_uses_the_default_language_when_no_context_is_selected(): void {
		global $wpdb;

		$german = $this->insert_term( 'REST create default German', 'category', 'de' );

		$this->assignments->register_rest_validation();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_param( 'title', 'Default REST creation' );
		$request->set_param( 'status', 'draft' );
		$request->set_param( 'categories', array( $german['term_id'] ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$post_id = (int) ( $response->get_data()['id'] ?? 0 );
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
	}

	public function test_rest_create_intent_prefers_the_selected_admin_language_over_the_default(): void {
		global $wpdb;

		$english = $this->insert_term( 'REST selected English', 'category', 'en' );
		$context = new \PressWOW\MultiLanguage\Context\Scoped_Context(
			new \PressWOW\MultiLanguage\Context\Language_Context( 'en', false, 'admin' )
		);
		$rest    = new \PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator(
			$this->types,
			new \PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ),
			$this->languages->catalog,
			$this->languages->availability,
			$context,
			$wpdb,
			new \PressWOW\MultiLanguage\Database\Transaction(
				$wpdb,
				array(
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$wpdb->term_relationships,
					$wpdb->prefix . 'pwmlang_term_translations',
				)
			),
			new \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb ),
			new \PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization()
		);
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_param( 'categories', array( $english['term_id'] ) );
		$prepared = (object) array( 'post_type' => 'post' );

		self::assertSame( $prepared, $rest->validate_rest_assignments( $prepared, $request ) );
		self::assertSame( 'en', $rest->filter_new_post_language( 'de' ) );
		$rest->finish_rest_assignment( null, null, $request );
		self::assertSame( 'de', $rest->filter_new_post_language( 'de' ) );
	}

	public function test_gutenberg_rest_update_rejects_a_cross_language_term_before_relationship_mutation(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'REST English', 'category', 'en' );
		$german  = $this->insert_term( 'REST German', 'category', 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );

		$this->assignments->register_rest_validation();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'id', $post_id );
		$request->set_param( 'categories', array( $german['term_id'] ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_term_language_mismatch', $response->get_data()['code'] ?? '' );
		$assigned = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$post_id,
				'category'
			)
		);
		self::assertSame( array( $english['term_id'] ), array_map( 'intval', $assigned ), wp_json_encode( $response->get_data() ) );
	}

	public function test_gutenberg_rest_update_accepts_same_language_terms_through_core_assignment(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'REST accepted', 'category', 'en' );

		$this->assignments->register_rest_validation();
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'id', $post_id );
		$request->set_param( 'categories', array( $english['term_id'] ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$assigned = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$post_id,
				'category'
			)
		);
		self::assertSame( array( $english['term_id'] ), array_map( 'intval', $assigned ), wp_json_encode( $response->get_data() ) );
	}

	public function test_existing_post_rest_update_without_linked_term_assignments_skips_language_scope(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $post_id ) );
		$this->types->set_taxonomy_mode( 'category', \PressWOW\MultiLanguage\Modes\Content_Mode::INTEGRATED );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'id', $post_id );
		$request->set_param( 'title', 'Backfill-safe update' );
		$request->set_param( 'categories', array( 123 ) );
		$prepared = (object) array( 'post_type' => 'post' );

		self::assertSame( $prepared, $this->assignments->validate_rest_assignments( $prepared, $request ) );
		self::assertNull( $this->assignments->assignment_language() );
	}

	public function test_validation_rejects_a_term_that_does_not_belong_to_the_requested_taxonomy(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$tag    = $this->insert_term( 'Wrong taxonomy', 'post_tag', 'en' );
		$result = $this->assignments->validate( $post_id, array( $tag['term_id'] ), 'category' );

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_invalid_term_assignment', $result->get_error_code() );
	}

	public function test_direct_core_assignment_cannot_persist_a_cross_language_relationship(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$german = $this->insert_term( 'Direct core German', 'category', 'de' );

		wp_set_object_terms( $post_id, array( $german['term_id'] ), 'category', false );

		$assigned = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE object_id = %d',
				$wpdb->term_relationships,
				$post_id
			)
		);
		self::assertSame( array(), array_map( 'intval', $assigned ) );
	}

	public function test_direct_core_assignment_preserves_a_same_language_relationship(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'Direct core English', 'category', 'en' );

		wp_set_object_terms( $post_id, array( $english['term_id'] ), 'category', false );

		self::assertSame( array( $english['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	public function test_direct_core_clear_and_replacement_use_authoritative_relationships_outside_the_request_language(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$first  = $this->insert_term( 'Authoritative English first', 'category', 'en' );
		$second = $this->insert_term( 'Authoritative English second', 'category', 'en' );
		$german = $this->insert_term( 'Rejected German replacement', 'category', 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );

		self::assertIsArray( wp_set_object_terms( $post_id, array(), 'category', false ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );

		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $second['term_id'] ), 'category', false ) );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );

		self::assertIsArray( wp_set_object_terms( $post_id, array( $german['term_id'] ), 'category', false ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );
	}

	public function test_direct_core_replacement_keeps_same_language_behavior_and_linked_term_mapping(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$first     = $this->insert_term( 'Same-context English first', 'category', 'en' );
		$second    = $this->insert_term( 'Same-context English second', 'category', 'en' );
		$second_de = $this->insert_term( 'Mapped German second', 'category', 'de' );
		$this->translations->replace(
			$second['term_taxonomy_id'],
			$second_de['term_taxonomy_id'],
			$second_de['term_id'],
			'category',
			'de'
		);
		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'en' );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $second['term_id'] ), 'category', false ) );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );

		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$this->assignments->remap_post( $post_id, 'en', 'de' );
		self::assertSame( array( $second_de['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	/**
	 * @dataProvider non_linked_modes
	 */
	public function test_linked_taxonomy_replacement_and_clear_are_authoritative_when_the_post_type_is_not_linked( ?Content_Mode $post_mode ): void {
		global $wpdb;

		$this->types->set_post_mode( 'post', $post_mode );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$label  = $post_mode?->value ?? 'off';
		$first  = $this->insert_term( 'Non-linked post first English ' . $label, 'category', 'en' );
		$second = $this->insert_term( 'Non-linked post second English ' . $label, 'category', 'en' );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $first['term_id'] ), 'category', false ) );

		$this->register_term_query_filter( 'de' );
		self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $second['term_id'] ), 'category', false ) );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );
		self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
		self::assertIsArray( wp_set_object_terms( $post_id, array(), 'category', false ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );
	}

	/**
	 * @dataProvider non_linked_modes
	 */
	public function test_direct_core_replacement_remains_normal_for_non_linked_taxonomy_modes( ?Content_Mode $mode ): void {
		global $wpdb;

		$this->types->set_taxonomy_mode( 'category', $mode );
		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$label  = $mode?->value ?? 'off';
		$first  = $this->insert_term( 'Shared identity first ' . $label, 'category', 'en' );
		$second = $this->insert_term( 'Shared identity second ' . $label, 'category', 'en' );
		wp_set_object_terms( $post_id, array( $first['term_id'] ), 'category', false );

		$this->register_term_query_filter( 'de' );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $second['term_id'] ), 'category', false ) );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );
		self::assertIsArray( wp_set_object_terms( $post_id, array(), 'category', false ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );
	}

	/**
	 * @return array<string,array{?Content_Mode}>
	 */
	public static function non_linked_modes(): array {
		return array(
			'integrated' => array( Content_Mode::INTEGRATED ),
			'off'        => array( null ),
		);
	}

	public function test_core_assignment_query_scope_does_not_leak_after_success_or_failure(): void {
		global $wpdb;

		$success_post = self::factory()->post->create();
		$failure_post = self::factory()->post->create();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET language = %s WHERE ID IN (%d, %d)',
				$wpdb->posts,
				'en',
				$success_post,
				$failure_post
			)
		);
		$term = $this->insert_term( 'Scope cleanup English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $success_post, array( $term['term_id'] ), 'category' ) );
		self::assertIsArray( $this->assignments->assign( $failure_post, array( $term['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		self::assertIsArray( wp_set_object_terms( $success_post, array(), 'category', false ) );
		self::assertSame( array(), $this->visible_relationship_ids( $failure_post ) );
		self::assertSame( array(), $this->visible_relationship_ids( $failure_post, true ) );

		$failure = static function ( int $object_id ) use ( $failure_post ): void {
			if ( $failure_post === $object_id ) {
				throw new RuntimeException( 'Injected relationship deletion failure.' );
			}
		};
		add_action( 'delete_term_relationships', $failure, 0 );
		try {
			wp_set_object_terms( $failure_post, array(), 'category', false );
			self::fail( 'The injected relationship failure did not run.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected relationship deletion failure.', $error->getMessage() );
		} finally {
			remove_action( 'delete_term_relationships', $failure, 0 );
		}

		self::assertSame( array(), $this->visible_relationship_ids( $failure_post ) );
		self::assertSame( array( $term['term_id'] ), $this->assigned_term_ids( $failure_post ) );
	}

	public function test_caller_supplied_authoritative_markers_do_not_bypass_direct_term_queries(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$term = $this->insert_term( 'Direct marker spoof English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		$foreign_authorization = new Authoritative_Relationship_Query_Authorization();
		$foreign_args          = $foreign_authorization->authorize( array(), array( $post_id ), array( 'category' ) );
		$foreign_marker        = $foreign_args['_pwmlang_authoritative_relationships'];
		self::assertIsObject( $foreign_marker );
		foreach ( array( true, 'claimed-authority', array( 'claimed-authority' ), new stdClass(), $foreign_marker, clone $foreign_marker ) as $marker ) {
			$args = array(
				'taxonomy'                             => 'category',
				'object_ids'                           => array( $post_id ),
				'fields'                               => 'tt_ids',
				'orderby'                              => 'none',
				'update_term_meta_cache'               => false,
				'_pwmlang_rest_request'                => true,
				'_pwmlang_authoritative_relationships' => $marker,
			);
			self::assertSame( array(), array_map( 'intval', get_terms( $args ) ) );
			self::assertSame( array(), array_map( 'intval', ( new WP_Term_Query() )->query( $args ) ) );
			self::assertSame(
				array(),
				array_map(
					'intval',
					wp_get_object_terms(
						$post_id,
						'category',
						array(
							'fields'                 => 'tt_ids',
							'orderby'                => 'none',
							'update_term_meta_cache' => false,
							'_pwmlang_rest_request'  => true,
							'_pwmlang_authoritative_relationships' => $marker,
						)
					)
				)
			);
		}
	}

	public function test_method_named_like_core_assignment_cannot_authorize_an_object_term_query(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$term = $this->insert_term( 'Method name spoof English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );
		$this->register_term_query_filter( 'de' );

		$consumer = new class() {
			/**
			 * @return array<int,int>|WP_Error
			 */
			public function wp_set_object_terms( int $object_id, string $taxonomy ): array|WP_Error {
				return wp_get_object_terms(
					$object_id,
					$taxonomy,
					array(
						'fields'                 => 'tt_ids',
						'orderby'                => 'none',
						'update_term_meta_cache' => false,
					)
				);
			}
		};

		$visible = $consumer->wp_set_object_terms( $post_id, 'category' );
		self::assertIsArray( $visible );
		self::assertSame( array(), array_map( 'intval', $visible ) );
	}

	public function test_later_arguments_filter_cannot_steal_authority_for_a_nested_query(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$first  = $this->insert_term( 'Stolen marker first English', 'category', 'en' );
		$second = $this->insert_term( 'Stolen marker second English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		$nested_direct = null;
		$nested_object = null;
		$attempted     = false;
		$steal         = static function ( array $args, array $object_ids, array $taxonomies ) use ( &$nested_direct, &$nested_object, &$attempted ): array {
			if ( $attempted || empty( $args['_pwmlang_authoritative_relationships'] ) ) {
				return $args;
			}
			$attempted     = true;
			$nested_direct = get_terms(
				array_merge(
					$args,
					array(
						'object_ids' => $object_ids,
						'taxonomy'   => $taxonomies,
					)
				)
			);
			$nested_object = wp_get_object_terms( $object_ids, $taxonomies, $args );

			return $args;
		};
		add_filter( 'wp_get_object_terms_args', $steal, 10, 3 );
		try {
			self::assertIsArray( wp_set_object_terms( $post_id, array( $second['term_id'] ), 'category', false ) );
		} finally {
			remove_filter( 'wp_get_object_terms_args', $steal, 10 );
		}

		self::assertSame( array(), array_map( 'intval', is_array( $nested_direct ) ? $nested_direct : array() ) );
		self::assertSame( array(), array_map( 'intval', is_array( $nested_object ) ? $nested_object : array() ) );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	public function test_authority_is_consumed_before_later_query_callbacks_and_retry_survives_argument_failure(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$term = $this->insert_term( 'One shot authority English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		$marker_visible = null;
		$stale_token    = null;
		$observe        = static function ( \WP_Term_Query $query ) use ( &$marker_visible ): void {
			if ( array( 'category' ) === (array) ( $query->query_vars['taxonomy'] ?? array() ) ) {
				$marker_visible = array_key_exists( '_pwmlang_authoritative_relationships', $query->query_vars );
			}
		};
		$capture        = static function ( array $args ) use ( &$stale_token ): array {
			if ( is_object( $args['_pwmlang_authoritative_relationships'] ?? null ) ) {
				$stale_token = $args['_pwmlang_authoritative_relationships'];
			}

			return $args;
		};
		add_action( 'pre_get_terms', $observe, 2 );
		add_filter( 'wp_get_object_terms_args', $capture, 10 );
		try {
			self::assertIsArray( wp_set_object_terms( $post_id, array( $term['term_id'] ), 'category', false ) );
		} finally {
			remove_action( 'pre_get_terms', $observe, 2 );
			remove_filter( 'wp_get_object_terms_args', $capture, 10 );
		}
		self::assertFalse( $marker_visible );
		self::assertIsObject( $stale_token );
		$stale_args = array(
			'taxonomy'                             => 'category',
			'object_ids'                           => array( $post_id ),
			'fields'                               => 'tt_ids',
			'orderby'                              => 'none',
			'update_term_meta_cache'               => false,
			'_pwmlang_authoritative_relationships' => $stale_token,
		);
		self::assertSame( array(), array_map( 'intval', get_terms( $stale_args ) ) );
		self::assertSame( array(), array_map( 'intval', ( new WP_Term_Query() )->query( $stale_args ) ) );
		self::assertSame(
			array(),
			array_map(
				'intval',
				wp_get_object_terms(
					$post_id,
					'category',
					array(
						'fields'                 => 'tt_ids',
						'orderby'                => 'none',
						'update_term_meta_cache' => false,
						'_pwmlang_authoritative_relationships' => $stale_token,
					)
				)
			)
		);

		$failed_token = null;
		$fail_once    = static function ( array $args ) use ( &$failed_token ): array {
			if ( ! empty( $args['_pwmlang_authoritative_relationships'] ) ) {
				$failed_token = $args['_pwmlang_authoritative_relationships'];
				throw new RuntimeException( 'Injected authoritative argument failure.' );
			}

			return $args;
		};
		add_filter( 'wp_get_object_terms_args', $fail_once, 20 );
		try {
			wp_set_object_terms( $post_id, array(), 'category', false );
			self::fail( 'The injected authoritative argument failure did not run.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected authoritative argument failure.', $error->getMessage() );
		} finally {
			remove_filter( 'wp_get_object_terms_args', $fail_once, 20 );
		}
		self::assertIsObject( $failed_token );
		$failed_args = array_merge(
			$stale_args,
			array( '_pwmlang_authoritative_relationships' => $failed_token )
		);
		self::assertSame( array(), array_map( 'intval', get_terms( $failed_args ) ) );
		self::assertSame( array(), array_map( 'intval', ( new WP_Term_Query() )->query( $failed_args ) ) );
		$substitute_failed = static function ( array $args ) use ( $failed_token ): array {
			if ( ! empty( $args['_pwmlang_authoritative_relationships'] ) ) {
				$args['_pwmlang_authoritative_relationships'] = $failed_token;
			}

			return $args;
		};
		add_filter( 'wp_get_object_terms_args', $substitute_failed, 20 );
		try {
			self::assertIsArray( wp_set_object_terms( $post_id, array(), 'category', false ) );
		} finally {
			remove_filter( 'wp_get_object_terms_args', $substitute_failed, 20 );
		}
		self::assertSame( array( $term['term_id'] ), $this->assigned_term_ids( $post_id ) );

		self::assertIsArray( wp_set_object_terms( $post_id, array(), 'category', false ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );
	}

	public function test_assignments_require_the_post_language_and_remapping_omits_missing_translations(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'English', 'category', 'en' );
		$german  = $this->insert_term( 'German', 'category', 'de' );
		$this->translations->replace(
			$english['term_taxonomy_id'],
			$german['term_taxonomy_id'],
			$german['term_id'],
			'category',
			'de'
		);
		$missing = $this->insert_term( 'Missing', 'category', 'en' );

		self::assertWPError( $this->assignments->assign( $post_id, array( $german['term_id'] ), 'category' ) );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'], $missing['term_id'] ), 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$this->assignments->remap_post( $post_id, 'en', 'de' );
		$assigned = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$post_id
			)
		);
		self::assertSame( array( $german['term_id'] ), array_map( 'intval', $assigned ) );
	}

	public function test_failed_post_language_remap_rolls_back_removed_source_assignments_for_retry(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'Retry English', 'category', 'en' );
		$german  = $this->insert_term( 'Retry German', 'category', 'de' );
		$this->translations->replace(
			$english['term_taxonomy_id'],
			$german['term_taxonomy_id'],
			$german['term_id'],
			'category',
			'de'
		);
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$failure = static function ( int $object_id, int $term_taxonomy_id ) use ( $post_id, $german ): void {
			if ( $post_id === $object_id && $german['term_taxonomy_id'] === $term_taxonomy_id ) {
				throw new RuntimeException( 'Injected target relationship failure.' );
			}
		};
		add_action( 'add_term_relationship', $failure, 10, 2 );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$transaction = new \PressWOW\MultiLanguage\Database\Transaction(
			$wpdb,
			array(
				$wpdb->terms,
				$wpdb->term_taxonomy,
				$wpdb->term_relationships,
				$wpdb->prefix . 'pwmlang_term_translations',
			),
			static fn(): bool => false,
			static fn(): bool => true
		);
		$coordinator = new \PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator(
			$this->types,
			new \PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ),
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Context\Scoped_Context( new \PressWOW\MultiLanguage\Context\Language_Context( null, false, 'test' ) ),
			$wpdb,
			$transaction,
			new \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb ),
			new \PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization()
		);
		try {
			$this->expectException( RuntimeException::class );
			$coordinator->remap_post( $post_id, 'en', 'de' );
		} finally {
			remove_action( 'add_term_relationship', $failure, 10 );
			$assigned = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d',
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$post_id
				)
			);
			self::assertSame( array( $english['term_id'] ), array_map( 'intval', $assigned ) );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_translation_creation_copies_fields_and_maps_parent_or_uses_no_parent(): void {
		$parent_en = $this->insert_term( 'Parent', 'category', 'en', array( 'slug' => 'parent' ) );
		$parent_de = $this->creator->create( $parent_en['term_taxonomy_id'], 'de' );
		self::assertIsInt( $parent_de );
		self::assertSame( 'en', $this->term_language( $parent_en['term_id'] ) );
		$child_en = $this->insert_term(
			'Child',
			'category',
			'en',
			array(
				'slug'        => 'child',
				'description' => 'Exact description',
				'parent'      => $parent_en['term_id'],
			)
		);
		$child_de = $this->creator->create( $child_en['term_taxonomy_id'], 'de' );
		self::assertIsInt( $child_de );
		$row           = $this->term_by_taxonomy_id( $child_de, 'category' );
		$mapped_parent = $this->term_by_taxonomy_id( $parent_de, 'category' );
		self::assertSame( $mapped_parent->term_id, $row->parent );
		self::assertSame( 'Child', $row->name );
		self::assertSame( 'child', $row->slug );
		self::assertSame( 'Exact description', $row->description );

		$orphan_parent = $this->insert_term( 'Orphan parent', 'category', 'en' );
		$orphan_child  = $this->insert_term( 'Orphan child', 'category', 'en', array( 'parent' => $orphan_parent['term_id'] ) );
		$orphan_de     = $this->creator->create( $orphan_child['term_taxonomy_id'], 'de' );
		self::assertIsInt( $orphan_de );
		$orphan = $this->term_by_taxonomy_id( $orphan_de, 'category' );
		self::assertSame( 0, $orphan->parent );
	}

	public function test_term_language_change_is_blocked_by_incompatible_post_assignments(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$term = $this->insert_term( 'Assigned', 'category', 'en' );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );
		$result = $this->term_mutations->change_language( $term['term_taxonomy_id'], 'de' );
		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_language_in_use', $result->get_error_code() );
	}

	public function test_creation_requires_mapped_manage_and_edit_capabilities(): void {
		$source = $this->insert_term( 'Protected', 'category', 'en' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->creator->create( $source['term_taxonomy_id'], 'de' );
		self::assertWPError( $result );
		self::assertSame( 'pwmlang_cannot_create_term_translation', $result->get_error_code() );
	}

	public function test_translation_mutations_require_an_enabled_taxonomy_and_available_language(): void {
		$source           = $this->insert_term( 'Disabled taxonomy source', 'post_tag', 'en' );
		$disabled_target  = $this->insert_term( 'Disabled taxonomy target', 'post_tag', 'de' );
		$target           = $this->insert_term( 'Unavailable language target', 'category', 'fr' );
		$available_source = $this->insert_term( 'Available source', 'category', 'en' );

		$settings                       = get_option( \Test_Language_Runtime::OPTION, array() );
		$settings['taxonomy_modes'] = array( 'category' => 'linked' );
		update_option( \Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$disabled = $this->creator->create( $source['term_taxonomy_id'], 'de' );
		self::assertWPError( $disabled );
		self::assertSame( 'pwmlang_taxonomy_not_enabled', $disabled->get_error_code() );
		$disabled_link = $this->term_mutations->link( $source['term_taxonomy_id'], $disabled_target['term_taxonomy_id'], 'de' );
		self::assertWPError( $disabled_link );
		self::assertSame( 'pwmlang_taxonomy_not_enabled', $disabled_link->get_error_code() );
		$disabled_change = $this->term_mutations->change_language( $source['term_taxonomy_id'], 'de' );
		self::assertWPError( $disabled_change );
		self::assertSame( 'pwmlang_taxonomy_not_enabled', $disabled_change->get_error_code() );

		$this->languages->activate( 'fr', false );
		$invalid_create = $this->creator->create( $available_source['term_taxonomy_id'], 'fr' );
		self::assertWPError( $invalid_create );
		self::assertSame( 'pwmlang_invalid_target_language', $invalid_create->get_error_code() );
		$invalid_link = $this->term_mutations->link(
			$available_source['term_taxonomy_id'],
			$target['term_taxonomy_id'],
			'fr'
		);
		self::assertWPError( $invalid_link );
		self::assertSame( 'pwmlang_invalid_target_language', $invalid_link->get_error_code() );

		$invalid_change = $this->term_mutations->change_language( $target['term_taxonomy_id'], 'zz' );
		self::assertWPError( $invalid_change );
		self::assertSame( 'pwmlang_invalid_target_language', $invalid_change->get_error_code() );
	}

	public function test_translation_mutations_accept_the_old_canonical_code_but_reject_its_reserved_alias(): void {
		$source = $this->insert_term( 'Frozen source', 'category', 'en' );
		$this->insert_term( 'Frozen target', 'category', 'fr' );
		$this->languages->plan_code_change( 'fr', 'it' );

		$canonical = $this->creator->create( $source['term_taxonomy_id'], 'fr' );
		self::assertIsInt( $canonical );

		$alias_source = $this->insert_term( 'Alias source', 'category', 'en' );
		$alias_target = $this->insert_term( 'Alias target', 'category', 'en' );
		foreach (
			array(
				$this->creator->create( $alias_source['term_taxonomy_id'], 'it' ),
				$this->term_mutations->link( $alias_source['term_taxonomy_id'], $alias_target['term_taxonomy_id'], 'it' ),
				$this->term_mutations->change_language( $alias_source['term_taxonomy_id'], 'it' ),
			) as $result
		) {
			self::assertWPError( $result );
			self::assertSame( 'pwmlang_invalid_target_language', $result->get_error_code() );
		}
	}

	private function register_term_query_filter( string $language ): void {
		global $wpdb;

		$guard     = new Query_Guard();
		$resolver  = new Context_Resolver(
			fn( string $code ): bool => null !== $this->languages->get( $code ),
			fn(): string => $this->languages->default()?->code ?? '',
			$guard
		);
		$context   = new Language_Query_Context(
			$this->languages->catalog,
			$this->languages->availability,
			$resolver,
			new Scoped_Context( new Language_Context( $language, false, 'folder' ) )
		);
		$backfills = new Backfill_Coordination_Repository(
			$this->languages->settings,
			Job_Store_Test_Factory::create(),
			new Multilingual_Settings_Validator()
		);

		$this->term_query_filter = new Term_Query_Filter( $this->types, $context, $guard, $wpdb, $backfills, $this->relationship_query_authorization );
		$this->term_query_filter->register_hooks();
	}

	/**
	 * Run the exact public query shape used by WordPress assignment discovery.
	 *
	 * @return array<int,int>
	 */
	private function visible_relationship_ids( int $post_id, bool $spoof_marker = false ): array {
		$args = array(
			'fields'                 => 'tt_ids',
			'orderby'                => 'none',
			'update_term_meta_cache' => false,
		);
		if ( $spoof_marker ) {
			$args['_pwmlang_authoritative_relationships'] = true;
		}

		return array_map(
			'intval',
			wp_get_object_terms( $post_id, 'category', $args )
		);
	}

	/**
	 * @return array<int,int>
	 */
	private function assigned_term_ids( int $post_id ): array {
		global $wpdb;
		$query = $wpdb->prepare(
			'SELECT tt.term_id FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id',
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$post_id,
			'category'
		);

		return array_map( 'intval', $wpdb->get_col( $query ) );
	}

	public function test_occupied_group_replacement_requires_confirmation_and_edit_access_to_every_member(): void {
		$source    = $this->insert_term( 'Source', 'category', 'en' );
		$occupied  = $this->insert_term( 'Occupied', 'category', 'de' );
		$candidate = $this->insert_term( 'Candidate', 'category', 'de' );
		$this->translations->replace(
			$source['term_taxonomy_id'],
			$occupied['term_taxonomy_id'],
			$occupied['term_id'],
			'category',
			'de'
		);

		$unconfirmed = $this->term_mutations->link(
			$source['term_taxonomy_id'],
			$candidate['term_taxonomy_id'],
			'de'
		);
		self::assertWPError( $unconfirmed );
		self::assertSame( 'pwmlang_term_replacement_confirmation_required', $unconfirmed->get_error_code() );

		$confirmed = $this->term_mutations->link(
			$source['term_taxonomy_id'],
			$candidate['term_taxonomy_id'],
			'de',
			true
		);
		self::assertNotWPError( $confirmed );
		self::assertSame( $candidate['term_taxonomy_id'], $confirmed->get( 'de' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$denied = $this->term_mutations->unlink( $candidate['term_taxonomy_id'] );
		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_cannot_edit_affected_term', $denied->get_error_code() );
	}

	public function test_confirmed_replacement_requires_access_to_the_occupied_member(): void {
		$source    = $this->insert_term( 'Protected replacement source', 'category', 'en' );
		$occupied  = $this->insert_term( 'Protected occupied member', 'category', 'de' );
		$candidate = $this->insert_term( 'Protected replacement candidate', 'category', 'de' );
		$this->translations->replace(
			$source['term_taxonomy_id'],
			$occupied['term_taxonomy_id'],
			$occupied['term_id'],
			'category',
			'de'
		);
		$deny_occupied = static function ( array $all_caps, array $required_caps, array $args ) use ( $occupied ): array {
			unset( $required_caps );
			if ( isset( $args[2] ) && $occupied['term_id'] === (int) $args[2] ) {
				$all_caps['manage_categories'] = false;
			}
			return $all_caps;
		};
		add_filter( 'user_has_cap', $deny_occupied, 10, 3 );
		try {
			$denied = $this->term_mutations->link(
				$source['term_taxonomy_id'],
				$candidate['term_taxonomy_id'],
				'de',
				true
			);
		} finally {
			remove_filter( 'user_has_cap', $deny_occupied, 10 );
		}

		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_cannot_edit_affected_term', $denied->get_error_code() );
		self::assertSame( $occupied['term_taxonomy_id'], $this->translations->get_map( $source['term_taxonomy_id'] )->get( 'de' ) );
	}
}
