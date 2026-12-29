<?php
/**
 * Post synchronization integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Adapters\Field_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Hooks;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;

final class Post_Synchronization_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Post_Translation_Repository $posts;
	private Term_Translation_Repository $terms;

	/** @var array<int, array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string}> */
	private array $active_workers = array();

	/** @var array<int, array{0: wpdb, 1: string}> */
	private array $active_locks = array();

	/** @var array<int, wpdb> */
	private array $active_dbs = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		wp_cache_flush();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de' );

		$this->languages = Test_Service_Factory::languages();
		$this->posts     = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->terms     = Explicit_Dependency_Test_Factory::terms( $wpdb );
	}

	public function test_copy_once_preserves_exact_values_and_maps_missing_relationships_to_empty(): void {
		list( $parent_de, $parent_en ) = $this->seed_linked_posts( array_combine( array( 'post_title', 'post_type' ), array( 'Parent DE', 'page' ) ), array_combine( array( 'post_title', 'post_type' ), array( 'Parent EN', 'page' ) ) );
		list( $source, $target )       = $this->seed_linked_posts( array_combine( array( 'post_title', 'post_content', 'post_excerpt', 'post_parent', 'post_type' ), array( 'Rock & Roll', '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->', '“Exact”', $parent_de, 'page' ) ), array_combine( array( 'post_title', 'post_parent', 'post_type' ), array( 'Old', 999, 'page' ) ) );
		$this->set_fields( 'post', 'page', array( 'title', 'content', 'excerpt', 'parent', 'featured_image' ), array() );

		add_post_type_support( 'page', 'excerpt' );
		try {
			$this->engine()->copy_post( $source, $target );
		} finally {
			remove_post_type_support( 'page', 'excerpt' );
		}
		$original = get_post( $source );
		$copied   = get_post( $target );
		self::assertSame( array( $original->post_title, $original->post_content, $original->post_excerpt, $parent_en, '' ), array( $copied->post_title, $copied->post_content, $copied->post_excerpt, $copied->post_parent, get_post_meta( $target, '_thumbnail_id', true ) ) );
	}

	public function test_user_propagation_preflights_every_exact_target_before_any_write(): void {
		list( $source, $authorized, $denied ) = $this->seed_linked_posts( array(), array(), array() );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$this->wpdb_update_post( $source, array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $authorized, array( 'comment_status' => 'open' ) );
		$this->wpdb_update_post( $denied, array( 'comment_status' => 'open' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$result = $this->with_filter( 'map_meta_cap', static fn( array $caps, string $cap, int $mapped_user_id, array $args ): array => ( 'edit_post' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $denied ) ? array( 'do_not_allow' ) : $caps, fn(): ?array => $this->engine()->synchronize_post( $source, array( 'comment_status' ) ), 10, 4 );
		self::assertNull( $result );
		self::assertSame( array( 'open', 'open' ), array( get_post( $authorized )->comment_status, get_post( $denied )->comment_status ) );

		self::assertIsArray( $this->engine()->synchronize_post_as_system( $source, array( 'comment_status' ) ) );
		self::assertSame( array( 'closed', 'closed' ), array( get_post( $authorized )->comment_status, get_post( $denied )->comment_status ) );
	}

	public function test_link_initialization_uses_default_or_oldest_member_and_updates_bidirectionally(): void {
		list( $de, $en, $fr ) = $this->seed_linked_posts( array( 'post_excerpt' => 'Default exact' ), array( 'post_excerpt' => 'English old' ), array( 'post_excerpt' => 'French old' ) );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status', 'ping_status' ) );
		$this->wpdb_update_post( $de, array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $en, array( 'comment_status' => 'open' ) );
		$this->wpdb_update_post( $fr, array( 'comment_status' => 'open' ) );

		$engine = $this->engine();
		self::assertTrue( $engine->initialize_post_group_as_system( $en, array( 'comment_status' ) )['complete'] );
		self::assertSame( array( 'closed', 'closed' ), array( get_post( $en )->comment_status, get_post( $fr )->comment_status ) );
		$this->commit_sync_events();

		$this->wpdb_update_post( $en, array( 'comment_status' => 'open' ) );
		$second = null;
		$repeat = null;
		$events = $this->record_actions(
			array( 'pwmlang_object_synchronized' ),
			function () use ( $engine, $en, &$second, &$repeat ): void {
				$second = $engine->synchronize_post_as_system( $en, array( 'comment_status' ) );
				$repeat = $engine->synchronize_post_as_system( $en, array( 'comment_status' ) );
				$this->commit_sync_events();
			}
		);
		self::assertSame( array( 'open', 'open', $second['id'], 1, '' ), array( get_post( $de )->comment_status, get_post( $fr )->comment_status, $repeat['id'], count( $events ), $events[0]['args'][5] ) );

		$en_only = self::factory()->post->create( array( 'ping_status' => 'closed' ) );
		$fr_only = self::factory()->post->create( array( 'ping_status' => 'open' ) );
		$this->posts->insert_member( $fr_only, 'fr', $this->posts->insert_member( $en_only, 'en' ) );
		$engine->initialize_post_group_as_system( $fr_only, array( 'ping_status' ) );
		self::assertSame( 'closed', get_post( $fr_only )->ping_status );
	}

	public function test_partial_failure_is_visible_and_retry_is_idempotent(): void {
		$fx    = $this->seed_failing_meta_fixture( 'canonical', true );
		$first = $fx['engine']->synchronize_post_as_system( $fx['de'] );
		self::assertFalse( $first['complete'] );
		self::assertSame( array( 'canonical', 'failed', 'RuntimeException' ), array( get_post_meta( $fx['en'], '_pwmlang_test_value', true ), $first['targets'][ (string) $fx['fr'] ]['status'], $first['targets'][ (string) $fx['fr'] ]['error'] ) );
		self::assertArrayNotHasKey( 'values', $fx['engine']->operation( $first['id'] ), 'Operation status must not expose stored field values.' );

		$retry = $fx['engine']->retry_as_system( $first['id'] );
		self::assertTrue( $retry['complete'] );
		self::assertSame( array( 'canonical', 1, 2 ), array( get_post_meta( $fx['fr'], '_pwmlang_test_value', true ), $fx['adapter']->writes[ $fx['en'] ], $fx['adapter']->writes[ $fx['fr'] ] ) );
	}

	public function test_retry_of_partial_operation_never_replays_superseded_source_values(): void {
		$fx  = $this->seed_failing_meta_fixture( 'A', false );
		$old = $fx['engine']->synchronize_post_as_system( $fx['de'] );
		self::assertFalse( $old['complete'] );

		update_post_meta( $fx['de'], '_pwmlang_test_value', 'B' );
		self::assertTrue( $fx['engine']->synchronize_post_as_system( $fx['de'] )['complete'] );
		self::assertSame( array( 'B', 'B' ), array( get_post_meta( $fx['en'], '_pwmlang_test_value', true ), get_post_meta( $fx['fr'], '_pwmlang_test_value', true ) ) );

		$retry = $fx['engine']->retry_as_system( $old['id'] );
		self::assertSame( array( true, true, 'B', 'B' ), array( $retry['complete'], $retry['superseded'], get_post_meta( $fx['en'], '_pwmlang_test_value', true ), get_post_meta( $fx['fr'], '_pwmlang_test_value', true ) ) );
	}

	public function test_mapped_integer_metadata_is_idempotent_against_wordpress_string_storage(): void {
		list( $de, $en ) = $this->seed_linked_posts();
		update_post_meta( $de, '_mapped_id', '42' );
		update_post_meta( $en, '_mapped_id', '0' );
		$this->set_fields( 'post', 'post', array(), array( 'mapped_id' ) );
		$engine = $this->engine( $this->fields( $this->field_filter( 'pwmlang_post_fields', 'mapped_id', $this->meta_field( 'mapped_id', '_mapped_id', true, static fn( mixed $value ): int => (int) $value ) ) ) );

		$writes = 0;
		$first  = null;
		$repeat = null;
		$this->with_action(
			'updated_post_meta',
			static function ( int $_meta_id, int $object_id, string $meta_key ) use ( $en, &$writes ): void {
				if ( $en === $object_id && '_mapped_id' === $meta_key ) {
					++$writes;
				}
			},
			static function () use ( $engine, $de, &$first, &$repeat ): void {
				$first  = $engine->synchronize_post_as_system( $de );
				$repeat = $engine->synchronize_post_as_system( $de );
			},
			10,
			3
		);
		self::assertSame( array( true, $first['id'], '42', 1 ), array( $first['complete'], $repeat['id'], get_post_meta( $en, '_mapped_id', true ), $writes ) );
	}

	public function test_synchronization_event_is_discarded_after_outer_rollback(): void {
		global $wpdb;
		list( $de ) = $this->seed_linked_posts( array( 'comment_status' => 'closed' ), array( 'comment_status' => 'open' ) );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		try {
			$events = $this->record_actions(
				array( 'pwmlang_object_synchronized' ),
				function () use ( $wpdb, $de ): void {
					$this->engine()->synchronize_post_as_system( $de );
					self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
					$wpdb->query( 'ROLLBACK' );
					After_Commit_Publications::discard_deferred( $wpdb );
				}
			);
			self::assertSame( array(), $events );
		} finally {
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_unsupported_operation_values_fail_before_a_token_is_persisted(): void {
		list( $de ) = $this->seed_linked_posts();
		$this->set_fields( 'post', 'post', array(), array( 'unsupported' ) );
		$filter = $this->field_filter( 'pwmlang_post_fields', 'unsupported', new Field_Definition( 'post', 'unsupported', 'Unsupported', $this->unsupported_value_adapter(), true, true ) );
		$this->expectException( RuntimeException::class );
		try {
			$this->engine( $this->fields( $filter, null, null, true ) )->synchronize_post_as_system( $de );
		} finally {
			self::assertSame( array(), get_option( Sync_Engine::OPTION, array() ) );
		}
	}

	public function test_taxonomies_map_available_terms_and_omit_missing_translations(): void {
		list( $post_de, $post_en ) = $this->seed_linked_posts();
		$pair                      = $this->seed_race_term_group();
		$missing_de                = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->terms->insert_member( $this->term_taxonomy_id( $missing_de, 'category' ), $missing_de, 'category', 'de' );
		wp_set_object_terms( $post_de, array( $pair['source_id'], $missing_de ), 'category' );
		$this->set_fields( 'post', 'post', array( 'taxonomy_assignments' ), array() );

		$this->engine()->copy_post( $post_de, $post_en );
		self::assertSame( array( $pair['target_id'] ), wp_get_object_terms( $post_en, 'category', array( 'fields' => 'ids' ) ) );
	}

	public function test_registered_taxonomy_assignment_copies_and_links_only_its_taxonomy_with_translated_terms(): void {
		$fx  = $this->seed_linked_taxonomy_fixture();
		$tag = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$this->set_post_language( $fx['source'], 'de' );
		$this->set_post_language( $fx['target'], 'en' );
		$this->set_term_language( $fx['pair']['source_id'], 'category', 'de' );
		$this->set_term_language( $fx['pair']['target_id'], 'category', 'en' );
		wp_set_object_terms( $fx['target'], array( $tag ), 'post_tag' );
		$this->set_fields( 'post', 'post', array(), array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$fields = $fx['registry']->post_fields( 'post' );
		self::assertArrayHasKey( 'taxonomy_assignment:category', $fields );
		self::assertTrue( $fields['taxonomy_assignment:category']->copy_default() );
		self::assertSame( array( array( $fx['pair']['source_id'] ), array( $fx['pair']['target_id'] ) ), array( $fields['taxonomy_assignment:category']->read( $fx['source'] ), $fields['taxonomy_assignment:category']->map_for_target( array( $fx['pair']['source_id'] ), $fx['source'], $fx['target'], 'en' ) ) );
		self::assertArrayHasKey( 'taxonomy_assignment:category', ( new Sync_Plan( $fx['registry'], Explicit_Dependency_Test_Factory::settings() ) )->copy_fields( 'post', 'post' ) );

		pwmlang_with_language( 'en', static fn() => $fx['engine']->copy_post( $fx['source'], $fx['target'] ) );
		self::assertSame( array( array( $fx['pair']['target_id'] ), array( $tag ) ), array( $this->assigned_term_ids( $fx['target'], 'category' ), array_map( 'intval', wp_get_object_terms( $fx['target'], 'post_tag', array( 'fields' => 'ids' ) ) ) ) );

		wp_set_object_terms( $fx['target'], array(), 'category' );
		self::assertSame( array(), $this->assigned_term_ids( $fx['target'], 'category' ) );
		$linked = $fx['engine']->synchronize_post( $fx['target'], array( 'taxonomy_assignment:category' ) );
		self::assertIsArray( $linked );
		self::assertTrue( $linked['complete'], wp_json_encode( $linked ) );
		self::assertSame( array(), $this->assigned_term_ids( $fx['source'], 'category' ) );
	}

	public function test_registered_taxonomy_assignment_rejects_unavailable_and_unrelated_taxonomies(): void {
		register_taxonomy( 'pwmlang_page_only', array( 'page' ) );
		try {
			$filter = static function ( string $hook, array $values, string $post_type = '' ): array {
				return 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type ? array_combine( array( 'pwmlang_missing', 'pwmlang_page_only' ), array( array( 'copy' => true ), array( 'link' => true ) ) ) : $values;
			};
			$fields = $this->fields( $filter )->post_fields( 'post' );
			self::assertArrayNotHasKey( 'taxonomy_assignment:pwmlang_missing', $fields );
			self::assertArrayNotHasKey( 'taxonomy_assignment:pwmlang_page_only', $fields );
		} finally {
			unregister_taxonomy( 'pwmlang_page_only' );
		}
	}

	public function test_registered_assignment_link_is_a_no_op_for_integrated_and_off_posts_and_preflights_target_permission(): void {
		$fx      = $this->seed_linked_taxonomy_fixture();
		$hooks   = new Sync_Hooks( $fx['engine'], $fx['registry'], $fx['modes'] );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		foreach ( array( Content_Mode::INTEGRATED, null ) as $mode ) {
			$fx['modes']->set_post_mode( 'post', $mode );
			$hooks->post_taxonomy_assignment_changed( $fx['source'], 'category' );
			self::assertSame( array( $fx['preserved'] ), $this->assigned_term_ids( $fx['target'], 'category' ) );
		}

		$fx['modes']->set_post_mode( 'post', Content_Mode::LINKED );
		$this->with_filter( 'map_meta_cap', static fn( array $caps, string $cap, int $mapped_user_id, array $args ): array => ( 'edit_post' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $fx['target'] ) ? array( 'do_not_allow' ) : $caps, static fn() => $hooks->post_taxonomy_assignment_changed( $fx['source'], 'category' ), 10, 4 );
		self::assertSame( array( $fx['preserved'] ), $this->assigned_term_ids( $fx['target'], 'category' ) );
	}

	public function test_registered_link_runs_from_set_object_terms_and_preserves_ids_for_an_off_taxonomy(): void {
		list( $source, $target ) = $this->seed_linked_posts();
		$term                    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		( new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), Explicit_Dependency_Test_Factory::settings() ) )->set_post_mode( 'post', Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->with_filter( 'pwmlang_post_taxonomy_assignments', static fn( array $registrations, string $post_type ): array => 'post' === $post_type ? array_merge( $registrations, array( 'category' => array( 'link' => true ) ) ) : $registrations, static fn() => wp_set_object_terms( $source, array( $term ), 'category' ), 10, 2 );
		self::assertSame( array( $term ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );
	}

	public function test_public_registration_filter_links_a_late_registered_private_taxonomy_through_public_lifecycle(): void {
		global $wpdb;
		$taxonomy = 'pwmlang_private_assignment';
		register_taxonomy( $taxonomy, array( 'post' ), array_combine( array( 'multilanguage', 'public', 'show_ui', 'show_in_rest' ), array( true, false, true, false ) ) );
		$modes = new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), Explicit_Dependency_Test_Factory::settings() );
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( $taxonomy, Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$target = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		list( $source_term, $target_term, $replacement_source, $replacement_target ) = array_map( static fn(): int => self::factory()->term->create( array( 'taxonomy' => $taxonomy ) ), range( 1, 4 ) );
		self::assertTrue( pwmlang_set_post_language( $source, 'en' ) && pwmlang_set_post_language( $target, 'de' ) );
		$this->link_via_rest( 'post', $source, array_combine( array( 'target_id', 'language' ), array( $target, 'de' ) ) );
		foreach ( array( array( $source_term, $target_term ), array( $replacement_source, $replacement_target ) ) as list( $en_term, $de_term ) ) {
			self::assertTrue( pwmlang_set_term_language( $en_term, $taxonomy, 'en' ) && pwmlang_set_term_language( $de_term, $taxonomy, 'de' ) );
			$this->link_via_rest( 'term', $en_term, array_combine( array( 'taxonomy', 'target_id', 'language' ), array( $taxonomy, $de_term, 'de' ) ) );
		}

		$register                       = static fn( array $registrations, string $post_type ): array => 'post' === $post_type ? array_merge( $registrations, array( $taxonomy => array_combine( array( 'copy', 'link' ), array( true, true ) ) ) ) : $registrations;
		$lock_reader                    = $this->fresh_wpdb();
		$source_lock_free_during_target = null;
		$target_lock_held_during_target = null;
		$target_write_count             = 0;
		$observe_target                 = static function ( int $object_id, mixed $_terms, array $_new, string $written_taxonomy ) use ( $target, $taxonomy, $source, $lock_reader, &$source_lock_free_during_target, &$target_lock_held_during_target, &$target_write_count ): void {
			if ( $target !== $object_id || $taxonomy !== $written_taxonomy ) {
				return;
			}
			++$target_write_count;
			$source_lock_free_during_target = 1 === (int) $lock_reader->get_var( $lock_reader->prepare( 'SELECT IS_FREE_LOCK(%s)', 'pwmlang-assign-' . substr( hash( 'sha256', 'post:' . $source . ':' . $taxonomy ), 0, 48 ) ) );
			$target_lock_held_during_target = 0 === (int) $lock_reader->get_var( $lock_reader->prepare( 'SELECT IS_FREE_LOCK(%s)', 'pwmlang-assign-' . substr( hash( 'sha256', 'post:' . $target . ':' . $taxonomy ), 0, 48 ) ) );
		};
		$finalize_source                = null;
		$finalize_source                = static function ( int $object_id, mixed $_terms, array $_new, string $written_taxonomy ) use ( &$finalize_source, $source, $taxonomy, $source_term, $replacement_source, $wpdb ): void {
			if ( $source !== $object_id || $taxonomy !== $written_taxonomy ) {
				return;
			}
			remove_action( 'set_object_terms', $finalize_source, 100 );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id = %d', $wpdb->term_relationships, $source, (int) get_term( $source_term, $taxonomy )->term_taxonomy_id ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (object_id, term_taxonomy_id, term_order) VALUES (%d, %d, 0)', $wpdb->term_relationships, $source, (int) get_term( $replacement_source, $taxonomy )->term_taxonomy_id ) );
			wp_cache_delete( $source, $taxonomy . '_relationships' );
		};
		add_filter( 'pwmlang_post_taxonomy_assignments', $register, 10, 2 );
		add_action( 'set_object_terms', $observe_target, 100, 4 );
		add_action( 'set_object_terms', $finalize_source, 100, 4 );
		try {
			wp_set_object_terms( $source, array( $source_term ), $taxonomy );
			self::assertSame( array( array( $replacement_source ), array( $replacement_target ), true, true ), array( $this->assigned_term_ids( $source, $taxonomy ), $this->assigned_term_ids( $target, $taxonomy ), $source_lock_free_during_target, $target_lock_held_during_target ) );
			wp_set_object_terms( $source, array( $source_term ), $taxonomy );
			self::assertSame( array( $target_term ), $this->assigned_term_ids( $target, $taxonomy ), 'Replacement must remove the previous mapped relationship.' );
			wp_set_object_terms( $source, array(), $taxonomy );
			self::assertSame( array( array(), 3 ), array( $this->assigned_term_ids( $target, $taxonomy ), $target_write_count ) );
		} finally {
			remove_action( 'set_object_terms', $finalize_source, 100 );
			remove_action( 'set_object_terms', $observe_target, 100 );
			remove_filter( 'pwmlang_post_taxonomy_assignments', $register, 10 );
			$lock_reader->close();
			unregister_taxonomy( $taxonomy );
		}
	}

	public function test_status_waits_for_threshold_never_propagates_trash_and_resets_across_relink(): void {
		list( $de, $en ) = $this->seed_linked_posts( array( 'post_status' => 'publish' ), array( 'post_status' => 'draft' ) );
		$this->set_fields( 'post', 'post', array(), array( 'status' ) );
		$engine = $this->engine();

		$engine->synchronize_post_as_system( $de, array( 'status' ) );
		self::assertSame( array( 'draft', '' ), array( get_post_status( $en ), get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) ) );

		$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
		$engine->synchronize_post_as_system( $en, array( 'status' ) );
		$old_group = (string) $this->posts->find_by_object( $en )['group_id'];
		self::assertSame( $old_group, get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );

		$this->wpdb_update_post( $de, array( 'post_status' => 'draft' ) );
		$engine->synchronize_post_as_system( $de, array( 'status' ) );
		self::assertSame( 'draft', get_post_status( $en ) );

		$this->wpdb_update_post( $de, array( 'post_status' => 'trash' ) );
		self::assertNull( $engine->synchronize_post_as_system( $de, array( 'status' ) ) );
		self::assertSame( 'draft', get_post_status( $en ) );

		// Participation does not leak after unlinking and relinking into a new group.
		$this->posts->remove_member_with_outcome( $en );
		$new_de    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$new_group = $this->posts->insert_member( $new_de, 'de' );
		$this->posts->insert_member( $en, 'en', $new_group );
		$this->wpdb_update_post( $en, array( 'post_status' => 'draft' ) );

		$engine->synchronize_post_as_system( $new_de, array( 'status' ) );
		self::assertSame( array( 'draft', $old_group ), array( get_post_status( $en ), get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) ) );

		$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
		$engine->synchronize_post_as_system( $en, array( 'status' ) );
		self::assertSame( $new_group, get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );
	}

	public function test_completed_initialization_reapplies_after_divergence_and_mapper_availability_changes(): void {
		$parent_de     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$parent_en     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		list( , $en )  = $this->seed_linked_posts( array_combine( array( 'post_password', 'post_parent', 'post_type' ), array( 'default-password', $parent_de, 'page' ) ), array_combine( array( 'post_password', 'post_parent', 'post_type' ), array( 'old-password', 0, 'page' ) ) );
		$mapped_parent = 0;
		$this->set_fields( 'post', 'page', array(), array( 'password', 'parent' ) );
		$mapper = static function ( mixed $value ) use ( &$mapped_parent, $parent_de ): int {
			return (int) $value === $parent_de ? $mapped_parent : 0;
		};
		$engine = $this->engine( $this->fields( null, $mapper, $this->term_mapper() ) );

		$engine->initialize_post_group_as_system( $en );
		self::assertSame( array( 'default-password', 0 ), array( get_post( $en )->post_password, get_post( $en )->post_parent ) );

		$this->wpdb_update_post( $en, array( 'post_password' => 'changed-password' ) );
		$engine->initialize_post_group_as_system( $en );
		self::assertSame( 'default-password', get_post( $en )->post_password, 'A completed token must not suppress re-initialization after divergence.' );

		$mapped_parent = $parent_en;
		$engine->initialize_post_group_as_system( $en );
		self::assertSame( $parent_en, get_post( $en )->post_parent, 'A newly available mapped relationship must be applied.' );
	}

	public function test_mixed_link_tracks_pending_status_per_field_until_threshold_crossing(): void {
		list( $de, $en ) = $this->seed_linked_posts( array( 'post_status' => 'publish' ), array( 'post_status' => 'draft' ) );
		update_post_meta( $de, '_integration_linked_text', 'Canonical title-like value' );
		$this->set_fields( 'post', 'post', array(), array( 'linked_text', 'status' ) );
		$engine = $this->engine( $this->fields( $this->field_filter( 'pwmlang_post_fields', 'linked_text', $this->meta_field( 'linked_text', '_integration_linked_text' ) ), $this->post_mapper(), $this->term_mapper() ) );

		$first        = null;
		$first_events = $this->record_actions(
			array( 'pwmlang_object_synchronized' ),
			static function () use ( $engine, $de, &$first ): void {
				$first = $engine->synchronize_post_as_system( $de );
			}
		);
		self::assertSame( array( false, 'pending', 'complete', 'pending', array() ), array( $first['complete'], $first['targets'][ (string) $en ]['status'], $first['targets'][ (string) $en ]['fields']['linked_text']['status'], $first['targets'][ (string) $en ]['fields']['status']['status'], $first_events ) );

		$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
		$retry        = null;
		$retry_events = $this->record_actions(
			array( 'pwmlang_object_synchronized' ),
			function () use ( $engine, $first, &$retry ): void {
				$retry = $engine->retry_as_system( $first['id'] );
				$this->commit_sync_events();
			}
		);
		self::assertSame( array( true, 'complete', 1, array( 'status', 'linked_text' ) ), array( $retry['complete'], $retry['targets'][ (string) $en ]['fields']['status']['status'], count( $retry_events ), $retry_events[0]['args'][3] ) );
	}

	public function test_concurrent_identical_synchronizations_have_one_completion_and_cannot_regress_state(): void {
		$pair = $this->seed_race_term_group( 'canonical', 'old' );
		$this->run_sync_race(
			'pwmlang_sync_race_settings',
			3,
			function ( array $files, string $marker, string $field, string $setting ) use ( $pair ): void {
				$stale = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'stale' );
				$this->wait_for_file( $files[0] );
				$fresh         = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[2], 'fresh' );
				$stale_outcome = $this->finish_worker_json( $stale, $files[1] );
				$fresh_outcome = $this->finish_worker_json( $fresh, $files[2] );

				$reader     = $this->fresh_wpdb( true );
				$operations = $this->read_sync_operations_fresh( $reader );
				self::assertCount( 1, $operations );
				self::assertTrue( reset( $operations )['complete'], 'A stale contender must not replace completed state with pending state: ' . wp_json_encode( compact( 'stale_outcome', 'fresh_outcome', 'operations' ) ) );
				self::assertSame( array( 'canonical', '1' ), array( $this->term_description( $pair['target_tt'], $reader ), $this->read_option_fresh( $reader, $marker ) ) );
			}
		);
	}

	public function test_two_distinct_source_workers_converge_without_deadlock_or_duplicate_completion(): void {
		$pair = $this->seed_race_term_group( 'A', 'B' );
		$this->run_sync_race(
			'pwmlang_sync_distinct_source_settings',
			4,
			function ( array $files, string $marker, string $field, string $setting ) use ( $pair ): void {
				list( $locker, $name ) = $this->lock_group( $pair['group'] );
				$worker_a              = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[2], 'fresh' );
				$worker_b              = $this->spawn_sync_worker( $pair['target_tt'], $field, $setting, $marker, $files[1], $files[3], 'fresh' );
				$this->wait_for_file( $files[0] );
				$this->wait_for_file( $files[1] );
				$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );

				$outcome_a = $this->finish_worker_json( $worker_a, $files[2] );
				$outcome_b = $this->finish_worker_json( $worker_b, $files[3] );
				self::assertTrue( $outcome_a['operation']['complete'] && $outcome_b['operation']['complete'] );
				self::assertNotSame( $outcome_a['operation']['id'], $outcome_b['operation']['id'] );
				self::assertSame( $this->term_description( $pair['source_tt'], $locker ), $this->term_description( $pair['target_tt'], $locker ), wp_json_encode( array_combine( array( 'a', 'b', 'operations' ), array( $outcome_a, $outcome_b, $this->read_sync_operations_fresh( $locker ) ) ) ) );
				self::assertSame( '2', $this->read_option_fresh( $locker, $marker ) );
			}
		);
	}

	public function test_stale_request_cache_cannot_drop_a_distinct_child_operation(): void {
		global $wpdb;
		$this->set_fields( 'term', 'category', array(), array( 'race_value' ) );
		$group_a = $this->seed_race_term_group( 'canonical-A', 'old-A' );
		$group_b = $this->seed_race_term_group( 'canonical-B', 'old-B' );
		$adapter = $this->race_term_adapter( $wpdb );
		$engine  = $this->engine( $this->fields( $this->field_filter( 'pwmlang_term_fields', 'race_value', new Field_Definition( 'term', 'race_value', 'Race value', $adapter, true, true ) ), null, null, true ) );

		$this->run_sync_race(
			'pwmlang_sync_distinct_settings',
			2,
			function ( array $files, string $marker, string $field, string $setting ) use ( $wpdb, $engine, $adapter, $group_a, $group_b ): void {
				$operation_a = $engine->synchronize_term_as_system( $group_a['source_tt'], 'category', array( $field ) );
				self::assertTrue( $operation_a['complete'] );
				$wpdb->query( 'COMMIT' );
				self::assertSame( array( $operation_a['id'] ), array_keys( get_option( Sync_Engine::OPTION, array() ) ) );

				$child_outcome = $this->finish_worker_json( $this->spawn_sync_worker( $group_b['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'fresh' ), $files[1] );
				self::assertTrue( $child_outcome['operation']['complete'] );
				self::assertNotSame( $operation_a['id'], $child_outcome['operation']['id'] );

				$adapter->write( $group_a['target_tt'], 'diverged-A' );
				$wpdb->query( 'COMMIT' );
				self::assertTrue( $engine->synchronize_term_as_system( $group_a['source_tt'], 'category', array( $field ) )['complete'] );

				$persisted = $this->read_sync_operations_fresh( $wpdb );
				self::assertSame( array( $operation_a['id'], $child_outcome['operation']['id'] ), array_keys( $persisted ), 'A request-local option cache must not erase a distinct committed operation.' );
				self::assertSame( array_keys( $persisted ), array_keys( get_option( Sync_Engine::OPTION, array() ) ), 'The exact option cache must be invalidated after the direct committed write.' );
			}
		);
	}

	public function test_group_lock_reads_conflicting_source_edit_only_after_lock_acquisition(): void {
		global $wpdb;
		$pair = $this->seed_race_term_group( 'A', 'old' );
		$this->run_sync_race(
			'pwmlang_sync_group_race_settings',
			2,
			function ( array $files, string $marker, string $field, string $setting ) use ( $wpdb, $pair ): void {
				list( $locker, $name ) = $this->lock_group( $pair['group'] );
				$worker                = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'fresh' );
				$this->wait_for_file( $files[0] );
				$this->wait_for_worker_state( $this->worker_connection_id( $files[0] ), 'User lock' );

				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, 'B', $pair['source_tt'] ) );
				$wpdb->query( 'COMMIT' );
				$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
				$this->finish_worker_json( $worker, $files[1] );
				self::assertSame( 'B', $this->term_description( $pair['target_tt'] ) );
			}
		);
	}

	public function test_sync_reacquires_the_current_group_after_membership_replacement(): void {
		global $wpdb;
		$pair          = $this->seed_race_term_group( 'current', 'old-group' );
		$new_target_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'description' ), array( 'category', 'new-group' ) ) );
		$new_target_tt = $this->term_taxonomy_id( $new_target_id, 'category' );
		$new_group     = $this->terms->insert_member( $new_target_tt, $new_target_id, 'category', 'en' );

		$this->run_sync_race(
			'pwmlang_sync_membership_replacement_settings',
			2,
			function ( array $files, string $marker, string $field, string $setting ) use ( $wpdb, $pair, $new_target_tt, $new_group ): void {
				list( $old_locker, $old_name ) = $this->lock_group( $pair['group'] );
				list( $new_locker, $new_name ) = $this->lock_group( $new_group );
				$worker                        = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'fresh' );
				$this->wait_for_file( $files[0] );
				$connection_id = $this->worker_connection_id( $files[0] );
				$this->wait_for_worker_state( $connection_id, 'User lock' );

				self::assertSame( 1, $old_locker->query( $old_locker->prepare( 'UPDATE %i SET group_id = %s WHERE term_taxonomy_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $new_group, $pair['source_tt'] ) ) );
				$old_locker->get_var( $old_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $old_name ) );
				$this->wait_for_worker_state( $connection_id, 'User lock' );
				self::assertFileDoesNotExist( $files[1], 'Synchronization must wait for the replacement group lock.' );

				$new_locker->get_var( $new_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $new_name ) );
				$outcome = $this->finish_worker_json( $worker, $files[1] );
				self::assertSame( array( $new_group, 'old-group', 'current' ), array( $outcome['operation']['group_id'], $this->term_description( $pair['target_tt'], $old_locker ), $this->term_description( $new_target_tt, $old_locker ) ) );
			}
		);
	}

	public function test_taxonomy_batch_mapper_maps_multiple_taxonomies_in_one_query(): void {
		global $wpdb;
		$category = $this->seed_race_term_group();
		$tag      = $this->seed_race_term_group( 'tag-de', 'tag-en', 'post_tag' );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$measured = $this->count_queries( static fn(): array => $mapper->map( array_combine( array( 'category', 'post_tag' ), array( array( $category['source_id'] ), array( $tag['source_id'] ) ) ), 'en' ) );
		self::assertSame( array( 1, array_combine( array( 'category', 'post_tag' ), array( array( $category['target_id'] ), array( $tag['target_id'] ) ) ) ), array( $measured['count'], $measured['result'] ) );
	}

	public function test_taxonomy_mapping_sql_failure_preserves_assignments_until_retry(): void {
		global $wpdb;
		$fx             = $this->seed_linked_taxonomy_fixture();
		$broken_queries = 0;
		$wpdb->suppress_errors( true );
		try {
			$failed = $this->with_filter(
				'query',
				static function ( string $query ) use ( &$broken_queries ): string {
					if ( str_contains( $query, 'source_tt.taxonomy' ) ) {
						++$broken_queries;

						return 'SELECT * FROM pwmlang_missing_taxonomy_mapping_table';
					}

					return $query;
				},
				static fn(): ?array => $fx['engine']->synchronize_post_as_system( $fx['source'], array( 'taxonomy_assignment:category' ) )
			);
		} finally {
			$wpdb->suppress_errors( false );
		}

		self::assertSame( array( 1, false, 'failed', array( $fx['preserved'] ) ), array( $broken_queries, $failed['complete'], $failed['targets'][ (string) $fx['target'] ]['status'], $this->assigned_term_ids( $fx['target'], 'category' ) ) );
		self::assertTrue( $fx['engine']->retry_as_system( $failed['id'] )['complete'] );
		self::assertSame( array( $fx['pair']['target_id'] ), $this->assigned_term_ids( $fx['target'], 'category' ) );
	}

	public function test_taxonomy_write_failure_after_relationship_mutation_restores_target_until_retry(): void {
		$fx = $this->seed_linked_taxonomy_fixture();
		$this->wpdb_update_post( $fx['source'], array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $fx['target'], array( 'comment_status' => 'open' ) );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status', 'taxonomy_assignment:category' ) );
		$source_before = $this->assigned_term_ids( $fx['source'], 'category' );
		$target_before = $this->assigned_term_ids( $fx['target'], 'category' );

		$throws   = 0;
		$controls = array();
		$failed   = null;
		$fail     = static function ( int $object_id, int $tt_id ) use ( $fx, &$throws ): void {
			if ( $fx['target'] === $object_id && $fx['pair']['target_tt'] === $tt_id ) {
				++$throws;
				throw new RuntimeException( 'Deterministic post-insert relationship failure.' );
			}
		};
		$track    = static function ( string $query ) use ( &$controls ): string {
			if ( 1 === preg_match( '/^(?:SAVEPOINT|ROLLBACK TO SAVEPOINT|RELEASE SAVEPOINT|START TRANSACTION|COMMIT|ROLLBACK) /', $query ) ) {
				$controls[] = $query;
			}

			return $query;
		};
		$this->with_action(
			'added_term_relationship',
			$fail,
			function () use ( $fx, $track, &$failed ): void {
				$failed = $this->with_filter( 'query', $track, static fn(): ?array => $fx['engine']->synchronize_post_as_system( $fx['source'], array( 'comment_status', 'taxonomy_assignment:category' ) ) );
			},
			20,
			2
		);

		self::assertNotEmpty( array_filter( $controls, static fn( string $query ): bool => str_starts_with( $query, 'ROLLBACK' ) ), wp_json_encode( $controls ) );
		self::assertSame( array( 1, false, 'failed', $source_before, $target_before, 'closed', 'open' ), array( $throws, $failed['complete'], $failed['targets'][ (string) $fx['target'] ]['status'], $this->assigned_term_ids( $fx['source'], 'category' ), $this->assigned_term_ids( $fx['target'], 'category' ), get_post( $fx['source'] )->comment_status, get_post( $fx['target'] )->comment_status ) );

		$retried = $fx['engine']->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( array( $fx['pair']['target_id'] ), 'closed' ), array( $this->assigned_term_ids( $fx['target'], 'category' ), get_post( $fx['target'] )->comment_status ) );
	}

	/** @dataProvider target_atomicity_transaction_modes */
	public function test_later_registered_meta_failure_restores_taxonomy_without_replaying_relationship_hooks( bool $transactions ): void {
		$fx = $this->seed_linked_taxonomy_fixture( array( 'category' ), array( 'consumer_atomicity_meta' => $this->meta_field( 'consumer_atomicity_meta', 'consumer_atomicity_meta', false ) ), $transactions );
		update_post_meta( $fx['source'], 'consumer_atomicity_meta', 'source-value' );
		delete_post_meta( $fx['target'], 'consumer_atomicity_meta' );
		$this->set_fields( 'post', 'post', array(), array( 'taxonomy_assignment:category', 'consumer_atomicity_meta' ) );

		$meta_failures       = 0;
		$cached_new_count    = null;
		$target_count_before = (int) get_term( $fx['pair']['target_id'], 'category' )->count;
		$fail_meta           = static function ( int $_meta_id, int $object_id, string $meta_key ) use ( $fx, &$meta_failures, &$cached_new_count ): void {
			if ( $fx['target'] === $object_id && 'consumer_atomicity_meta' === $meta_key && 0 === $meta_failures++ ) {
				$cached_term      = get_term( $fx['pair']['target_id'], 'category' );
				$cached_new_count = $cached_term instanceof WP_Term ? (int) $cached_term->count : -1;
				throw new RuntimeException( 'Deterministic failure after the registered post-meta row was added.' );
			}
		};
		$failed              = null;
		$events              = $this->record_actions(
			array( 'set_object_terms', 'added_term_relationship' ),
			function () use ( $fx, $fail_meta, &$failed ): void {
				$this->with_action(
					'added_post_meta',
					$fail_meta,
					static function () use ( $fx, &$failed ): void {
						$failed = $fx['engine']->synchronize_post_as_system( $fx['source'], array( 'taxonomy_assignment:category', 'consumer_atomicity_meta' ) );
					}
				);
			}
		);
		$set_events          = count( array_filter( $events, static fn( array $e ): bool => 'set_object_terms' === $e['hook'] && $fx['target'] === (int) $e['args'][0] && 'category' === (string) ( $e['args'][3] ?? '' ) ) );
		$added_events        = count( array_filter( $events, static fn( array $e ): bool => 'added_term_relationship' === $e['hook'] && $fx['target'] === (int) $e['args'][0] && 'category' === (string) ( $e['args'][2] ?? '' ) ) );
		$restored_term       = get_term( $fx['pair']['target_id'], 'category' );

		self::assertInstanceOf( WP_Term::class, $restored_term );
		self::assertGreaterThan( $target_count_before, $cached_new_count, 'The later failure must occur after WordPress caches the newly assigned term count.' );
		self::assertSame( array( 1, false, 'failed', 'failed', 'failed', array( $fx['preserved'] ), $target_count_before, false, 1, 1 ), array( $meta_failures, $failed['complete'], $failed['targets'][ (string) $fx['target'] ]['status'], $failed['targets'][ (string) $fx['target'] ]['fields']['taxonomy_assignment:category']['status'], $failed['targets'][ (string) $fx['target'] ]['fields']['consumer_atomicity_meta']['status'], $this->assigned_term_ids( $fx['target'], 'category' ), (int) $restored_term->count, metadata_exists( 'post', $fx['target'], 'consumer_atomicity_meta' ), $set_events, $added_events ) );

		$retried = $fx['engine']->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( array( $fx['pair']['target_id'] ), array( $fx['pair']['source_id'] ), 'source-value', 'source-value' ), array( $this->assigned_term_ids( $fx['target'], 'category' ), $this->assigned_term_ids( $fx['source'], 'category' ), get_post_meta( $fx['target'], 'consumer_atomicity_meta', true ), get_post_meta( $fx['source'], 'consumer_atomicity_meta', true ) ) );
	}

	/** @return array<string, array{bool}> */
	public static function target_atomicity_transaction_modes(): array {
		return array(
			'transaction rollback'  => array( true ),
			'fallback compensation' => array( false ),
		);
	}

	public function test_nested_hook_assignment_outside_reserved_scope_fails_before_sql_and_releases_for_retry(): void {
		$fx         = $this->seed_linked_taxonomy_fixture( array( 'category' ), array(), false );
		$nested_tag = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$old_tag    = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		foreach ( array( $nested_tag, $old_tag ) as $tag_id ) {
			$this->terms->insert_member( $this->term_taxonomy_id( $tag_id, 'post_tag' ), $tag_id, 'post_tag', 'en' );
		}
		wp_set_object_terms( $fx['target'], array( $old_tag ), 'post_tag' );
		$fx['modes']->set_taxonomy_mode( 'post_tag', Content_Mode::LINKED );
		$this->set_fields( 'post', 'post', array(), array( 'taxonomy_assignment:category' ) );

		$attempts = 0;
		$failed   = null;
		$this->with_action(
			'added_term_relationship',
			static function ( int $object_id, int $_tt_id, string $taxonomy ) use ( $fx, $nested_tag, &$attempts ): void {
				if ( $fx['target'] === $object_id && 'category' === $taxonomy && 0 === $attempts++ ) {
					wp_set_object_terms( $fx['target'], array( $nested_tag ), 'post_tag', false );
				}
			},
			static function () use ( $fx, &$failed ): void {
				$failed = $fx['engine']->synchronize_post_as_system( $fx['source'], array( 'taxonomy_assignment:category' ) );
			}
		);

		self::assertSame( array( 1, false, array( $fx['preserved'] ), array( $old_tag ), array( $fx['pair']['source_id'] ) ), array( $attempts, $failed['complete'], $this->assigned_term_ids( $fx['target'], 'category' ), $this->assigned_term_ids( $fx['target'], 'post_tag' ), $this->assigned_term_ids( $fx['source'], 'category' ) ) );
		$this->assert_assign_locks_free( array( 'post:' . $fx['target'] . ':category', 'post:' . $fx['target'] . ':post_tag', 'term:' . $fx['preserved'], 'term:' . $fx['pair']['target_id'], 'term:' . $old_tag, 'term:' . $nested_tag ) );

		$fx['modes']->set_post_mode( 'post', null );
		self::assertIsArray( wp_set_object_terms( $fx['target'], array( $nested_tag ), 'post_tag', false ), 'A failed linked insertion must not poison a later ordinary insertion outside assignment policy.' );
		self::assertSame( array( $nested_tag ), $this->assigned_term_ids( $fx['target'], 'post_tag' ) );
		$fx['modes']->set_post_mode( 'post', Content_Mode::LINKED );
		self::assertIsArray( wp_set_object_terms( $fx['target'], array( $old_tag ), 'post_tag', false ) );
		$retried = $fx['engine']->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( $fx['pair']['target_id'] ), $this->assigned_term_ids( $fx['target'], 'category' ) );
	}

	public function test_two_taxonomy_union_blocks_opposite_order_direct_assignment_until_fallback_restore_releases(): void {
		$tag          = $this->seed_race_term_group( 'tag-de', 'tag-en', 'post_tag' );
		$old_tag      = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$concurrent_a = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$concurrent_b = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		foreach ( array( $concurrent_a, $concurrent_b ) as $concurrent ) {
			$this->terms->insert_member( $this->term_taxonomy_id( $concurrent, 'category' ), $concurrent, 'category', 'en' );
		}
		$fx = $this->seed_linked_taxonomy_fixture(
			array( 'category', 'post_tag' ),
			array( 'consumer_union_meta' => $this->meta_field( 'consumer_union_meta', 'consumer_union_meta', false ) ),
			false,
			before_modes: static function ( int $source, int $target ) use ( $tag, $old_tag ): void {
				wp_set_object_terms( $source, array( $tag['source_id'] ), 'post_tag' );
				wp_set_object_terms( $target, array( $old_tag ), 'post_tag' );
			}
		);
		update_post_meta( $fx['source'], 'consumer_union_meta', 'source-value' );
		delete_post_meta( $fx['target'], 'consumer_union_meta' );
		$this->set_fields( 'post', 'post', array(), array( 'taxonomy_assignment:category', 'taxonomy_assignment:post_tag', 'consumer_union_meta' ) );

		$direct = array( $concurrent_a, $concurrent_b );
		rsort( $direct, SORT_NUMERIC );
		$expected_direct = $direct;
		sort( $expected_direct, SORT_NUMERIC );

		$this->run_blocked_assignment_race(
			$fx,
			'added_post_meta',
			3,
			static fn( int $_meta_id, int $object_id, string $meta_key ): bool => $fx['target'] === $object_id && 'consumer_union_meta' === $meta_key,
			$direct,
			'The direct assignment must wait on the complete target union through fallback restore.',
			'Deterministic failure after the later registered meta write.',
			array( 'taxonomy_assignment:category', 'taxonomy_assignment:post_tag', 'consumer_union_meta' ),
			function ( array $failed ) use ( $fx, $tag, $old_tag, $expected_direct ): void {
				self::assertSame( array( $expected_direct, array( $old_tag ), false, array( $fx['pair']['source_id'] ), array( $tag['source_id'] ) ), array( $this->assigned_term_ids( $fx['target'], 'category' ), $this->assigned_term_ids( $fx['target'], 'post_tag' ), metadata_exists( 'post', $fx['target'], 'consumer_union_meta' ), $this->assigned_term_ids( $fx['source'], 'category' ), $this->assigned_term_ids( $fx['source'], 'post_tag' ) ) );
				$this->assert_assign_locks_free( array( 'post:' . $fx['target'] . ':category', 'post:' . $fx['target'] . ':post_tag' ) );

				$retried = $fx['engine']->retry_as_system( $failed['id'] );
				self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
				self::assertSame( array( array( $fx['pair']['target_id'] ), array( $tag['target_id'] ), 'source-value' ), array( $this->assigned_term_ids( $fx['target'], 'category' ), $this->assigned_term_ids( $fx['target'], 'post_tag' ), get_post_meta( $fx['target'], 'consumer_union_meta', true ) ) );
			},
			array_combine( array( 'category', 'post_tag' ), array( array( $concurrent_a, $concurrent_b ), array( $tag['source_id'], $tag['target_id'], $old_tag ) ) )
		);
	}

	public function test_direct_assignment_cannot_enter_between_taxonomy_snapshot_and_first_target_write(): void {
		$concurrent = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->terms->insert_member( $this->term_taxonomy_id( $concurrent, 'category' ), $concurrent, 'category', 'en' );
		$fx = $this->seed_linked_taxonomy_fixture( array( 'category' ), array(), false, array( 'comment_status' => 'closed' ), array( 'comment_status' => 'open' ) );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status', 'taxonomy_assignment:category' ) );
		$failures = 0;

		$this->run_blocked_assignment_race(
			$fx,
			'post_updated',
			1,
			static function ( int $post_id ) use ( $fx, &$failures ): bool {
				return $fx['target'] === $post_id && 0 === $failures++;
			},
			array( $concurrent ),
			'The direct assignment must not cross the snapshot-to-first-write window.',
			'Deterministic failure in the first sibling write.',
			array( 'comment_status', 'taxonomy_assignment:category' ),
			function ( array $failed ) use ( $fx, $concurrent ): void {
				self::assertSame( array( 'open', 'closed', array( $concurrent ), array( $fx['pair']['source_id'] ) ), array( get_post( $fx['target'] )->comment_status, get_post( $fx['source'] )->comment_status, $this->assigned_term_ids( $fx['target'], 'category' ), $this->assigned_term_ids( $fx['source'], 'category' ) ) );
				$retried = $fx['engine']->retry_as_system( $failed['id'] );
				self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
				self::assertSame( array( 'closed', array( $fx['pair']['target_id'] ) ), array( get_post( $fx['target'] )->comment_status, $this->assigned_term_ids( $fx['target'], 'category' ) ) );
			},
			array( 'category' => array( $concurrent ) )
		);
	}

	public function test_outer_transaction_does_not_defer_real_operation_state_sql_failure(): void {
		global $wpdb;
		list( $source, $target ) = $this->seed_linked_posts( array( 'comment_status' => 'closed' ), array( 'comment_status' => 'open' ) );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$pending = After_Commit_Publications::pending_publications( $wpdb );
		$thrown  = null;
		$wpdb->suppress_errors( true );
		try {
			$events = $this->with_filter(
				'query',
				static fn( string $query ): string => ( str_contains( $query, Sync_Engine::OPTION ) && str_contains( $query, 'SELECT option_value, autoload' ) ) ? 'SELECT option_value, autoload FROM pwmlang_missing_sync_state_table' : $query,
				function () use ( $source, &$thrown ): array {
					return $this->record_actions(
						array( 'pwmlang_object_synchronized' ),
						function () use ( $source, &$thrown ): void {
							try {
								$this->engine()->synchronize_post_as_system( $source );
							} catch ( RuntimeException $error ) {
								$thrown = $error;
							}
						}
					);
				}
			);
		} finally {
			$wpdb->suppress_errors( false );
		}
		self::assertInstanceOf( RuntimeException::class, $thrown );
		self::assertSame( array( 'open', array(), $pending ), array( get_post( $target )->comment_status, $events, After_Commit_Publications::pending_publications( $wpdb ) ) );
	}

	public function test_outer_repeatable_read_never_writes_a_replaced_target_membership(): void {
		global $wpdb;
		$pair          = $this->seed_race_term_group( 'canonical', 'old-unlinked' );
		$new_target_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'description' ), array( 'category', 'new-member' ) ) );
		$new_tt        = $this->term_taxonomy_id( $new_target_id, 'category' );

		$this->run_sync_race(
			'pwmlang_sync_outer_group_settings',
			2,
			function ( array $files, string $marker, string $field, string $setting ) use ( $wpdb, $pair, $new_target_id, $new_tt ): void {
				$mover  = $this->fresh_wpdb( true );
				$worker = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'outer_group_wait' );
				$this->wait_for_trace( $files[0], 'snapshot' );

				$table = $wpdb->prefix . 'pwmlang_term_translations';
				$mover->query( 'START TRANSACTION' );
				self::assertSame( 1, $mover->delete( $table, array( 'term_taxonomy_id' => $pair['target_tt'] ), array( '%d' ) ) );
				self::assertSame( 1, $mover->insert( $table, array_combine( array( 'group_id', 'term_taxonomy_id', 'term_id', 'taxonomy', 'language', 'created_at' ), array( $pair['group'], $new_tt, $new_target_id, 'category', 'en', gmdate( 'Y-m-d H:i:s' ) ) ), array( '%s', '%d', '%d', '%s', '%s', '%s' ) ) );
				$mover->query( 'COMMIT' );

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local IPC release trigger.
				touch( $files[0] . '.go' );
				$outcome = $this->finish_worker_json( $worker, $files[1], false );
				self::assertStringContainsString( Repository_Conflict::class, $outcome['error'] ?? '', wp_json_encode( $outcome ) );
				self::assertSame( array( 'old-unlinked', 'new-member' ), array( $this->term_description( $pair['target_tt'] ), $this->term_description( $new_tt ) ) );

				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				$this->set_fields( 'term', 'category', array(), array( $field ) );
				$fresh = $this->engine( $this->fields( $this->field_filter( 'pwmlang_term_fields', $field, new Field_Definition( 'term', $field, 'Race value', $this->race_term_adapter( $wpdb ), true, true ) ), null, null, true ) )->synchronize_term_as_system( $pair['source_tt'], 'category', array( $field ) );
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( array( true, 'canonical', 'old-unlinked' ), array( $fresh['complete'], $this->term_description( $new_tt ), $this->term_description( $pair['target_tt'] ) ) );
			}
		);
	}

	public function test_outer_repeatable_read_rejects_membership_move_without_nesting_new_group_lock(): void {
		global $wpdb;
		$pair          = $this->seed_race_term_group( 'current', 'old-target' );
		$new_target_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$new_group     = $this->terms->insert_member( $this->term_taxonomy_id( $new_target_id, 'category' ), $new_target_id, 'category', 'en' );

		$this->run_sync_race(
			'pwmlang_sync_outer_membership_settings',
			2,
			function ( array $files, string $marker, string $field, string $setting ) use ( $wpdb, $pair, $new_group ): void {
				$mover = $this->fresh_wpdb( true );
				$this->lock_group( $new_group );
				$worker = $this->spawn_sync_worker( $pair['source_tt'], $field, $setting, $marker, $files[0], $files[1], 'outer_membership_wait' );
				$this->wait_for_trace( $files[0], 'snapshot' );

				self::assertSame( 1, $mover->query( $mover->prepare( 'UPDATE %i SET group_id = %s WHERE term_taxonomy_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $new_group, $pair['source_tt'] ) ) );
				$started = microtime( true );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local IPC release trigger.
				touch( $files[0] . '.go' );
				$outcome = $this->finish_worker_json( $worker, $files[1], false );
				self::assertLessThan( 1.5, microtime( true ) - $started, 'The worker must not wait on the new group lock.' );
				self::assertStringContainsString( Repository_Conflict::class, $outcome['error'] ?? '', wp_json_encode( $outcome ) );
			}
		);
	}

	/** @dataProvider outer_state_commit_outcome_provider */
	public function test_outer_repeatable_read_persists_or_discards_deferred_state_by_commit_outcome( string $mode, bool $commits ): void {
		$group_a = $this->seed_race_term_group( 'canonical-A', 'old-A' );
		$group_b = $this->seed_race_term_group( 'canonical-B', 'old-B' );

		$this->run_sync_race(
			'pwmlang_sync_outer_state_settings',
			4,
			function ( array $files, string $marker, string $field, string $setting ) use ( $group_a, $group_b, $mode, $commits ): void {
				$outer = $this->spawn_sync_worker( $group_a['source_tt'], $field, $setting, $marker, $files[0], $files[2], $mode );
				$this->wait_for_trace( $files[0], 'snapshot' );
				$outcome_b = $this->finish_worker_json( $this->spawn_sync_worker( $group_b['source_tt'], $field, $setting, $marker, $files[1], $files[3], 'fresh' ), $files[3] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local IPC release trigger.
				touch( $files[0] . '.go' );
				$outcome_a  = $this->finish_worker_json( $outer, $files[2] );
				$reader     = $this->fresh_wpdb( true );
				$operations = $this->read_sync_operations_fresh( $reader );
				self::assertArrayHasKey( $outcome_b['operation']['id'], $operations );
				if ( $commits ) {
					self::assertArrayHasKey( $outcome_a['operation']['id'], $operations );
					self::assertSame( '2', $this->read_option_fresh( $reader, $marker ) );
				} else {
					self::assertArrayNotHasKey( $outcome_a['operation']['id'], $operations, wp_json_encode( $outcome_a ) );
					self::assertSame( array( '1', 'old-A' ), array( $this->read_option_fresh( $reader, $marker ), $this->term_description( $group_a['target_tt'] ) ) );
				}
			}
		);
	}

	/** @return array<string, array{string, bool}> */
	public function outer_state_commit_outcome_provider(): array {
		return array(
			'commit'           => array( 'outer_wait', true ),
			'rollback'         => array( 'outer_rollback_wait', false ),
			'unknown shutdown' => array( 'outer_unknown_wait', false ),
		);
	}

	/** @dataProvider membership_mutation_modes */
	public function test_outer_transaction_keeps_group_locked_against_membership_mutations( string $mode ): void {
		global $wpdb;
		list( $source, $target ) = $this->seed_linked_posts( array_combine( array( 'post_status', 'comment_status' ), array( 'publish', 'closed' ) ), array_combine( array( 'post_status', 'comment_status' ), array( 'publish', 'open' ) ) );
		$group                   = (string) $this->posts->find_by_object( $source )['group_id'];
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$worker_post = $target;
		$language    = 'fr';
		if ( 'replace' === $mode ) {
			$worker_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			$this->posts->insert_member( $worker_post, 'fr' );
			$language = 'en';
		}

		$this->with_temp_files(
			2,
			function ( string $ready, string $result ) use ( $wpdb, $source, $worker_post, $group, $language, $mode ): void {
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				$wpdb->query( 'START TRANSACTION' );
				self::assertTrue( $this->engine()->synchronize_post_as_system( $source, array( 'comment_status' ) )['complete'] );
				$worker = $this->spawn_helper_worker( 'concurrent-post-membership-worker.php', array( $mode, (string) $worker_post, $group, $language, $ready, $result, '-', '-' ) );
				try {
					$this->wait_for_file( $ready );
					$this->wait_for_mysql_lock_waiter( Group_Lock::name( $group ) );
					self::assertFileDoesNotExist( $result, "The {$mode} mutation crossed synchronization's unresolved outer transaction." );
					$wpdb->query( 'COMMIT' );
					After_Commit_Publications::flush_deferred( $wpdb );
					self::assertTrue( $this->finish_worker_json( $worker, $result )['result'] );
				} finally {
					$this->cleanup_race_resources();
					After_Commit_Publications::discard_deferred( $wpdb );
					$wpdb->query( 'ROLLBACK' );
					$wpdb->query( 'START TRANSACTION' );
				}
			}
		);
	}

	/** @return array<string, array{string}> */
	public function membership_mutation_modes(): array {
		return array(
			'unlink'  => array( 'remove' ),
			'change'  => array( 'change' ),
			'replace' => array( 'replace' ),
		);
	}

	/**
	 * @param array<string, mixed> ...$arg_sets Post factory overrides per language (de, en, fr).
	 * @return array<int, int>
	 */
	private function seed_linked_posts( array ...$arg_sets ): array {
		$codes = array( 'de', 'en', 'fr' );
		$ids   = array_map( static fn( array $args ): int => self::factory()->post->create( $args ), array() === $arg_sets ? array( array(), array() ) : $arg_sets );
		$group = null;
		foreach ( $ids as $index => $post_id ) {
			$group = $this->posts->insert_member( $post_id, $codes[ $index ], $group );
		}

		return $ids;
	}

	/** @return array{de: int, en: int, fr: int, adapter: Field_Adapter, engine: Sync_Engine} */
	private function seed_failing_meta_fixture( string $initial_value, bool $with_throwing_validator ): array {
		list( $de, $en, $fr ) = $this->seed_linked_posts( array(), array(), array() );
		update_post_meta( $de, '_pwmlang_test_value', $initial_value );
		$this->set_fields( 'post', 'post', array(), array( 'integration_value' ) );
		$adapter   = $this->failing_meta_adapter( $fr );
		$validator = $with_throwing_validator
		? static function (): bool {
			throw new RuntimeException( 'Validator must not run for stored values.' );
		}
		: null;
		$engine    = $this->engine( $this->fields( $this->field_filter( 'pwmlang_post_fields', 'integration_value', new Field_Definition( 'post', 'integration_value', 'Integration value', $adapter, true, true, $validator ) ), $with_throwing_validator ? $this->post_mapper() : null, $with_throwing_validator ? $this->term_mapper() : null, true ) );

		return compact( 'de', 'en', 'fr', 'adapter', 'engine' );
	}

	/**
	 * @param array<int, string>                  $taxonomies   Linked taxonomies to register.
	 * @param array<string, array<string, mixed>> $extra_fields Additional post field definitions.
	 * @param array<string, mixed>                $source_args  Source post factory args.
	 * @param array<string, mixed>                $target_args  Target post factory args.
	 * @param (callable(int, int): void)|null     $before_modes Optional setup run before linking content modes.
	 * @return array{source: int, target: int, pair: array<string, mixed>, preserved: int, modes: Content_Mode_Registry, registry: Field_Registry, engine: Sync_Engine}
	 */
	private function seed_linked_taxonomy_fixture( array $taxonomies = array( 'category' ), array $extra_fields = array(), bool $transactions = true, array $source_args = array(), array $target_args = array(), ?callable $before_modes = null ): array {
		global $wpdb;
		list( $source, $target ) = $this->seed_linked_posts( $source_args, $target_args );
		$pair                    = $this->seed_race_term_group();
		$preserved               = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		wp_set_object_terms( $source, array( $pair['source_id'] ), 'category' );
		wp_set_object_terms( $target, array( $preserved ), 'category' );
		if ( null !== $before_modes ) {
			$before_modes( $source, $target );
		}

		$modes = new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), Explicit_Dependency_Test_Factory::settings() );
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$registrations = array();
		foreach ( $taxonomies as $taxonomy ) {
			$modes->set_taxonomy_mode( $taxonomy, Content_Mode::LINKED );
			$registrations[ $taxonomy ] = array_combine( array( 'copy', 'link' ), array( true, true ) );
		}
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$filter   = static function ( string $hook, array $values, string $post_type = '' ) use ( $registrations, $extra_fields ): array {
			return ( 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type ) ? $registrations : ( ( 'pwmlang_post_fields' === $hook && 'post' === $post_type ) ? array_merge( $values, $extra_fields ) : $values );
		};
		$registry = $this->fields( $filter, $this->post_mapper(), $this->term_mapper(), false, array( $mapper, 'map' ), array( $modes, 'is_linked_taxonomy' ) );
		$engine   = $this->engine( $registry, $transactions ? null : new Transaction( $wpdb, array( $wpdb->posts ), support_reader: static fn(): bool => false ) );

		return compact( 'source', 'target', 'pair', 'preserved', 'modes', 'registry', 'engine' );
	}

	/**
	 * @param array<string, mixed>           $fx            Fixture from seed_linked_taxonomy_fixture().
	 * @param array<int, int>                $term_ids      Term IDs for direct worker assignment.
	 * @param array<int, string>             $sync_fields   Fields passed to synchronize_post_as_system().
	 * @param array<string, array<int, int>> $extra_cleanup Additional committed terms to delete per taxonomy.
	 */
	private function run_blocked_assignment_race( array $fx, string $hook, int $hook_args, callable $should_trigger, array $term_ids, string $wait_message, string $failure_message, array $sync_fields, callable $assert_and_retry, array $extra_cleanup ): void {
		$this->with_temp_files(
			3,
			function ( string $ready, string $release, string $result ) use ( $fx, $hook, $hook_args, $should_trigger, $term_ids, $wait_message, $failure_message, $sync_fields, $assert_and_retry, $extra_cleanup ): void {
				$worker  = null;
				$failure = function ( mixed ...$args ) use ( $fx, $should_trigger, $term_ids, $ready, $release, $result, $wait_message, $failure_message, &$worker ): void {
					if ( ! $should_trigger( ...$args ) ) {
						return;
					}
					$op     = array_combine( array( 'type', 'post_id', 'term_ids', 'taxonomy', 'suppress_sync' ), array( 'assign', $fx['target'], $term_ids, 'category', true ) );
					$worker = $this->spawn_helper_worker( 'concurrent-term-assignment-worker.php', array( (string) get_current_user_id(), wp_json_encode( $op, JSON_THROW_ON_ERROR ), $ready, $release, $result ) );
					$this->wait_for_file( $ready );
					$this->wait_for_mysql_lock_waiter( 'pwmlang-assign-' . substr( hash( 'sha256', 'post:' . $fx['target'] . ':category' ), 0, 48 ) );
					self::assertFileDoesNotExist( $result, $wait_message );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Deterministic test exception message.
					throw new RuntimeException( $failure_message );
				};
				$this->without_test_transaction(
					function () use ( $fx, $hook, $hook_args, $failure, $sync_fields, $result, $assert_and_retry, &$worker ): void {
						$failed = null;
						$this->with_action(
							$hook,
							$failure,
							static function () use ( $fx, $sync_fields, &$failed ): void {
								$failed = $fx['engine']->synchronize_post_as_system( $fx['source'], $sync_fields );
							},
							20,
							$hook_args
						);
						self::assertIsArray( $worker );
						$outcome = $this->finish_worker_json( $worker, $result, false );
						self::assertTrue( $outcome['success'] ?? false, wp_json_encode( $outcome ) );
						self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
						$assert_and_retry( $failed );
					},
					function () use ( $fx, $extra_cleanup ): void {
						$this->cleanup_race_resources();
						wp_delete_post( $fx['target'], true );
						wp_delete_post( $fx['source'], true );
						$terms             = $extra_cleanup;
						$terms['category'] = array_merge( array( $fx['pair']['source_id'], $fx['pair']['target_id'], $fx['preserved'] ), $terms['category'] ?? array() );
						foreach ( $terms as $taxonomy => $ids ) {
							array_map( static fn( int $term_id ) => wp_delete_term( $term_id, $taxonomy ), $ids );
						}
						delete_option( Sync_Engine::OPTION );
					}
				);
			}
		);
	}

	/** @return array{source_id: int, target_id: int, source_tt: int, target_tt: int, group: string} */
	private function seed_race_term_group( string $source_description = 'canonical', string $target_description = 'old', string $taxonomy = 'category' ): array {
		$source_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'description' ), array( $taxonomy, $source_description ) ) );
		$target_id = self::factory()->term->create( array_combine( array( 'taxonomy', 'description' ), array( $taxonomy, $target_description ) ) );
		$source_tt = $this->term_taxonomy_id( $source_id, $taxonomy );
		$target_tt = $this->term_taxonomy_id( $target_id, $taxonomy );
		$group     = $this->terms->insert_member( $source_tt, $source_id, $taxonomy, 'de' );
		$this->terms->insert_member( $target_tt, $target_id, $taxonomy, 'en', $group );

		return compact( 'source_id', 'target_id', 'source_tt', 'target_tt', 'group' );
	}

	private function run_sync_race( string $setting, int $temp_files, callable $callback, string $field = 'race_value' ): void {
		global $wpdb;
		$marker = $setting . '_' . wp_generate_uuid4();
		update_option( $setting, array( 'field_selections' => array( 'term' => array( 'category' => array_combine( array( 'copy', 'link' ), array( array(), array( $field ) ) ) ) ) ), false );
		delete_option( $marker );

		$this->with_temp_files(
			$temp_files,
			function ( array $files ) use ( $wpdb, $callback, $marker, $field, $setting ): void {
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				try {
					$callback( $files, $marker, $field, $setting );
				} finally {
					$this->cleanup_race_resources();
					foreach ( $files as $path ) {
						if ( file_exists( $path . '.go' ) ) {
							wp_delete_file( $path . '.go' );
						}
					}
					delete_option( $marker );
					delete_option( $setting );
					$wpdb->query( 'START TRANSACTION' );
				}
			}
		);
	}

	private function cleanup_race_resources(): void {
		foreach ( $this->active_locks as list( $db, $lock_name ) ) {
			$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
		foreach ( $this->active_dbs as $db ) {
			$db->query( 'ROLLBACK' );
			$db->close();
		}
		foreach ( $this->active_workers as $worker ) {
			$this->terminate_worker( $worker );
		}
		$this->active_locks   = array();
		$this->active_dbs     = array();
		$this->active_workers = array();
	}

	/** @return array{0: wpdb, 1: string} */
	private function lock_group( string $group_id ): array {
		$locker = $this->fresh_wpdb( true );
		$name   = Group_Lock::name( $group_id );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) );
		$this->active_locks[] = array( $locker, $name );

		return array( $locker, $name );
	}

	/** @param array<int, string> $lock_keys Assign lock keys. */
	private function assert_assign_locks_free( array $lock_keys ): void {
		$observer = $this->fresh_wpdb();
		try {
			foreach ( $lock_keys as $key ) {
				$name = 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 );
				self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) ), $key );
				$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		} finally {
			$observer->close();
		}
	}

	private function with_action( string $hook, callable $listener, callable $body, int $priority = 20, int $args = 3 ): void {
		add_action( $hook, $listener, $priority, $args );
		try {
			$body();
		} finally {
			remove_action( $hook, $listener, $priority );
		}
	}

	/** @return array<string, mixed> */
	private function meta_field( string $key, string $meta_key, bool $copy = true, ?callable $mapper = null ): array {
		$spec = array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link' ), array( $key, $key, 'post_meta', $meta_key, $copy, true ) );

		return null === $mapper ? $spec : array_merge( $spec, array( 'mapper' => $mapper ) );
	}

	/** @return array<string, mixed> */
	private function read_sync_operations_fresh( wpdb $reader ): array {
		$operations = maybe_unserialize( $this->read_option_fresh( $reader, Sync_Engine::OPTION ) );
		self::assertIsArray( $operations );

		return $operations;
	}

	private function read_option_fresh( wpdb $reader, string $option ): string {
		return (string) $reader->get_var( $reader->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $reader->options, $option ) );
	}

	private function fresh_wpdb( bool $track = false ): wpdb {
		global $wpdb;
		$connection = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( $wpdb->prefix );
		if ( $track ) {
			$this->active_dbs[] = $connection;
		}

		return $connection;
	}

	/**
	 * @param array<int, scalar> $extra_args Script-specific arguments appended after DB/WP prefix args.
	 * @return array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string}
	 */
	private function spawn_helper_worker( string $script, array $extra_args ): array {
		global $wpdb;
		$worker = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/' . $script, array_merge( array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix ), $extra_args ) );
		$this->active_workers[ (int) $worker['process'] ] = $worker;

		return $worker;
	}

	/** @return array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string} */
	private function spawn_sync_worker( int $source_id, string $field_key, string $settings_option, string $marker, string $ready_file, string $result_file, string $mode ): array {
		return $this->spawn_helper_worker( 'concurrent-sync-worker.php', array( (string) $source_id, 'category', $marker, $ready_file, $result_file, $mode, $field_key, $settings_option ) );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string} $worker Worker handle.
	 * @return array<string, mixed>
	 */
	private function finish_worker_json( array $worker, string $result_file, bool $assert_no_error = true ): array {
		unset( $this->active_workers[ (int) $worker['process'] ] );
		$completed = $this->finish_worker( $worker, 10.0 );
		self::assertSame( 0, $completed['exit_code'], $completed['stdout'] . "\n" . $completed['stderr'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC result file.
		$outcome = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
		if ( $assert_no_error ) {
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
		}

		return $outcome;
	}

	private function wait_for_trace( string $file, string $needle ): void {
		$deadline = microtime( true ) + 5.0;
		while ( microtime( true ) < $deadline ) {
			clearstatcache( true, $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC trace file.
			if ( file_exists( $file ) && str_contains( (string) file_get_contents( $file ), $needle ) ) {
				return;
			}
			usleep( 5000 );
		}
		self::assertFileExists( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC trace file.
		self::assertStringContainsString( $needle, (string) file_get_contents( $file ) );
	}

	private function worker_connection_id( string $ready_file ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC trace file.
		self::assertSame( 1, preg_match( '/^boot:(\d+)/', (string) file_get_contents( $ready_file ), $matches ) );

		return (int) $matches[1];
	}

	private function wait_for_worker_state( int $connection_id, string $expected ): void {
		global $wpdb;
		$deadline = microtime( true ) + 5.0;
		do {
			$state = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = %d', $connection_id ) );
			if ( $expected === $state ) {
				return;
			}
			usleep( 5000 );
		} while ( microtime( true ) < $deadline );
		self::assertSame( $expected, $state );
	}

	/** @param Field_Definition|array<string, mixed> $definition Field definition. */
	private function field_filter( string $hook_name, string $field_key, Field_Definition|array $definition ): Closure {
		return static fn( string $hook, array $fields ): array => $hook_name === $hook ? array_merge( $fields, array( $field_key => $definition ) ) : $fields;
	}

	private function engine( ?Field_Registry $registry = null, ?Transaction $transaction = null ): Sync_Engine {
		global $wpdb;
		return new Sync_Engine( new Sync_Plan( $registry ?? $this->fields( null, $this->post_mapper(), $this->term_mapper() ), Explicit_Dependency_Test_Factory::settings() ), $this->posts, $this->terms, $this->languages->catalog, $this->languages->availability, new Group_Lock( $wpdb, $transaction ), $wpdb, $transaction );
	}

	private function fields( ?callable $filter = null, ?callable $post_id_mapper = null, ?callable $term_id_mapper = null, bool $allow_object_registrations = false, ?callable $term_assignment_mapper = null, ?callable $taxonomy_is_linked = null ): Field_Registry {
		global $wpdb;
		return new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ), filter: $filter, post_id_mapper: $post_id_mapper, term_id_mapper: $term_id_mapper, allow_object_registrations: $allow_object_registrations, term_assignment_mapper: $term_assignment_mapper, taxonomy_is_linked: $taxonomy_is_linked );
	}

	/** @return array<int, int> */
	private function assigned_term_ids( int $post_id, string $taxonomy ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, $taxonomy ) ) );
	}

	private function commit_sync_events(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
	}

	/** @param array<string, mixed> $payload REST payload. */
	private function link_via_rest( string $kind, int $source_id, array $payload ): void {
		$response = $this->rest_json( 'POST', '/pwmlang/v1/translations/' . $kind . '/' . $source_id . '/link', $payload );
		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function member_in_group( Post_Translation_Repository|Term_Translation_Repository $repo, int $object_id, string $language, string $col ): ?int {
		$row = 0 < $object_id ? $repo->find_by_object( $object_id ) : null;
		foreach ( null === $row ? array() : $repo->find_group( (string) $row['group_id'] ) as $member ) {
			if ( $language === (string) $member['language'] ) {
				return (int) $member[ $col ];
			}
		}

		return null;
	}

	private function post_mapper(): callable {
		return fn( mixed $value, int $_s, int $_t, string $language ): int => $this->member_in_group( $this->posts, (int) $value, $language, 'post_id' ) ?? 0;
	}

	private function term_mapper(): callable {
		return fn( int $term_id, string $taxonomy, string $language ): ?int => $this->member_in_group( $this->terms, $this->term_taxonomy_id( $term_id, $taxonomy ), $language, 'term_id' );
	}

	/**
	 * @param array<int, string> $copy Copy selections.
	 * @param array<int, string> $link Link selections.
	 */
	private function set_fields( string $kind, string $type, array $copy, array $link ): void {
		$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections'][ $kind ][ $type ] = compact( 'copy', 'link' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
	}

	/** @param array<string, scalar> $fields Fields. */
	private function wpdb_update_post( int $post_id, array $fields ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	private function term_description( int $term_taxonomy_id, ?wpdb $connection = null ): string {
		global $wpdb;
		$db = $connection ?? $wpdb;

		return (string) $db->get_var( $db->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $db->term_taxonomy, $term_taxonomy_id ) );
	}

	private function failing_meta_adapter( int $fail_id ): Field_Adapter {
		return new class( $fail_id ) implements Field_Adapter {
			/** @var array<int, int> */
			public array $writes = array();
			private bool $failed = false;

			public function __construct( private int $fail_id ) {}

			public function read( int $object_id ): mixed {
				return get_post_meta( $object_id, '_pwmlang_test_value', true );
			}

			public function write( int $object_id, mixed $value ): void {
				$this->writes[ $object_id ] = ( $this->writes[ $object_id ] ?? 0 ) + 1;
				if ( $object_id === $this->fail_id && ! $this->failed ) {
					$this->failed = true;
					throw new RuntimeException( 'Deliberate first-pass failure.' );
				}
				update_post_meta( $object_id, '_pwmlang_test_value', $value );
			}
		};
	}

	private function race_term_adapter( wpdb $database ): Field_Adapter {
		return new class( $database ) implements Field_Adapter {
			public function __construct( private wpdb $database ) {}

			public function read( int $object_id ): string {
				return (string) $this->database->get_var( $this->database->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $this->database->term_taxonomy, $object_id ) );
			}

			public function write( int $object_id, mixed $value ): void {
				$this->database->query( $this->database->prepare( 'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d', $this->database->term_taxonomy, (string) $value, $object_id ) );
			}
		};
	}

	private function unsupported_value_adapter(): Field_Adapter {
		return new class() implements Field_Adapter {
			/** @var resource */
			private $value;

			public function __construct() {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Synthetic unserializable resource fixture.
				$this->value = fopen( 'php://memory', 'r+' );
			}

			public function __destruct() {
				if ( is_resource( $this->value ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing synthetic memory stream fixture.
					fclose( $this->value );
				}
			}

			public function read( int $object_id ): mixed {
				unset( $object_id );

				return $this->value;
			}

			public function write( int $object_id, mixed $value ): void {
				unset( $object_id, $value );
			}
		};
	}
}
