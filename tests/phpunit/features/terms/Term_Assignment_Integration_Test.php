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
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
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
		$this->unregister_term_query_filter();
		parent::tear_down();
	}

	/** @dataProvider policy_validation_provider */
	public function test_reusable_policy_validates_language_and_taxonomy_membership( string $taxonomy, string $term_language, ?string $expected_error ): void {
		$post_id = $this->create_post_in_language( 'en' );
		$term    = $this->insert_term( 'Policy ' . $taxonomy . ' ' . $term_language, $taxonomy, $term_language );
		$result  = $this->assignments->validate( $post_id, array( $term['term_id'] ), 'category' );
		null === $expected_error ? self::assertTrue( $result ) : $this->assert_wp_error_code( $result, $expected_error );
	}

	/** @return array<string, array{string, string, ?string}> */
	public static function policy_validation_provider(): array {
		return array(
			'same-language category' => array( 'category', 'en', null ),
			'cross-language term'    => array( 'category', 'de', 'pwmlang_term_language_mismatch' ),
			'wrong taxonomy term'    => array( 'post_tag', 'en', 'pwmlang_invalid_term_assignment' ),
		);
	}

	public function test_term_translation_created_event_uses_public_ids_and_taxonomy(): void {
		$source = $this->insert_term( 'Created event source', 'category', 'de' );
		$this->db->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $this->db );
		try {
			$target_tt = null;
			$events    = $this->record_actions(
				array( 'pwmlang_translation_created' ),
				function () use ( $source, &$target_tt ): void {
					$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
					self::assertIsInt( $target_tt );
					if ( ( new Transaction( $this->db ) )->is_active() ) {
						$this->db->query( 'COMMIT' );
					}
					After_Commit_Publications::flush_deferred( $this->db );
				}
			);
			$target    = $this->term_by_taxonomy_id( $target_tt, 'category' );
			self::assertSame( array( array_combine( array( 'hook', 'args' ), array( 'pwmlang_translation_created', array( 'term', $source['term_id'], $target->term_id, 'en', 'category' ) ) ) ), $events );
			wp_delete_term( $target->term_id, 'category' );
			wp_delete_term( $source['term_id'], 'category' );
		} finally {
			$this->db->query( 'START TRANSACTION' );
		}
	}

	/** @dataProvider gutenberg_rest_create_provider */
	public function test_gutenberg_rest_create_enforces_post_language_and_term_matching( string $term_language, ?string $requested_language, int $expected_status, string $expected_language ): void {
		$term    = $this->insert_term( 'REST create ' . $term_language, 'category', $term_language );
		$before  = (int) $this->db->get_var( "SELECT COUNT(*) FROM {$this->db->posts} WHERE post_type = 'post'" );
		$payload = array_combine( array( 'title', 'status', 'categories' ), array( 'REST creation ' . $term_language, 'draft', array( $term['term_id'] ) ) );
		if ( null !== $requested_language ) {
			$payload['pwmlang_language'] = $requested_language;
		}
		$data = $this->rest_post_expect( '/wp/v2/posts', $payload, $expected_status, 400 === $expected_status ? 'pwmlang_term_language_mismatch' : null );
		if ( 400 === $expected_status ) {
			self::assertSame( $before, (int) $this->db->get_var( "SELECT COUNT(*) FROM {$this->db->posts} WHERE post_type = 'post'" ) );
			return;
		}
		$post_id = (int) ( $data['id'] ?? 0 );
		self::assertGreaterThan( 0, $post_id );
		self::assertSame( $expected_language, $this->db->get_var( $this->db->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->db->posts, $post_id ) ) );
		self::assertSame( array( $term['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	/** @return array<string, array{string, ?string, int, string}> */
	public function gutenberg_rest_create_provider(): array {
		return array(
			'rejects cross-language term'        => array( 'de', 'en', 400, '' ),
			'accepts explicit matching language' => array( 'en', 'en', 201, 'en' ),
			'defaults when no language supplied' => array( 'de', null, 201, 'de' ),
		);
	}

	public function test_rest_create_intent_prefers_selected_admin_language_and_skips_unlinked_updates(): void {
		$english  = $this->insert_term( 'REST selected English', 'category', 'en' );
		$rest     = $this->build_assignment_coordinator( context: new Scoped_Context( new Language_Context( 'en', false, 'admin' ) ) );
		$request  = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$prepared = (object) array( 'post_type' => 'post' );
		$request->set_param( 'categories', array( $english['term_id'] ) );

		self::assertSame( $prepared, $rest->validate_rest_assignments( $prepared, $request ) );
		self::assertSame( 'en', $rest->filter_new_post_language( 'de' ) );
		$rest->finish_rest_assignment( null, null, $request );
		self::assertSame( 'de', $rest->filter_new_post_language( 'de' ) );

		$post_id = self::factory()->post->create();
		$this->db->update( $this->db->posts, array( 'language' => null ), array( 'ID' => $post_id ) );
		$this->types->set_taxonomy_mode( 'category', Content_Mode::INTEGRATED );
		$update = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		foreach ( array_combine( array( 'id', 'title', 'categories' ), array( $post_id, 'Backfill-safe update', array( 123 ) ) ) as $k => $v ) {
			$update->set_param( $k, $v );
		}
		self::assertSame( $prepared, $this->assignments->validate_rest_assignments( $prepared, $update ) );
		self::assertNull( $this->assignments->assignment_language() );
	}

	public function test_gutenberg_rest_update_rejects_cross_language_and_accepts_same_language_terms(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$english = $this->insert_term( 'REST English', 'category', 'en' );
		$second  = $this->insert_term( 'REST English 2', 'category', 'en' );
		$german  = $this->insert_term( 'REST German', 'category', 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );

		$this->rest_post_expect( '/wp/v2/posts/' . $post_id, array( 'categories' => array( $german['term_id'] ) ), 400, 'pwmlang_term_language_mismatch' );
		self::assertSame( array( $english['term_id'] ), $this->assigned_term_ids( $post_id ) );
		$this->rest_post_expect( '/wp/v2/posts/' . $post_id, array( 'categories' => array( $second['term_id'] ) ), 200 );
		self::assertSame( array( $second['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	public function test_direct_core_assignment_and_authoritative_clear_or_replacement(): void {
		$post_id   = $this->create_post_in_language( 'en' );
		$first     = $this->insert_term( 'Direct English first', 'category', 'en' );
		$second    = $this->insert_term( 'Direct English second', 'category', 'en' );
		$german    = $this->insert_term( 'Direct German', 'category', 'de' );
		$second_de = $this->insert_term( 'Mapped German second', 'category', 'de' );
		$this->link_terms( $second, $second_de, 'de' );

		$this->assert_set_terms( $post_id, array( $german['term_id'] ), array() );
		$this->assert_set_terms( $post_id, array( $first['term_id'] ), array( $first['term_id'] ) );

		$this->register_term_query_filter( 'de' );
		self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
		$this->assert_set_terms( $post_id, array(), array() );

		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );
		$this->assert_set_terms( $post_id, array( $second['term_id'] ), array( $second['term_id'] ) );
		$this->assert_set_terms( $post_id, array( $german['term_id'] ), array() );

		$this->unregister_term_query_filter();
		self::assertIsArray( $this->assignments->assign( $post_id, array( $first['term_id'] ), 'category' ) );
		$this->register_term_query_filter( 'en' );
		$this->assert_set_terms( $post_id, array( $second['term_id'] ), array( $second['term_id'] ) );

		$this->set_post_language( $post_id, 'de' );
		$this->assignments->remap_post( $post_id, 'en', 'de' );
		self::assertSame( array( $second_de['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	/** @dataProvider non_linked_mode_targets */
	public function test_non_linked_post_or_taxonomy_modes_allow_replacement_and_clear( string $target, ?Content_Mode $mode ): void {
		'post' === $target ? $this->types->set_post_mode( 'post', $mode ) : $this->types->set_taxonomy_mode( 'category', $mode );
		$post_id = $this->create_post_in_language( 'en' );
		$label   = $target . '-' . ( $mode?->value ?? 'off' );
		$first   = $this->insert_term( 'Non-linked first ' . $label, 'category', 'en' );
		$second  = $this->insert_term( 'Non-linked second ' . $label, 'category', 'en' );
		self::assertIsArray( wp_set_object_terms( $post_id, array( $first['term_id'] ), 'category', false ) );

		$this->register_term_query_filter( 'de' );
		if ( 'post' === $target ) {
			self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
		}
		$this->assert_set_terms( $post_id, array( $second['term_id'] ), array( $second['term_id'] ) );
		if ( 'post' === $target ) {
			self::assertSame( array(), wp_get_object_terms( $post_id, 'category', array( 'fields' => 'ids' ) ) );
		}
		$this->assert_set_terms( $post_id, array(), array() );
	}

	/** @return array<string, array{string, ?Content_Mode}> */
	public static function non_linked_mode_targets(): array {
		return array(
			'post integrated'     => array( 'post', Content_Mode::INTEGRATED ),
			'post off'            => array( 'post', null ),
			'taxonomy integrated' => array( 'taxonomy', Content_Mode::INTEGRATED ),
			'taxonomy off'        => array( 'taxonomy', null ),
		);
	}

	public function test_core_assignment_query_scope_does_not_leak_after_success_or_failure(): void {
		$success_post = $this->create_post_in_language( 'en' );
		$failure_post = $this->create_post_in_language( 'en' );
		$term         = $this->insert_term( 'Scope cleanup English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $success_post, array( $term['term_id'] ), 'category' ) );
		self::assertIsArray( $this->assignments->assign( $failure_post, array( $term['term_id'] ), 'category' ) );

		$this->register_term_query_filter( 'de' );
		self::assertIsArray( wp_set_object_terms( $success_post, array(), 'category', false ) );
		self::assertSame( array(), $this->visible_relationship_ids( $failure_post ) );
		self::assertSame( array(), $this->visible_relationship_ids( $failure_post, true ) );

		$fail_removal = static function ( int $object_id ) use ( $failure_post ): void {
			if ( $failure_post === $object_id ) {
				throw new RuntimeException( 'Injected relationship deletion failure.' );
			}
		};
		$this->assert_throws_runtime( 'Injected relationship deletion failure.', fn(): mixed => $this->with_filter( 'delete_term_relationships', $fail_removal, static fn(): array|WP_Error => wp_set_object_terms( $failure_post, array(), 'category', false ), 0 ) );
		self::assertSame( array(), $this->visible_relationship_ids( $failure_post ) );
		self::assertSame( array( $term['term_id'] ), $this->assigned_term_ids( $failure_post ) );
	}

	public function test_forged_markers_and_spoofed_callers_cannot_bypass_term_queries(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$term    = $this->insert_term( 'Direct marker spoof English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );
		$this->register_term_query_filter( 'de' );

		$foreign_marker = ( new Authoritative_Relationship_Query_Authorization() )->authorize( array(), array( $post_id ), array( 'category' ) )['_pwmlang_authoritative_relationships'];
		self::assertIsObject( $foreign_marker );
		foreach ( array( true, 'claimed-authority', array( 'claimed-authority' ), new stdClass(), $foreign_marker, clone $foreign_marker ) as $marker ) {
			$this->assert_marker_rejected( $post_id, $marker, array( '_pwmlang_rest_request' => true ) );
		}

		$consumer = new class() {
			public function wp_set_object_terms( int $object_id, string $taxonomy, array $args ): array|WP_Error {
				return wp_get_object_terms( $object_id, $taxonomy, $args );
			}
		};
		$visible  = $consumer->wp_set_object_terms( $post_id, 'category', $this->object_term_args() );
		self::assertIsArray( $visible );
		self::assertSame( array(), array_map( 'intval', $visible ) );
	}

	public function test_later_arguments_filter_cannot_steal_authority_for_a_nested_query(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$first   = $this->insert_term( 'Stolen marker first English', 'category', 'en' );
		$second  = $this->insert_term( 'Stolen marker second English', 'category', 'en' );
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
			$nested_direct = get_terms( array_merge( $args, array_combine( array( 'object_ids', 'taxonomy' ), array( $object_ids, $taxonomies ) ) ) );
			$nested_object = wp_get_object_terms( $object_ids, $taxonomies, $args );
			return $args;
		};
		$this->with_filter( 'wp_get_object_terms_args', $steal, fn(): mixed => $this->assert_set_terms( $post_id, array( $second['term_id'] ), array( $second['term_id'] ) ), 10, 3 );
		self::assertSame( array(), array_map( 'intval', is_array( $nested_direct ) ? $nested_direct : array() ) );
		self::assertSame( array(), array_map( 'intval', is_array( $nested_object ) ? $nested_object : array() ) );
	}

	public function test_authority_is_consumed_before_later_query_callbacks_and_retry_survives_argument_failure(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$term    = $this->insert_term( 'One shot authority English', 'category', 'en' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );
		$this->register_term_query_filter( 'de' );

		$marker_visible = null;
		$stale_token    = null;
		$observe_query  = static function ( WP_Term_Query $query ) use ( &$marker_visible ): void {
			if ( array( 'category' ) === (array) ( $query->query_vars['taxonomy'] ?? array() ) ) {
				$marker_visible = array_key_exists( '_pwmlang_authoritative_relationships', $query->query_vars );
			}
		};
		$capture_token  = static function ( array $args ) use ( &$stale_token ): array {
			if ( is_object( $args['_pwmlang_authoritative_relationships'] ?? null ) ) {
				$stale_token = $args['_pwmlang_authoritative_relationships'];
			}
			return $args;
		};
		$this->with_filter(
			'pre_get_terms',
			$observe_query,
			function () use ( $capture_token, $post_id, $term ): void {
				self::assertIsArray( $this->with_filter( 'wp_get_object_terms_args', $capture_token, static fn(): array|WP_Error => wp_set_object_terms( $post_id, array( $term['term_id'] ), 'category', false ) ) );
			},
			2
		);
		self::assertFalse( $marker_visible );
		self::assertIsObject( $stale_token );
		$this->assert_marker_rejected( $post_id, $stale_token );

		$failed_token = null;
		$fail_args    = static function ( array $args ) use ( &$failed_token ): array {
			if ( ! empty( $args['_pwmlang_authoritative_relationships'] ) ) {
				$failed_token = $args['_pwmlang_authoritative_relationships'];
				throw new RuntimeException( 'Injected authoritative argument failure.' );
			}
			return $args;
		};
		$this->assert_throws_runtime(
			'Injected authoritative argument failure.',
			function () use ( $fail_args, $post_id ): void {
				$this->with_filter( 'wp_get_object_terms_args', $fail_args, static fn(): array|WP_Error => wp_set_object_terms( $post_id, array(), 'category', false ), 20 );
			}
		);
		self::assertIsObject( $failed_token );
		$this->assert_marker_rejected( $post_id, $failed_token );

		$replay = static function ( array $args ) use ( $failed_token ): array {
			if ( ! empty( $args['_pwmlang_authoritative_relationships'] ) ) {
				$args['_pwmlang_authoritative_relationships'] = $failed_token;
			}
			return $args;
		};
		$this->with_filter( 'wp_get_object_terms_args', $replay, fn(): mixed => $this->assert_set_terms( $post_id, array(), array( $term['term_id'] ) ), 20 );
		$this->assert_set_terms( $post_id, array(), array() );
	}

	public function test_post_remap_omits_missing_translations_and_rolls_back_on_failure(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$english = $this->insert_term( 'English', 'category', 'en' );
		$german  = $this->insert_term( 'German', 'category', 'de' );
		$missing = $this->insert_term( 'Missing', 'category', 'en' );
		$this->link_terms( $english, $german, 'de' );

		self::assertWPError( $this->assignments->assign( $post_id, array( $german['term_id'] ), 'category' ) );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'], $missing['term_id'] ), 'category' ) );
		$this->set_post_language( $post_id, 'de' );
		$this->assignments->remap_post( $post_id, 'en', 'de' );
		self::assertSame( array( $german['term_id'] ), $this->assigned_term_ids( $post_id ) );

		$retry_post = $this->create_post_in_language( 'en' );
		self::assertIsArray( $this->assignments->assign( $retry_post, array( $english['term_id'] ), 'category' ) );
		$this->set_post_language( $retry_post, 'de' );
		$this->db->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $this->db );
		$coordinator = $this->build_assignment_coordinator( transaction: $this->term_transaction( static fn(): bool => false, static fn(): bool => true ) );
		$fail_add    = static function ( int $object_id, int $tt_id ) use ( $retry_post, $german ): void {
			if ( $retry_post === $object_id && $german['term_taxonomy_id'] === $tt_id ) {
				throw new RuntimeException( 'Injected target relationship failure.' );
			}
		};
		try {
			$this->assert_throws_runtime( 'Injected target relationship failure.', fn(): mixed => $this->with_filter( 'add_term_relationship', $fail_add, static fn(): mixed => $coordinator->remap_post( $retry_post, 'en', 'de' ), 10, 2 ) );
		} finally {
			self::assertSame( array( $english['term_id'] ), $this->assigned_term_ids( $retry_post ) );
			$this->db->query( 'START TRANSACTION' );
		}
	}

	public function test_translation_creation_copies_fields_and_maps_or_drops_parent(): void {
		$parent_en = $this->insert_term( 'Parent', 'category', 'en', 'parent' );
		$parent_de = $this->creator->create( $parent_en['term_taxonomy_id'], 'de' );
		self::assertIsInt( $parent_de );
		self::assertSame( 'en', $this->term_language( $parent_en['term_id'] ) );

		$child_en = $this->insert_term( 'Child', 'category', 'en', 'child', $parent_en['term_id'], 'Exact description' );
		$child_de = $this->creator->create( $child_en['term_taxonomy_id'], 'de' );
		self::assertIsInt( $child_de );
		$row = $this->term_by_taxonomy_id( $child_de, 'category' );
		self::assertSame( $this->term_by_taxonomy_id( $parent_de, 'category' )->term_id, $row->parent );
		self::assertSame( array( 'Child', 'child', 'Exact description' ), array( $row->name, $row->slug, $row->description ) );

		$orphan_parent = $this->insert_term( 'Orphan parent', 'category', 'en' );
		$orphan_child  = $this->insert_term( 'Orphan child', 'category', 'en', parent_id: $orphan_parent['term_id'] );
		$orphan_de     = $this->creator->create( $orphan_child['term_taxonomy_id'], 'de' );
		self::assertIsInt( $orphan_de );
		self::assertSame( 0, $this->term_by_taxonomy_id( $orphan_de, 'category' )->parent );
	}

	public function test_language_change_in_use_and_creation_capability_gates(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$term    = $this->insert_term( 'Assigned', 'category', 'en' );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );
		$this->assert_wp_error_code( $this->term_mutations->change_language( $term['term_taxonomy_id'], 'de' ), 'pwmlang_term_language_in_use' );

		$protected = $this->insert_term( 'Protected', 'category', 'en' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_wp_error_code( $this->creator->create( $protected['term_taxonomy_id'], 'de' ), 'pwmlang_cannot_create_term_translation' );
	}

	public function test_translation_mutations_enforce_enabled_taxonomy_available_languages_and_code_aliases(): void {
		$tag_source       = $this->insert_term( 'Disabled taxonomy source', 'post_tag', 'en' );
		$tag_target       = $this->insert_term( 'Disabled taxonomy target', 'post_tag', 'de' );
		$fr_target        = $this->insert_term( 'Unavailable language target', 'category', 'fr' );
		$available_source = $this->insert_term( 'Available source', 'category', 'en' );

		$settings                   = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['taxonomy_modes'] = array( 'category' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		$this->assert_mutation_errors( 'pwmlang_taxonomy_not_enabled', $tag_source, $tag_target, 'de' );

		$this->languages->commands->activate( 'fr', false );
		$this->assert_mutation_errors( 'pwmlang_invalid_target_language', $available_source, $fr_target, 'fr', 'zz', $fr_target );

		$this->languages->commands->activate( 'fr', true );
		$frozen_source = $this->insert_term( 'Frozen source', 'category', 'en' );
		$this->languages->mutations->plan_code_change( 'fr', 'it' );
		self::assertIsInt( $this->creator->create( $frozen_source['term_taxonomy_id'], 'fr' ) );

		$alias_source = $this->insert_term( 'Alias source', 'category', 'en' );
		$alias_target = $this->insert_term( 'Alias target', 'category', 'en' );
		$this->assert_mutation_errors( 'pwmlang_invalid_target_language', $alias_source, $alias_target, 'it' );
	}

	public function test_occupied_group_replacement_requires_confirmation_and_edit_access_to_every_member(): void {
		$source    = $this->insert_term( 'Source', 'category', 'en' );
		$occupied  = $this->insert_term( 'Occupied', 'category', 'de' );
		$candidate = $this->insert_term( 'Candidate', 'category', 'de' );
		$this->link_terms( $source, $occupied, 'de' );

		$this->assert_wp_error_code( $this->term_mutations->link( $source['term_taxonomy_id'], $candidate['term_taxonomy_id'], 'de' ), 'pwmlang_term_replacement_confirmation_required' );

		$deny_occupied = static function ( array $all_caps, array $required_caps, array $args ) use ( $occupied ): array {
			unset( $required_caps );
			if ( isset( $args[2] ) && $occupied['term_id'] === (int) $args[2] ) {
				$all_caps['manage_categories'] = false;
			}
			return $all_caps;
		};
		$denied        = $this->with_filter( 'user_has_cap', $deny_occupied, fn(): mixed => $this->term_mutations->link( $source['term_taxonomy_id'], $candidate['term_taxonomy_id'], 'de', true ), 10, 3 );
		$this->assert_wp_error_code( $denied, 'pwmlang_cannot_edit_affected_term' );
		self::assertSame( $occupied['term_taxonomy_id'], $this->translations->get_map( $source['term_taxonomy_id'] )->get( 'de' ) );

		$confirmed = $this->term_mutations->link( $source['term_taxonomy_id'], $candidate['term_taxonomy_id'], 'de', true );
		self::assertNotWPError( $confirmed );
		self::assertSame( $candidate['term_taxonomy_id'], $confirmed->get( 'de' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_wp_error_code( $this->term_mutations->unlink( $candidate['term_taxonomy_id'] ), 'pwmlang_cannot_edit_affected_term' );
	}

	private function rest_post_expect( string $route, array $payload, int $status, ?string $error_code = null ): array {
		$this->ensure_rest_server();
		$this->assignments->register_rest_validation();
		$response = $this->rest_json( 'POST', $route, $payload );
		$data     = (array) $response->get_data();
		self::assertSame( $status, $response->get_status(), wp_json_encode( $data ) );
		if ( null !== $error_code ) {
			self::assertSame( $error_code, $data['code'] ?? '' );
		}
		return $data;
	}

	private function assert_set_terms( int $post_id, array $term_ids, array $expected ): void {
		self::assertIsArray( wp_set_object_terms( $post_id, $term_ids, 'category', false ) );
		self::assertSame( $expected, $this->assigned_term_ids( $post_id ) );
	}

	private function assert_mutation_errors( string $code, array $source, array $target, string $lang, ?string $change_lang = null, ?array $change_source = null ): void {
		foreach ( array( $this->creator->create( $source['term_taxonomy_id'], $lang ), $this->term_mutations->link( $source['term_taxonomy_id'], $target['term_taxonomy_id'], $lang ), $this->term_mutations->change_language( ( $change_source ?? $source )['term_taxonomy_id'], $change_lang ?? $lang ) ) as $result ) {
			$this->assert_wp_error_code( $result, $code );
		}
	}

	private function register_term_query_filter( string $language ): void {
		$guard                   = new Query_Guard();
		$resolver                = new Context_Resolver( fn( string $code ): bool => null !== $this->languages->catalog->get( $code ), fn(): string => $this->languages->catalog->default()?->code ?? '', $guard );
		$context                 = new Language_Query_Context( $this->languages->catalog, $this->languages->availability, $resolver, new Scoped_Context( new Language_Context( $language, false, 'folder' ) ) );
		$backfills               = new Backfill_Coordination_Repository( $this->languages->settings, Job_Store_Test_Factory::create(), new Multilingual_Settings_Validator() );
		$this->term_query_filter = new Term_Query_Filter( $this->types, $context, $guard, $this->db, $backfills, $this->relationship_query_authorization );
		$this->term_query_filter->register_hooks();
	}

	private function unregister_term_query_filter(): void {
		if ( null === $this->term_query_filter ) {
			return;
		}
		remove_action( 'pre_get_terms', array( $this->term_query_filter, 'prepare_query' ), 1 );
		remove_filter( 'terms_clauses', array( $this->term_query_filter, 'filter_clauses' ), 10 );
		$this->term_query_filter = null;
	}

	private function object_term_args( array $extra = array() ): array {
		return array_merge( array_combine( array( 'fields', 'orderby', 'update_term_meta_cache' ), array( 'tt_ids', 'none', false ) ), $extra );
	}

	private function visible_relationship_ids( int $post_id, bool $spoof_marker = false ): array {
		return array_map( 'intval', wp_get_object_terms( $post_id, 'category', $this->object_term_args( $spoof_marker ? array( '_pwmlang_authoritative_relationships' => true ) : array() ) ) );
	}

	private function assert_marker_rejected( int $post_id, mixed $marker, array $extra = array() ): void {
		$object_args = $this->object_term_args( array_merge( array( '_pwmlang_authoritative_relationships' => $marker ), $extra ) );
		$term_args   = array_merge( array_combine( array( 'taxonomy', 'object_ids' ), array( 'category', array( $post_id ) ) ), $object_args );
		self::assertSame( array(), array_map( 'intval', get_terms( $term_args ) ) );
		self::assertSame( array(), array_map( 'intval', ( new WP_Term_Query() )->query( $term_args ) ) );
		self::assertSame( array(), array_map( 'intval', wp_get_object_terms( $post_id, 'category', $object_args ) ) );
	}
}
