<?php
/**
 * Post synchronization integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Hooks;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Post_Synchronization_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Post_Translation_Repository $posts;

	private Term_Translation_Repository $terms;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Sync_Engine::OPTION );
		wp_cache_flush();
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en', 'fr' ) as $position => $code ) {
			$this->languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_CH',
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->languages->set_default( 'de' );
		$this->posts = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->terms = Explicit_Dependency_Test_Factory::terms( $wpdb );
	}

	public function test_copy_once_preserves_exact_values_and_maps_missing_relationships_to_empty(): void {
		$parent_de = self::factory()->post->create( array( 'post_title' => 'Parent DE', 'post_type' => 'page' ) );
		$parent_en = self::factory()->post->create( array( 'post_title' => 'Parent EN', 'post_type' => 'page' ) );
		$source    = self::factory()->post->create(
			array(
				'post_title'   => 'Rock & Roll',
				'post_content' => '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->',
				'post_excerpt' => '“Exact”',
				'post_parent'  => $parent_de,
				'post_type'    => 'page',
			)
		);
		$target    = self::factory()->post->create(
			array(
				'post_title'  => 'Old',
				'post_parent' => 999,
				'post_type'   => 'page',
			)
		);
		$this->group_posts( $parent_de, $parent_en );
		$this->group_posts( $source, $target );
		$this->set_fields( 'post', 'page', array( 'title', 'content', 'excerpt', 'parent', 'featured_image' ), array() );

		$engine = $this->engine();
		add_post_type_support( 'page', 'excerpt' );
		try {
			$engine->copy_post( $source, $target );
		} finally {
			remove_post_type_support( 'page', 'excerpt' );
		}
		$original = get_post( $source );
		$copied   = get_post( $target );

		self::assertSame( $original->post_title, $copied->post_title );
		self::assertSame( $original->post_content, $copied->post_content );
		self::assertSame( $original->post_excerpt, $copied->post_excerpt );
		self::assertSame( $parent_en, $copied->post_parent );
		self::assertSame( '', get_post_meta( $target, '_thumbnail_id', true ), 'A missing translated attachment is omitted.' );
	}

	public function test_user_propagation_preflights_every_exact_target_before_any_write(): void {
		$source     = self::factory()->post->create();
		$authorized = self::factory()->post->create();
		$denied     = self::factory()->post->create();
		$this->group_posts( $source, $authorized, $denied );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$this->wpdb_update_post( $source, array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $authorized, array( 'comment_status' => 'open' ) );
		$this->wpdb_update_post( $denied, array( 'comment_status' => 'open' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $denied, $user_id ): array {
			if ( 'edit_post' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $denied ) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		try {
			self::assertNull( $this->engine()->synchronize_post( $source, array( 'comment_status' ) ) );
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}

		self::assertSame( 'open', get_post( $authorized )->comment_status );
		self::assertSame( 'open', get_post( $denied )->comment_status );

		$system_result = $this->engine()->synchronize_post_as_system( $source, array( 'comment_status' ) );
		self::assertIsArray( $system_result );
		self::assertSame( 'closed', get_post( $authorized )->comment_status );
		self::assertSame( 'closed', get_post( $denied )->comment_status );
	}

	public function test_link_initialization_uses_default_member_then_updates_bidirectionally_without_duplicate_writes(): void {
		$de = self::factory()->post->create( array( 'post_excerpt' => 'Default exact' ) );
		$en = self::factory()->post->create( array( 'post_excerpt' => 'English old' ) );
		$fr = self::factory()->post->create( array( 'post_excerpt' => 'French old' ) );
		$this->group_posts( $de, $en, $fr );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$this->wpdb_update_post( $de, array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $en, array( 'comment_status' => 'open' ) );
		$this->wpdb_update_post( $fr, array( 'comment_status' => 'open' ) );

		$engine = $this->engine();
		$first  = $engine->initialize_post_group_as_system( $en, array( 'comment_status' ) );
		self::assertTrue( $first['complete'] );
		self::assertSame( 'closed', get_post( $en )->comment_status );
		self::assertSame( 'closed', get_post( $fr )->comment_status );
		$this->commit_sync_events();

		$this->wpdb_update_post( $en, array( 'comment_status' => 'open' ) );
		$events   = array();
		$listener = static function ( string $kind, int $source, array $targets, array $keys, string $operation, string $taxonomy ) use ( &$events ): void {
			$events[] = compact( 'kind', 'source', 'targets', 'keys', 'operation', 'taxonomy' );
		};
		add_action( 'pwmlang_object_synchronized', $listener, 10, 6 );
		try {
			$second = $engine->synchronize_post_as_system( $en, array( 'comment_status' ) );
			$repeat = $engine->synchronize_post_as_system( $en, array( 'comment_status' ) );
			$this->commit_sync_events();
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
		}

		self::assertSame( 'open', get_post( $de )->comment_status );
		self::assertSame( 'open', get_post( $fr )->comment_status );
		self::assertSame( $second['id'], $repeat['id'], 'An identical pass has one deterministic token.' );
		self::assertCount( 1, $events, 'An idempotent repeat emits no duplicate completion action.' );
		self::assertSame( '', $events[0]['taxonomy'] );
	}

	public function test_oldest_member_initializes_when_no_default_member_exists(): void {
		$en = self::factory()->post->create( array( 'ping_status' => 'closed' ) );
		$fr = self::factory()->post->create( array( 'ping_status' => 'open' ) );
		$this->posts->insert_member( $en, 'en' );
		$this->posts->insert_member( $fr, 'fr', (string) $this->posts->find_by_object( $en )['group_id'] );
		$this->set_fields( 'post', 'post', array(), array( 'ping_status' ) );

		$this->engine()->initialize_post_group_as_system( $fr, array( 'ping_status' ) );
		self::assertSame( 'closed', get_post( $fr )->ping_status );
	}

	public function test_partial_failure_is_visible_and_retry_is_idempotent(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$fr = self::factory()->post->create();
		$this->group_posts( $de, $en, $fr );
		update_post_meta( $de, '_pwmlang_test_value', 'canonical' );
		$this->set_fields( 'post', 'post', array(), array( 'integration_value' ) );

		$adapter = new PWMLANG_Failing_Meta_Adapter( $fr );
		$filter  = static function ( string $hook, array $fields ) use ( $adapter ): array {
			if ( 'pwmlang_post_fields' === $hook ) {
				$fields['integration_value'] = new Field_Definition(
					'post',
					'integration_value',
					'Integration value',
					$adapter,
					true,
					true,
					static function (): bool {
						throw new RuntimeException( 'Validator must not run for stored values.' );
					}
				);
			}

			return $fields;
		};
		$engine  = $this->engine( $this->fields( $filter, $this->post_mapper(), $this->term_mapper(), true ) );
		$first   = $engine->synchronize_post_as_system( $de );

		self::assertFalse( $first['complete'] );
		self::assertSame( 'canonical', get_post_meta( $en, '_pwmlang_test_value', true ) );
		self::assertSame( 'failed', $first['targets'][ (string) $fr ]['status'] );
		self::assertSame( 'RuntimeException', $first['targets'][ (string) $fr ]['error'] );
		self::assertArrayNotHasKey( 'values', $engine->operation( $first['id'] ), 'Operation status must not expose stored field values.' );

		$retry = $engine->retry_as_system( $first['id'] );
		self::assertTrue( $retry['complete'] );
		self::assertSame( 'canonical', get_post_meta( $fr, '_pwmlang_test_value', true ) );
		self::assertSame( 1, $adapter->writes[ $en ], 'The retry skips an already-complete member.' );
		self::assertSame( 2, $adapter->writes[ $fr ] );
	}

	public function test_retry_of_partial_operation_never_replays_superseded_source_values(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$fr = self::factory()->post->create();
		$this->group_posts( $de, $en, $fr );
		update_post_meta( $de, '_pwmlang_test_value', 'A' );
		$this->set_fields( 'post', 'post', array(), array( 'integration_value' ) );
		$adapter = new PWMLANG_Failing_Meta_Adapter( $fr );
		$filter  = static function ( string $hook, array $fields ) use ( $adapter ): array {
			if ( 'pwmlang_post_fields' === $hook ) {
				$fields['integration_value'] = new Field_Definition(
					'post',
					'integration_value',
					'Integration value',
					$adapter,
					true,
					true
				);
			}

			return $fields;
		};
		$engine  = $this->engine( $this->fields( $filter, null, null, true ) );
		$old     = $engine->synchronize_post_as_system( $de );
		self::assertFalse( $old['complete'] );

		update_post_meta( $de, '_pwmlang_test_value', 'B' );
		$new = $engine->synchronize_post_as_system( $de );
		self::assertTrue( $new['complete'] );
		self::assertSame( 'B', get_post_meta( $en, '_pwmlang_test_value', true ) );
		self::assertSame( 'B', get_post_meta( $fr, '_pwmlang_test_value', true ) );

		$retry = $engine->retry_as_system( $old['id'] );
		self::assertTrue( $retry['complete'] );
		self::assertTrue( $retry['superseded'] );
		self::assertSame( 'B', get_post_meta( $en, '_pwmlang_test_value', true ) );
		self::assertSame( 'B', get_post_meta( $fr, '_pwmlang_test_value', true ) );
	}

	public function test_mapped_integer_metadata_is_idempotent_against_wordpress_string_storage(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$this->group_posts( $de, $en );
		update_post_meta( $de, '_mapped_id', '42' );
		update_post_meta( $en, '_mapped_id', '0' );
		$this->set_fields( 'post', 'post', array(), array( 'mapped_id' ) );
		$registry = $this->fields(
			static function ( string $hook, array $fields ): array {
				if ( 'pwmlang_post_fields' === $hook ) {
					$fields['mapped_id'] = array(
						'key'      => 'mapped_id',
						'label'    => 'Mapped ID',
						'storage'  => 'post_meta',
						'meta_key' => '_mapped_id',
						'copy'     => true,
						'link'     => true,
						'mapper'   => static fn( mixed $value ): int => (int) $value,
					);
				}

				return $fields;
			}
		);
		$writes   = 0;
		$listener = static function ( int $_meta_id, int $object_id, string $meta_key ) use ( $en, &$writes ): void {
			if ( $en === $object_id && '_mapped_id' === $meta_key ) {
				++$writes;
			}
		};
		add_action( 'updated_post_meta', $listener, 10, 3 );
		try {
			$engine = $this->engine( $registry );
			$first  = $engine->synchronize_post_as_system( $de );
			$repeat = $engine->synchronize_post_as_system( $de );
		} finally {
			remove_action( 'updated_post_meta', $listener, 10 );
		}

		self::assertTrue( $first['complete'] );
		self::assertSame( $first['id'], $repeat['id'] );
		self::assertSame( '42', get_post_meta( $en, '_mapped_id', true ) );
		self::assertSame( 1, $writes );
	}

	public function test_synchronization_event_is_discarded_after_outer_rollback(): void {
		global $wpdb;

		$de = self::factory()->post->create( array( 'comment_status' => 'closed' ) );
		$en = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$this->group_posts( $de, $en );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$events   = 0;
		$listener = static function () use ( &$events ): void {
			++$events;
		};
		add_action( 'pwmlang_object_synchronized', $listener );
		try {
			$this->engine()->synchronize_post_as_system( $de );
			self::assertSame( 0, $events );
			self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( 0, $events );
			$wpdb->query( 'START TRANSACTION' );
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listener );
		}
	}

	public function test_unsupported_operation_values_fail_before_a_token_is_persisted(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$this->group_posts( $de, $en );
		$this->set_fields( 'post', 'post', array(), array( 'unsupported' ) );
		$adapter = new PWMLANG_Unsupported_Value_Adapter();
		$filter  = static function ( string $hook, array $fields ) use ( $adapter ): array {
			if ( 'pwmlang_post_fields' === $hook ) {
				$fields['unsupported'] = new Field_Definition(
					'post',
					'unsupported',
					'Unsupported',
					$adapter,
					true,
					true
				);
			}

			return $fields;
		};

		$this->expectException( RuntimeException::class );
		try {
			$this->engine( $this->fields( $filter, null, null, true ) )->synchronize_post_as_system( $de );
		} finally {
			self::assertSame( array(), get_option( Sync_Engine::OPTION, array() ) );
		}
	}

	public function test_taxonomies_map_available_terms_and_omit_missing_translations(): void {
		$post_de = self::factory()->post->create();
		$post_en = self::factory()->post->create();
		$this->group_posts( $post_de, $post_en );
		$term_de    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_en    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$missing_de = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_de_tt = $this->tt_id( $term_de->term_id, 'category' );
		$term_en_tt = $this->tt_id( $term_en->term_id, 'category' );
		$missing_tt = $this->tt_id( $missing_de->term_id, 'category' );
		$this->terms->insert_member( $term_de_tt, $term_de->term_id, 'category', 'de' );
		$this->terms->insert_member(
			$term_en_tt,
			$term_en->term_id,
			'category',
			'en',
			(string) $this->terms->find_by_object( $term_de_tt )['group_id']
		);
		$this->terms->insert_member( $missing_tt, $missing_de->term_id, 'category', 'de' );
		wp_set_object_terms( $post_de, array( $term_de->term_id, $missing_de->term_id ), 'category' );
		$this->set_fields( 'post', 'post', array( 'taxonomy_assignments' ), array() );

		$this->engine()->copy_post( $post_de, $post_en );
		self::assertSame( array( $term_en->term_id ), wp_get_object_terms( $post_en, 'category', array( 'fields' => 'ids' ) ) );
	}

	public function test_registered_taxonomy_assignment_copies_and_links_only_its_taxonomy_with_translated_terms(): void {
		global $wpdb;

		$post_de = self::factory()->post->create();
		$post_en = self::factory()->post->create();
		$this->group_posts( $post_de, $post_en );
		$term_de = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_en = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$tag     = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$term_de_tt = $this->tt_id( $term_de->term_id, 'category' );
		$term_en_tt = $this->tt_id( $term_en->term_id, 'category' );
		$group      = $this->terms->insert_member( $term_de_tt, $term_de->term_id, 'category', 'de' );
		$this->terms->insert_member( $term_en_tt, $term_en->term_id, 'category', 'en', $group );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_de ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_en ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term_de->term_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'en' ), array( 'term_id' => $term_en->term_id ) );
		wp_set_object_terms( $post_de, array( $term_de->term_id ), 'category' );
		wp_set_object_terms( $post_en, array( $tag->term_id ), 'post_tag' );

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$this->set_fields( 'post', 'post', array(), array() );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->registered_assignment_registry( $mapper, $modes );
		$engine   = $this->engine( $registry );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$fields   = $registry->post_fields( 'post' );
		self::assertArrayHasKey( 'taxonomy_assignment:category', $fields );
		self::assertTrue( $fields['taxonomy_assignment:category']->copy_default() );
		self::assertSame( array( $term_de->term_id ), $fields['taxonomy_assignment:category']->read( $post_de ) );
		self::assertSame(
			array( $term_en->term_id ),
			$fields['taxonomy_assignment:category']->map_for_target(
				array( $term_de->term_id ),
				$post_de,
				$post_en,
				'en'
			)
		);
		self::assertArrayHasKey(
			'taxonomy_assignment:category',
			( new Sync_Plan( $registry, Explicit_Dependency_Test_Factory::settings() ) )->copy_fields( 'post', 'post' )
		);

		pwmlang_with_language( 'en', static fn() => $engine->copy_post( $post_de, $post_en ) );
		self::assertSame(
			array( $term_en->term_id ),
			$this->assigned_term_ids( $post_en, 'category' )
		);
		self::assertSame( array( $tag->term_id ), array_map( 'intval', wp_get_object_terms( $post_en, 'post_tag', array( 'fields' => 'ids' ) ) ) );

		wp_set_object_terms( $post_en, array(), 'category' );
		self::assertSame( array(), $this->assigned_term_ids( $post_en, 'category' ) );
		$linked = $engine->synchronize_post( $post_en, array( 'taxonomy_assignment:category' ) );
		self::assertIsArray( $linked );
		self::assertTrue( $linked['complete'], wp_json_encode( $linked ) );
		self::assertSame(
			array(),
			$this->assigned_term_ids( $post_de, 'category' )
		);
	}

	public function test_registered_taxonomy_assignment_rejects_unavailable_and_unrelated_taxonomies(): void {
		register_taxonomy( 'pwmlang_page_only', array( 'page' ) );
		try {
			$registry = $this->fields(
				filter: static fn( string $hook, array $values, string $post_type = '' ): array => 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type
					? array(
						'pwmlang_missing'   => array( 'copy' => true ),
						'pwmlang_page_only' => array( 'link' => true ),
					)
					: $values
			);

			$fields = $registry->post_fields( 'post' );
			self::assertArrayNotHasKey( 'taxonomy_assignment:pwmlang_missing', $fields );
			self::assertArrayNotHasKey( 'taxonomy_assignment:pwmlang_page_only', $fields );
		} finally {
			unregister_taxonomy( 'pwmlang_page_only' );
		}
	}

	public function test_registered_assignment_link_is_a_no_op_for_integrated_and_off_posts_and_preflights_target_permission(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		wp_set_object_terms( $source, array( $source_term->term_id ), 'category' );
		wp_set_object_terms( $target, array( $target_term->term_id ), 'category' );

		$modes    = $this->content_modes();
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->registered_assignment_registry( $mapper, $modes );
		$hooks    = new Sync_Hooks( $this->engine( $registry ), $registry, $modes );
		$user_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		$hooks->post_taxonomy_assignment_changed( $source, 'category' );
		self::assertSame( array( $target_term->term_id ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );
		$modes->set_post_mode( 'post', null );
		$hooks->post_taxonomy_assignment_changed( $source, 'category' );
		self::assertSame( array( $target_term->term_id ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );

		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$deny_target = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $target, $user_id ): array {
			return 'edit_post' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $target
				? array( 'do_not_allow' )
				: $caps;
		};
		add_filter( 'map_meta_cap', $deny_target, 10, 4 );
		try {
			$hooks->post_taxonomy_assignment_changed( $source, 'category' );
		} finally {
			remove_filter( 'map_meta_cap', $deny_target, 10 );
		}
		self::assertSame( array( $target_term->term_id ), array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) ) );
	}

	public function test_registered_link_runs_from_set_object_terms_and_preserves_ids_for_an_off_taxonomy(): void {
		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$term  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$register = static function ( array $registrations, string $post_type ): array {
			if ( 'post' === $post_type ) {
				$registrations['category'] = array( 'link' => true );
			}

			return $registrations;
		};
		add_filter( 'pwmlang_post_taxonomy_assignments', $register, 10, 2 );
		try {
			wp_set_object_terms( $source, array( $term->term_id ), 'category' );
		} finally {
			remove_filter( 'pwmlang_post_taxonomy_assignments', $register, 10 );
		}

		self::assertSame(
			array( $term->term_id ),
			array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) )
		);
	}

	public function test_public_registration_filter_links_a_late_registered_private_taxonomy_through_public_lifecycle(): void {
		global $wpdb;

		$taxonomy = 'pwmlang_private_assignment';
		register_taxonomy(
			$taxonomy,
			array( 'post' ),
			array(
				'multilanguage' => true,
				'public'        => false,
				'show_ui'       => true,
				'show_in_rest'  => false,
			)
		);
		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( $taxonomy, Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source             = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$target             = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$source_term        = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
		$target_term        = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
		$replacement_source = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
		$replacement_target = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );

		self::assertTrue( pwmlang_set_post_language( $source, 'en' ) );
		self::assertTrue( pwmlang_set_post_language( $target, 'de' ) );
		$this->link_posts_through_public_rest( $source, $target, 'de' );
		self::assertTrue( pwmlang_set_term_language( $source_term->term_id, $taxonomy, 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $target_term->term_id, $taxonomy, 'de' ) );
		$this->link_terms_through_public_rest( $source_term->term_id, $target_term->term_id, $taxonomy, 'de' );
		self::assertTrue( pwmlang_set_term_language( $replacement_source->term_id, $taxonomy, 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $replacement_target->term_id, $taxonomy, 'de' ) );
		$this->link_terms_through_public_rest( $replacement_source->term_id, $replacement_target->term_id, $taxonomy, 'de' );
		$register = static function ( array $registrations, string $post_type ) use ( $taxonomy ): array {
			if ( 'post' === $post_type ) {
				$registrations[ $taxonomy ] = array(
					'copy' => true,
					'link' => true,
				);
			}

			return $registrations;
		};
		add_filter( 'pwmlang_post_taxonomy_assignments', $register, 10, 2 );
		$lock_reader = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_reader->set_prefix( $wpdb->prefix );
		$source_lock_free_during_target = null;
		$target_lock_held_during_target = null;
		$target_write_count             = 0;
		$observe_target                 = static function (
			int $object_id,
			mixed $_terms,
			array $_new,
			string $written_taxonomy
		) use (
			$target,
			$taxonomy,
			$source,
			$lock_reader,
			&$source_lock_free_during_target,
			&$target_lock_held_during_target,
			&$target_write_count
		): void {
			if ( $target !== $object_id || $taxonomy !== $written_taxonomy ) {
				return;
			}
			++$target_write_count;
			$source_lock_name               = 'pwmlang-assign-' . substr( hash( 'sha256', 'post:' . $source . ':' . $taxonomy ), 0, 48 );
			$target_lock_name               = 'pwmlang-assign-' . substr( hash( 'sha256', 'post:' . $target . ':' . $taxonomy ), 0, 48 );
			$source_lock_free_during_target = 1 === (int) $lock_reader->get_var( $lock_reader->prepare( 'SELECT IS_FREE_LOCK(%s)', $source_lock_name ) );
			$target_lock_held_during_target = 0 === (int) $lock_reader->get_var( $lock_reader->prepare( 'SELECT IS_FREE_LOCK(%s)', $target_lock_name ) );
		};
		add_action( 'set_object_terms', $observe_target, 100, 4 );
		$finalize_source = null;
		$finalize_source = static function (
			int $object_id,
			mixed $_terms,
			array $_new,
			string $written_taxonomy
		) use (
			&$finalize_source,
			$source,
			$taxonomy,
			$source_term,
			$replacement_source,
			$wpdb
		): void {
			if ( $source !== $object_id || $taxonomy !== $written_taxonomy ) {
				return;
			}
			remove_action( 'set_object_terms', $finalize_source, 100 );
			$old_tt = (int) get_term( $source_term->term_id, $taxonomy )->term_taxonomy_id;
			$new_tt = (int) get_term( $replacement_source->term_id, $taxonomy )->term_taxonomy_id;
			$wpdb->delete(
				$wpdb->term_relationships,
				array(
					'object_id'        => $source,
					'term_taxonomy_id' => $old_tt,
				),
				array( '%d', '%d' )
			);
			$wpdb->insert(
				$wpdb->term_relationships,
				array(
					'object_id'        => $source,
					'term_taxonomy_id' => $new_tt,
					'term_order'       => 0,
				),
				array( '%d', '%d', '%d' )
			);
			wp_cache_delete( $source, $taxonomy . '_relationships' );
		};
		add_action( 'set_object_terms', $finalize_source, 100, 4 );
		try {
			wp_set_object_terms( $source, array( $source_term->term_id ), $taxonomy );
			self::assertSame( array( $replacement_source->term_id ), $this->assigned_term_ids( $source, $taxonomy ), 'Synchronization must snapshot the relationship set finalized by later core hooks.' );
			self::assertSame( array( $replacement_target->term_id ), $this->assigned_term_ids( $target, $taxonomy ), 'Initial assignment must map the finalized source snapshot to the target language.' );
			self::assertTrue( $source_lock_free_during_target, 'Nested target writes must begin only after the outer source assignment lock is released.' );
			self::assertTrue( $target_lock_held_during_target, 'A nested target write must hold its independent target assignment lock.' );

			wp_set_object_terms( $source, array( $source_term->term_id ), $taxonomy );
			self::assertSame( array( $target_term->term_id ), $this->assigned_term_ids( $target, $taxonomy ), 'Replacement must remove the previous mapped relationship.' );

			wp_set_object_terms( $source, array(), $taxonomy );
			self::assertSame( array(), $this->assigned_term_ids( $target, $taxonomy ), 'Clearing the source must clear the target.' );
			self::assertSame( 3, $target_write_count, 'Each source assignment must produce exactly one target relationship write.' );
		} finally {
			remove_action( 'set_object_terms', $finalize_source, 100 );
			remove_action( 'set_object_terms', $observe_target, 100 );
			remove_filter( 'pwmlang_post_taxonomy_assignments', $register, 10 );
			$lock_reader->close();
			unregister_taxonomy( $taxonomy );
		}
	}

	public function test_status_waits_for_threshold_then_links_and_never_propagates_trash(): void {
		$de = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->group_posts( $de, $en );
		$this->set_fields( 'post', 'post', array(), array( 'status' ) );
		$engine = $this->engine();

		$engine->synchronize_post_as_system( $de, array( 'status' ) );
		self::assertSame( 'draft', get_post_status( $en ), 'Published base does not auto-publish a new draft.' );
		self::assertSame( '', get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );

		$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
		$engine->synchronize_post_as_system( $en, array( 'status' ) );
		self::assertSame(
			(string) $this->posts->find_by_object( $en )['group_id'],
			get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true )
		);
		$this->wpdb_update_post( $de, array( 'post_status' => 'draft' ) );
		$engine->synchronize_post_as_system( $de, array( 'status' ) );
		self::assertSame( 'draft', get_post_status( $en ) );

		$this->wpdb_update_post( $de, array( 'post_status' => 'trash' ) );
		self::assertNull( $engine->synchronize_post_as_system( $de, array( 'status' ) ) );
		self::assertSame( 'draft', get_post_status( $en ) );
	}

	public function test_status_participation_does_not_leak_after_unlink_and_relink(): void {
		$old_de = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->group_posts( $old_de, $en );
		$this->set_fields( 'post', 'post', array(), array( 'status' ) );
		$this->engine()->synchronize_post_as_system( $en, array( 'status' ) );
		$old_group = (string) $this->posts->find_by_object( $en )['group_id'];
		self::assertSame( $old_group, get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );

		$this->posts->remove_member_with_outcome( $en );
		$new_de    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$new_group = $this->posts->insert_member( $new_de, 'de' );
		$this->posts->insert_member( $en, 'en', $new_group );
		$this->wpdb_update_post( $en, array( 'post_status' => 'draft' ) );

		$this->engine()->synchronize_post_as_system( $new_de, array( 'status' ) );
		self::assertSame( 'draft', get_post_status( $en ) );
		self::assertSame( $old_group, get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );

		$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
		$this->engine()->synchronize_post_as_system( $en, array( 'status' ) );
		self::assertSame( $new_group, get_post_meta( $en, Sync_Engine::STATUS_PARTICIPATION_META, true ) );
	}

	public function test_completed_initialization_reapplies_after_divergence_and_mapper_availability_changes(): void {
		$parent_de = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$parent_en = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$de        = self::factory()->post->create(
			array(
				'post_password' => 'default-password',
				'post_parent'   => $parent_de,
				'post_type'     => 'page',
			)
		);
		$en        = self::factory()->post->create(
			array(
				'post_password' => 'old-password',
				'post_parent'   => 0,
				'post_type'     => 'page',
			)
		);
		$this->group_posts( $de, $en );
		$this->set_fields( 'post', 'page', array(), array( 'password', 'parent' ) );
		$mapped_parent = 0;
		$registry      = $this->fields(
			null,
			static function ( mixed $value ) use ( &$mapped_parent, $parent_de ): int {
				return (int) $value === $parent_de ? $mapped_parent : 0;
			},
			$this->term_mapper()
		);
		$engine        = $this->engine( $registry );

		$engine->initialize_post_group_as_system( $en );
		self::assertSame( 'default-password', get_post( $en )->post_password );
		self::assertSame( 0, get_post( $en )->post_parent );

		$this->wpdb_update_post( $en, array( 'post_password' => 'changed-password' ) );
		$engine->initialize_post_group_as_system( $en );
		self::assertSame( 'default-password', get_post( $en )->post_password, 'A completed token must not suppress re-initialization after divergence.' );

		$mapped_parent = $parent_en;
		$engine->initialize_post_group_as_system( $en );
		self::assertSame( $parent_en, get_post( $en )->post_parent, 'A newly available mapped relationship must be applied.' );
	}

	public function test_mixed_link_tracks_pending_status_per_field_until_threshold_crossing(): void {
		$de = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$en = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->group_posts( $de, $en );
		update_post_meta( $de, '_integration_linked_text', 'Canonical title-like value' );
		$this->set_fields( 'post', 'post', array(), array( 'linked_text', 'status' ) );
		$registry = $this->fields(
			static function ( string $hook, array $fields ): array {
				if ( 'pwmlang_post_fields' === $hook ) {
					$fields['linked_text'] = array(
						'key'      => 'linked_text',
						'label'    => 'Linked text',
						'storage'  => 'post_meta',
						'meta_key' => '_integration_linked_text',
						'copy'     => true,
						'link'     => true,
					);
				}

				return $fields;
			},
			$this->post_mapper(),
			$this->term_mapper()
		);
		$engine   = $this->engine( $registry );
		$events   = array();
		$listener = static function (
			string $_kind,
			int $_source,
			array $_targets,
			array $keys
		) use ( &$events ): void {
			$events[] = $keys;
		};
		add_action( 'pwmlang_object_synchronized', $listener, 10, 4 );
		try {
			$first = $engine->synchronize_post_as_system( $de );
			self::assertFalse( $first['complete'] );
			self::assertSame( 'pending', $first['targets'][ (string) $en ]['status'] );
			self::assertSame( 'complete', $first['targets'][ (string) $en ]['fields']['linked_text']['status'] );
			self::assertSame( 'pending', $first['targets'][ (string) $en ]['fields']['status']['status'] );
			self::assertSame( array(), $events );

			$this->wpdb_update_post( $en, array( 'post_status' => 'publish' ) );
			$retry = $engine->retry_as_system( $first['id'] );
			$this->commit_sync_events();
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
		}

		self::assertTrue( $retry['complete'] );
		self::assertSame( 'complete', $retry['targets'][ (string) $en ]['fields']['status']['status'] );
		self::assertSame( array( array( 'status', 'linked_text' ) ), $events );
	}

	public function test_concurrent_identical_synchronizations_have_one_completion_and_cannot_regress_state(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must support real worker processes.' );
		$de    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'canonical',
			)
		);
		$en    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'old',
			)
		);
		$de_tt = $this->tt_id( $de->term_id, 'category' );
		$en_tt = $this->tt_id( $en->term_id, 'category' );
		$group = $this->terms->insert_member( $de_tt, $de->term_id, 'category', 'de' );
		$this->terms->insert_member( $en_tt, $en->term_id, 'category', 'en', $group );
		$field   = 'race_value';
		$setting = 'pwmlang_sync_race_settings';
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);

		$ready_file   = tempnam( sys_get_temp_dir(), 'pwmlang-sync-ready-' );
		$stale_result = tempnam( sys_get_temp_dir(), 'pwmlang-sync-stale-' );
		$fresh_result = tempnam( sys_get_temp_dir(), 'pwmlang-sync-fresh-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $stale_result );
		self::assertIsString( $fresh_result );
		unlink( $ready_file );
		unlink( $stale_result );
		unlink( $fresh_result );
		$marker = 'pwmlang_sync_race_' . wp_generate_uuid4();
		delete_option( $marker );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$stale  = $this->start_sync_race_worker(
			$de_tt,
			$field,
			$setting,
			$marker,
			$ready_file,
			$stale_result,
			'stale'
		);
		$reader = null;

		try {
			$this->wait_for_race_file( $ready_file, $stale_result, $stale );
			$fresh = $this->start_sync_race_worker(
				$de_tt,
				$field,
				$setting,
				$marker,
				$ready_file,
				$fresh_result,
				'fresh'
			);
			$this->wait_for_race_worker( $stale );
			$this->wait_for_race_worker( $fresh );
			$stale_outcome = json_decode( (string) file_get_contents( $stale_result ), true, 512, JSON_THROW_ON_ERROR );
			$fresh_outcome = json_decode( (string) file_get_contents( $fresh_result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $stale_outcome, wp_json_encode( $stale_outcome ) );
			self::assertArrayNotHasKey( 'error', $fresh_outcome, wp_json_encode( $fresh_outcome ) );

			$reader = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$reader->set_prefix( $wpdb->prefix );
			$operations = maybe_unserialize(
				(string) $reader->get_var(
					$reader->prepare(
						'SELECT option_value FROM %i WHERE option_name = %s',
						$reader->options,
						Sync_Engine::OPTION
					)
				)
			);
			self::assertIsArray( $operations );
			self::assertCount( 1, $operations );
			$operation = reset( $operations );
			self::assertTrue(
				$operation['complete'],
				'A stale contender must not replace completed state with pending state: '
				. wp_json_encode( compact( 'stale_outcome', 'fresh_outcome', 'operations' ) )
			);
			self::assertSame(
				'canonical',
				$reader->get_var(
					$reader->prepare(
						'SELECT description FROM %i WHERE term_taxonomy_id = %d',
						$reader->term_taxonomy,
						$en_tt
					)
				)
			);
			self::assertSame( '1', (string) $reader->get_var( $reader->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $reader->options, $marker ) ) );
		} finally {
			if ( $reader instanceof wpdb ) {
				$reader->close();
			}
			foreach ( array( $ready_file, $stale_result, $fresh_result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_two_distinct_source_workers_converge_without_deadlock_or_duplicate_completion(): void {
		global $wpdb;

		$de    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'A',
			)
		);
		$en    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'B',
			)
		);
		$de_tt = $this->tt_id( $de->term_id, 'category' );
		$en_tt = $this->tt_id( $en->term_id, 'category' );
		$group = $this->terms->insert_member( $de_tt, $de->term_id, 'category', 'de' );
		$this->terms->insert_member( $en_tt, $en->term_id, 'category', 'en', $group );
		$field   = 'race_value';
		$setting = 'pwmlang_sync_distinct_source_settings';
		$marker  = 'pwmlang_sync_distinct_source_' . wp_generate_uuid4();
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);
		delete_option( $marker );
		$ready_a  = tempnam( sys_get_temp_dir(), 'pwmlang-sync-a-ready-' );
		$ready_b  = tempnam( sys_get_temp_dir(), 'pwmlang-sync-b-ready-' );
		$result_a = tempnam( sys_get_temp_dir(), 'pwmlang-sync-a-result-' );
		$result_b = tempnam( sys_get_temp_dir(), 'pwmlang-sync-b-result-' );
		foreach ( array( $ready_a, $ready_b, $result_a, $result_b ) as $file ) {
			self::assertIsString( $file );
			unlink( $file );
		}
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$locker->set_prefix( $wpdb->prefix );
		$name = Group_Lock::name( $group );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) );
		$worker_a = null;
		$worker_b = null;
		try {
			$worker_a = $this->start_sync_race_worker( $de_tt, $field, $setting, $marker, $ready_a, $result_a, 'fresh' );
			$worker_b = $this->start_sync_race_worker( $en_tt, $field, $setting, $marker, $ready_b, $result_b, 'fresh' );
			$this->wait_for_race_file( $ready_a, $result_a, $worker_a );
			$this->wait_for_race_file( $ready_b, $result_b, $worker_b );
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$this->wait_for_race_worker( $worker_a );
			$worker_a = null;
			$this->wait_for_race_worker( $worker_b );
			$worker_b = null;

			$outcome_a = json_decode( (string) file_get_contents( $result_a ), true, 512, JSON_THROW_ON_ERROR );
			$outcome_b = json_decode( (string) file_get_contents( $result_b ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $outcome_a, wp_json_encode( $outcome_a ) );
			self::assertArrayNotHasKey( 'error', $outcome_b, wp_json_encode( $outcome_b ) );
			self::assertTrue( $outcome_a['operation']['complete'] );
			self::assertTrue( $outcome_b['operation']['complete'] );
			self::assertNotSame( $outcome_a['operation']['id'], $outcome_b['operation']['id'] );
			self::assertSame(
				(string) $locker->get_var(
					$locker->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $locker->term_taxonomy, $de_tt )
				),
				(string) $locker->get_var(
					$locker->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $locker->term_taxonomy, $en_tt )
				),
				wp_json_encode(
					array(
						'a'          => $outcome_a,
						'b'          => $outcome_b,
						'operations' => maybe_unserialize(
							(string) $locker->get_var(
								$locker->prepare(
									'SELECT option_value FROM %i WHERE option_name = %s',
									$locker->options,
									Sync_Engine::OPTION
								)
							)
						),
					)
				)
			);
			self::assertSame(
				'2',
				(string) $locker->get_var(
					$locker->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $locker->options, $marker )
				)
			);
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$locker->close();
			foreach ( array( $worker_a, $worker_b ) as $worker ) {
				if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
					proc_terminate( $worker['process'], 9 );
					proc_close( $worker['process'] );
				}
			}
			foreach ( array( $ready_a, $ready_b, $result_a, $result_b ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_stale_request_cache_cannot_drop_a_distinct_child_operation(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$field   = 'race_value';
		$setting = 'pwmlang_sync_distinct_settings';
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);
		$this->set_fields( 'term', 'category', array(), array( $field ) );
		$groups = array();
		foreach ( array( 'A', 'B' ) as $suffix ) {
			$source    = self::factory()->term->create_and_get(
				array(
					'taxonomy'    => 'category',
					'description' => 'canonical-' . $suffix,
				)
			);
			$target    = self::factory()->term->create_and_get(
				array(
					'taxonomy'    => 'category',
					'description' => 'old-' . $suffix,
				)
			);
			$source_tt = $this->tt_id( $source->term_id, 'category' );
			$target_tt = $this->tt_id( $target->term_id, 'category' );
			$group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
			$this->terms->insert_member( $target_tt, $target->term_id, 'category', 'en', $group );
			$groups[ $suffix ] = compact( 'source_tt', 'target_tt' );
		}

		$adapter = new PWMLANG_Race_Term_Adapter( $wpdb );
		$filter  = static function ( string $hook, array $fields ) use ( $adapter, $field ): array {
			if ( 'pwmlang_term_fields' === $hook ) {
				$fields[ $field ] = new Field_Definition(
					'term',
					$field,
					'Race value',
					$adapter,
					true,
					true
				);
			}

			return $fields;
		};
		$engine  = $this->engine( $this->fields( $filter, null, null, true ) );
		$marker  = 'pwmlang_sync_distinct_' . wp_generate_uuid4();
		$ready   = tempnam( sys_get_temp_dir(), 'pwmlang-sync-unused-' );
		$result  = tempnam( sys_get_temp_dir(), 'pwmlang-sync-distinct-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		delete_option( $marker );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		try {
			$operation_a = $engine->synchronize_term_as_system( $groups['A']['source_tt'], 'category', array( $field ) );
			self::assertTrue( $operation_a['complete'] );
			$wpdb->query( 'COMMIT' );
			$warmed = get_option( Sync_Engine::OPTION, array() );
			self::assertSame( array( $operation_a['id'] ), array_keys( $warmed ) );

			$child = $this->start_sync_race_worker(
				$groups['B']['source_tt'],
				$field,
				$setting,
				$marker,
				$ready,
				$result,
				'fresh'
			);
			$this->wait_for_race_worker( $child );
			$child_outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $child_outcome, wp_json_encode( $child_outcome ) );
			self::assertTrue( $child_outcome['operation']['complete'] );
			self::assertNotSame( $operation_a['id'], $child_outcome['operation']['id'] );

			$adapter->write( $groups['A']['target_tt'], 'diverged-A' );
			$wpdb->query( 'COMMIT' );
			$revalidated_a = $engine->synchronize_term_as_system( $groups['A']['source_tt'], 'category', array( $field ) );
			self::assertTrue( $revalidated_a['complete'] );

			$serialized = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s',
					$wpdb->options,
					Sync_Engine::OPTION
				)
			);
			$persisted  = maybe_unserialize( (string) $serialized );
			self::assertSame(
				array( $operation_a['id'], $child_outcome['operation']['id'] ),
				array_keys( $persisted ),
				'A request-local option cache must not erase a distinct committed operation.'
			);
			self::assertSame(
				array_keys( $persisted ),
				array_keys( get_option( Sync_Engine::OPTION, array() ) ),
				'The exact option cache must be invalidated after the direct committed write.'
			);
		} finally {
			foreach ( array( $ready, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_group_lock_reads_conflicting_source_edit_only_after_lock_acquisition(): void {
		global $wpdb;

		$source    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'A',
			)
		);
		$target    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'old',
			)
		);
		$source_tt = $this->tt_id( $source->term_id, 'category' );
		$target_tt = $this->tt_id( $target->term_id, 'category' );
		$group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target->term_id, 'category', 'en', $group );
		$field   = 'race_value';
		$setting = 'pwmlang_sync_group_race_settings';
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);
		$ready  = tempnam( sys_get_temp_dir(), 'pwmlang-group-ready-' );
		$result = tempnam( sys_get_temp_dir(), 'pwmlang-group-result-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		$marker = 'pwmlang_sync_group_' . wp_generate_uuid4();
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$locker->set_prefix( $wpdb->prefix );
		$name = Group_Lock::name( $group );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) );
		$worker = null;
		try {
			$worker = $this->start_sync_race_worker(
				$source_tt,
				$field,
				$setting,
				$marker,
				$ready,
				$result,
				'fresh'
			);
			$this->wait_for_race_file( $ready, $result, $worker );
			$trace = (string) file_get_contents( $ready );
			self::assertSame( 1, preg_match( '/^boot:(\d+)/', $trace, $matches ) );
			$deadline = microtime( true ) + 5.0;
			$state    = '';
			do {
				$state = (string) $wpdb->get_var(
					$wpdb->prepare( 'SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = %d', (int) $matches[1] )
				);
				if ( 'User lock' === $state ) {
					break;
				}
				usleep( 20000 );
			} while ( microtime( true ) < $deadline );
			self::assertSame( 'User lock', $state );

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d',
					$wpdb->term_taxonomy,
					'B',
					$source_tt
				)
			);
			$wpdb->query( 'COMMIT' );
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$this->wait_for_race_worker( $worker );
			$worker = null;

			self::assertSame(
				'B',
				(string) $wpdb->get_var(
					$wpdb->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $target_tt )
				)
			);
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$locker->close();
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_sync_reacquires_the_current_group_after_membership_replacement(): void {
		global $wpdb;

		$source        = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'current',
			)
		);
		$old_target    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'old-group',
			)
		);
		$new_target    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'new-group',
			)
		);
		$source_tt     = $this->tt_id( $source->term_id, 'category' );
		$old_target_tt = $this->tt_id( $old_target->term_id, 'category' );
		$new_target_tt = $this->tt_id( $new_target->term_id, 'category' );
		$old_group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
		$this->terms->insert_member( $old_target_tt, $old_target->term_id, 'category', 'en', $old_group );
		$new_group = $this->terms->insert_member( $new_target_tt, $new_target->term_id, 'category', 'en' );
		$field     = 'race_value';
		$setting   = 'pwmlang_sync_membership_replacement_settings';
		$marker    = 'pwmlang_sync_membership_replacement_' . wp_generate_uuid4();
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);
		$ready  = tempnam( sys_get_temp_dir(), 'pwmlang-reacquire-ready-' );
		$result = tempnam( sys_get_temp_dir(), 'pwmlang-reacquire-result-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		$old_locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$new_locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$old_locker->set_prefix( $wpdb->prefix );
		$new_locker->set_prefix( $wpdb->prefix );
		$old_name = Group_Lock::name( $old_group );
		$new_name = Group_Lock::name( $new_group );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( 1, (int) $old_locker->get_var( $old_locker->prepare( 'SELECT GET_LOCK(%s, %d)', $old_name, 5 ) ) );
		self::assertSame( 1, (int) $new_locker->get_var( $new_locker->prepare( 'SELECT GET_LOCK(%s, %d)', $new_name, 5 ) ) );
		$worker = null;
		try {
			$worker = $this->start_sync_race_worker(
				$source_tt,
				$field,
				$setting,
				$marker,
				$ready,
				$result,
				'fresh'
			);
			$this->wait_for_race_file( $ready, $result, $worker );
			$connection_id = $this->worker_connection_id( $ready );
			$this->wait_for_worker_state( $connection_id, 'User lock' );
			$table = $wpdb->prefix . 'pwmlang_term_translations';
			self::assertSame(
				1,
				$old_locker->query(
					$old_locker->prepare(
						'UPDATE %i SET group_id = %s WHERE term_taxonomy_id = %d',
						$table,
						$new_group,
						$source_tt
					)
				)
			);
			$old_locker->get_var( $old_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $old_name ) );
			$this->wait_for_worker_state( $connection_id, 'User lock' );
			self::assertFileDoesNotExist( $result, 'Synchronization must wait for the replacement group lock.' );

			$new_locker->get_var( $new_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $new_name ) );
			$this->wait_for_race_worker( $worker );
			$worker  = null;
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
			self::assertSame( $new_group, $outcome['operation']['group_id'] );
			self::assertSame( 'old-group', $old_locker->get_var( $old_locker->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $old_locker->term_taxonomy, $old_target_tt ) ) );
			self::assertSame( 'current', $old_locker->get_var( $old_locker->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $old_locker->term_taxonomy, $new_target_tt ) ) );
		} finally {
			$old_locker->get_var( $old_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $old_name ) );
			$new_locker->get_var( $new_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $new_name ) );
			$old_locker->close();
			$new_locker->close();
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_taxonomy_batch_mapper_maps_multiple_taxonomies_in_one_query(): void {
		global $wpdb;

		$category_de    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$category_en    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$tag_de         = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$tag_en         = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$category_de_tt = $this->tt_id( $category_de->term_id, 'category' );
		$category_en_tt = $this->tt_id( $category_en->term_id, 'category' );
		$tag_de_tt      = $this->tt_id( $tag_de->term_id, 'post_tag' );
		$tag_en_tt      = $this->tt_id( $tag_en->term_id, 'post_tag' );
		$category_group = $this->terms->insert_member(
			$category_de_tt,
			$category_de->term_id,
			'category',
			'de'
		);
		$this->terms->insert_member( $category_en_tt, $category_en->term_id, 'category', 'en', $category_group );
		$tag_group = $this->terms->insert_member( $tag_de_tt, $tag_de->term_id, 'post_tag', 'de' );
		$this->terms->insert_member( $tag_en_tt, $tag_en->term_id, 'post_tag', 'en', $tag_group );

		$before = $wpdb->num_queries;
		$mapped = ( new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ) )->map(
			array(
				'category' => array( $category_de->term_id ),
				'post_tag' => array( $tag_de->term_id ),
			),
			'en'
		);

		self::assertSame( 1, $wpdb->num_queries - $before );
		self::assertSame(
			array(
				'category' => array( $category_en->term_id ),
				'post_tag' => array( $tag_en->term_id ),
			),
			$mapped
		);
	}

	public function test_taxonomy_mapping_sql_failure_preserves_assignments_until_retry(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$preserved   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt   = $this->tt_id( $source_term->term_id, 'category' );
		$target_tt   = $this->tt_id( $target_term->term_id, 'category' );
		$term_group  = $this->terms->insert_member( $source_tt, $source_term->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target_term->term_id, 'category', 'en', $term_group );
		wp_set_object_terms( $source, array( $source_term->term_id ), 'category' );
		wp_set_object_terms( $target, array( $preserved->term_id ), 'category' );
		$mapper         = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry       = $this->fields(
			filter: static fn( string $hook, array $values, string $post_type = '' ): array => 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type
				? array( 'category' => array( 'copy' => true, 'link' => true ) )
				: $values,
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: static fn( string $taxonomy ): bool => 'category' === $taxonomy
		);
		$engine         = $this->engine( $registry );
		$broken_queries = 0;
		$break          = static function ( string $query ) use ( &$broken_queries ): string {
			if ( str_contains( $query, 'source_tt.taxonomy' ) ) {
				++$broken_queries;
				return 'SELECT * FROM pwmlang_missing_taxonomy_mapping_table';
			}

			return $query;
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$failed = $engine->synchronize_post_as_system( $source, array( 'taxonomy_assignment:category' ) );
		} finally {
			$wpdb->suppress_errors( false );
			remove_filter( 'query', $break );
		}

		self::assertSame( 1, $broken_queries );
		self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
		self::assertSame( 'failed', $failed['targets'][ (string) $target ]['status'] );
		self::assertSame(
			array( $preserved->term_id ),
			array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) )
		);

		$retried = $engine->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'] );
		self::assertSame(
			array( $target_term->term_id ),
			array_map( 'intval', wp_get_object_terms( $target, 'category', array( 'fields' => 'ids' ) ) )
		);
	}

	public function test_taxonomy_write_failure_after_relationship_mutation_restores_target_until_retry(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$preserved   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt   = $this->tt_id( $source_term->term_id, 'category' );
		$target_tt   = $this->tt_id( $target_term->term_id, 'category' );
		$term_group  = $this->terms->insert_member( $source_tt, $source_term->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target_term->term_id, 'category', 'en', $term_group );
		wp_set_object_terms( $source, array( $source_term->term_id ), 'category' );
		wp_set_object_terms( $target, array( $preserved->term_id ), 'category' );
		$this->wpdb_update_post( $source, array( 'comment_status' => 'closed' ) );
		$this->wpdb_update_post( $target, array( 'comment_status' => 'open' ) );
		$this->set_fields(
			'post',
			'post',
			array(),
			array( 'comment_status', 'taxonomy_assignment:category' )
		);
		$source_before = $this->assigned_term_ids( $source, 'category' );
		$target_before = $this->assigned_term_ids( $target, 'category' );

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$registry = $this->registered_assignment_registry(
			new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ),
			$modes
		);
		$engine = $this->engine( $registry );
		$throws = 0;
		$transaction_controls = array();
		$fail   = static function ( int $object_id, int $term_taxonomy_id ) use ( $target, $target_tt, &$throws ): void {
			if ( $target === $object_id && $target_tt === $term_taxonomy_id ) {
				++$throws;
				throw new RuntimeException( 'Deterministic post-insert relationship failure.' );
			}
		};
		$trace_transactions = static function ( string $query ) use ( &$transaction_controls ): string {
			if ( 1 === preg_match( '/^(?:SAVEPOINT|ROLLBACK TO SAVEPOINT|RELEASE SAVEPOINT|START TRANSACTION|COMMIT|ROLLBACK) /', $query ) ) {
				$transaction_controls[] = $query;
			}

			return $query;
		};
		add_action( 'added_term_relationship', $fail, 20, 2 );
		add_filter( 'query', $trace_transactions );
		try {
			$failed = $engine->synchronize_post_as_system(
				$source,
				array( 'comment_status', 'taxonomy_assignment:category' )
			);
		} finally {
			remove_action( 'added_term_relationship', $fail, 20 );
			remove_filter( 'query', $trace_transactions );
		}

		self::assertSame( 1, $throws );
		self::assertNotEmpty(
			array_filter( $transaction_controls, static fn( string $query ): bool => str_starts_with( $query, 'ROLLBACK' ) ),
			wp_json_encode( $transaction_controls )
		);
		self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
		self::assertSame( 'failed', $failed['targets'][ (string) $target ]['status'] );
		self::assertSame( $source_before, $this->assigned_term_ids( $source, 'category' ), 'The source assignment must never change.' );
		self::assertSame( $target_before, $this->assigned_term_ids( $target, 'category' ), 'A post-insert hook failure must restore the exact target assignment.' );
		self::assertSame( 'closed', get_post( $source )->comment_status, 'The source field must never change.' );
		self::assertSame( 'open', get_post( $target )->comment_status, 'A sibling field written before the taxonomy failure must be restored.' );

		$retried = $engine->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( $target_term->term_id ), $this->assigned_term_ids( $target, 'category' ) );
		self::assertSame( 'closed', get_post( $target )->comment_status );
	}

	/** @dataProvider target_atomicity_transaction_modes */
	public function test_later_registered_meta_failure_restores_taxonomy_without_replaying_relationship_hooks( bool $transactions ): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$preserved   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt   = $this->tt_id( $source_term->term_id, 'category' );
		$target_tt   = $this->tt_id( $target_term->term_id, 'category' );
		$term_group  = $this->terms->insert_member( $source_tt, $source_term->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target_term->term_id, 'category', 'en', $term_group );
		wp_set_object_terms( $source, array( $source_term->term_id ), 'category' );
		wp_set_object_terms( $target, array( $preserved->term_id ), 'category' );
		update_post_meta( $source, 'consumer_atomicity_meta', 'source-value' );
		delete_post_meta( $target, 'consumer_atomicity_meta' );
		$this->set_fields(
			'post',
			'post',
			array(),
			array( 'taxonomy_assignment:category', 'consumer_atomicity_meta' )
		);

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->fields(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				if ( 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type ) {
					return array( 'category' => array( 'link' => true ) );
				}
				if ( 'pwmlang_post_fields' === $hook && 'post' === $post_type ) {
					$values['consumer_atomicity_meta'] = array(
						'key'      => 'consumer_atomicity_meta',
						'label'    => 'Consumer atomicity meta',
						'storage'  => 'post_meta',
						'meta_key' => 'consumer_atomicity_meta',
						'copy'     => false,
						'link'     => true,
					);
				}

				return $values;
			},
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
		$transaction         = $transactions
		? new Transaction( $wpdb )
		: new Transaction(
			$wpdb,
			array( $wpdb->posts ),
			support_reader: static fn(): bool => false
		);
		$engine              = $this->engine( $registry, $transaction );
		$set_events          = 0;
		$added_events        = 0;
		$meta_failures       = 0;
		$cached_new_count    = null;
		$target_count_before = (int) $target_term->count;
		$count_set       = static function ( int $object_id, array $_terms, array $_tt_ids, string $taxonomy ) use ( $target, &$set_events ): void {
			if ( $target === $object_id && 'category' === $taxonomy ) {
				++$set_events;
			}
		};
		$count_added     = static function ( int $object_id, int $_term_taxonomy_id, string $taxonomy ) use ( $target, &$added_events ): void {
			if ( $target === $object_id && 'category' === $taxonomy ) {
				++$added_events;
			}
		};
		$fail_meta_write = static function ( int $_meta_id, int $object_id, string $meta_key ) use ( $target, $target_term, &$meta_failures, &$cached_new_count ): void {
			if ( $target === $object_id && 'consumer_atomicity_meta' === $meta_key && 0 === $meta_failures++ ) {
				$cached_term      = get_term( $target_term->term_id, 'category' );
				$cached_new_count = $cached_term instanceof WP_Term ? (int) $cached_term->count : -1;
				throw new RuntimeException( 'Deterministic failure after the registered post-meta row was added.' );
			}
		};
		add_action( 'set_object_terms', $count_set, 20, 4 );
		add_action( 'added_term_relationship', $count_added, 20, 3 );
		add_action( 'added_post_meta', $fail_meta_write, 20, 3 );
		try {
			try {
				$failed = $engine->synchronize_post_as_system(
					$source,
					array( 'taxonomy_assignment:category', 'consumer_atomicity_meta' )
				);
			} finally {
				remove_action( 'added_post_meta', $fail_meta_write, 20 );
			}
			self::assertSame( 1, $meta_failures, 'The failure must happen after WordPress inserted the target meta row.' );
			self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
			self::assertSame( 'failed', $failed['targets'][ (string) $target ]['status'] );
			self::assertSame( 'failed', $failed['targets'][ (string) $target ]['fields']['taxonomy_assignment:category']['status'] );
			self::assertSame( 'failed', $failed['targets'][ (string) $target ]['fields']['consumer_atomicity_meta']['status'] );
			self::assertSame( array( $preserved->term_id ), $this->assigned_term_ids( $target, 'category' ) );
			self::assertGreaterThan( $target_count_before, $cached_new_count, 'The later failure must occur after WordPress caches the newly assigned term count.' );
			$restored_term = get_term( $target_term->term_id, 'category' );
			self::assertInstanceOf( WP_Term::class, $restored_term );
			self::assertSame( $target_count_before, (int) $restored_term->count, 'Rollback recovery must invalidate both previous and planned term caches.' );
			self::assertFalse( metadata_exists( 'post', $target, 'consumer_atomicity_meta' ), 'Recovery must preserve absent metadata as absent.' );
			self::assertSame( 1, $set_events, 'Hook-free compensation must not replay set_object_terms.' );
			self::assertSame( 1, $added_events, 'Hook-free compensation must not replay relationship additions.' );

			$retried = $engine->retry_as_system( $failed['id'] );
		} finally {
			remove_action( 'added_post_meta', $fail_meta_write, 20 );
			remove_action( 'set_object_terms', $count_set, 20 );
			remove_action( 'added_term_relationship', $count_added, 20 );
		}

		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( $target_term->term_id ), $this->assigned_term_ids( $target, 'category' ) );
		self::assertSame( 'source-value', get_post_meta( $target, 'consumer_atomicity_meta', true ) );
		self::assertSame( array( $source_term->term_id ), $this->assigned_term_ids( $source, 'category' ) );
		self::assertSame( 'source-value', get_post_meta( $source, 'consumer_atomicity_meta', true ) );
	}

	/** @return array<string, array{bool}> */
	public static function target_atomicity_transaction_modes(): array {
		return array(
			'transaction rollback'  => array( true ),
			'fallback compensation' => array( false ),
		);
	}

	public function test_nested_hook_assignment_outside_reserved_scope_fails_before_sql_and_releases_for_retry(): void {
		global $wpdb;

		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_category = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_category = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$old_category    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$nested_tag      = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$old_tag         = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$source_tt       = $this->tt_id( $source_category->term_id, 'category' );
		$target_tt       = $this->tt_id( $target_category->term_id, 'category' );
		$term_group      = $this->terms->insert_member( $source_tt, $source_category->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target_category->term_id, 'category', 'en', $term_group );
		$this->terms->insert_member( $this->tt_id( $nested_tag->term_id, 'post_tag' ), $nested_tag->term_id, 'post_tag', 'en' );
		$this->terms->insert_member( $this->tt_id( $old_tag->term_id, 'post_tag' ), $old_tag->term_id, 'post_tag', 'en' );
		wp_set_object_terms( $source, array( $source_category->term_id ), 'category' );
		wp_set_object_terms( $target, array( $old_category->term_id ), 'category' );
		wp_set_object_terms( $target, array( $old_tag->term_id ), 'post_tag' );
		$this->set_fields( 'post', 'post', array(), array( 'taxonomy_assignment:category' ) );

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'post_tag', Content_Mode::LINKED );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->fields(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				return 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type
				? array( 'category' => array( 'link' => true ) )
				: $values;
			},
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
		$transaction = new Transaction(
			$wpdb,
			array( $wpdb->posts ),
			support_reader: static fn(): bool => false
		);
		$engine      = $this->engine( $registry, $transaction );
		$attempts = 0;
		$nested   = static function ( int $object_id, int $_term_taxonomy_id, string $taxonomy ) use ( $target, $nested_tag, &$attempts ): void {
			if ( $target === $object_id && 'category' === $taxonomy && 0 === $attempts++ ) {
				wp_set_object_terms( $target, array( $nested_tag->term_id ), 'post_tag', false );
			}
		};
		add_action( 'added_term_relationship', $nested, 20, 3 );
		try {
			$failed = $engine->synchronize_post_as_system(
				$source,
				array( 'taxonomy_assignment:category' )
			);
		} finally {
			remove_action( 'added_term_relationship', $nested, 20 );
		}

		self::assertSame( 1, $attempts );
		self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
		self::assertSame( array( $old_category->term_id ), $this->assigned_term_ids( $target, 'category' ) );
		self::assertSame( array( $old_tag->term_id ), $this->assigned_term_ids( $target, 'post_tag' ), 'The unreserved nested write must fail before relationship SQL.' );
		self::assertSame( array( $source_category->term_id ), $this->assigned_term_ids( $source, 'category' ) );

		$observer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$keys     = array(
			'post:' . $target . ':category',
			'post:' . $target . ':post_tag',
			'term:' . $old_category->term_id,
			'term:' . $target_category->term_id,
			'term:' . $old_tag->term_id,
			'term:' . $nested_tag->term_id,
		);
		foreach ( $keys as $lock_key ) {
			$name = 'pwmlang-assign-' . substr( hash( 'sha256', $lock_key ), 0, 48 );
			self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) ), $lock_key );
			$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		$observer->close();

		$modes->set_post_mode( 'post', null );
		self::assertIsArray( wp_set_object_terms( $target, array( $nested_tag->term_id ), 'post_tag', false ), 'A failed linked insertion must not poison a later ordinary insertion outside assignment policy.' );
		self::assertSame( array( $nested_tag->term_id ), $this->assigned_term_ids( $target, 'post_tag' ) );
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		self::assertIsArray( wp_set_object_terms( $target, array( $old_tag->term_id ), 'post_tag', false ) );
		$retried = $engine->retry_as_system( $failed['id'] );
		self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
		self::assertSame( array( $target_category->term_id ), $this->assigned_term_ids( $target, 'category' ) );
	}

	public function test_two_taxonomy_union_blocks_opposite_order_direct_assignment_until_fallback_restore_releases(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$source = self::factory()->post->create();
		$target = self::factory()->post->create();
		$this->group_posts( $source, $target );
		$source_category = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_category = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$old_category    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tag      = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$target_tag      = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$old_tag         = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$concurrent_a    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$concurrent_b    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		foreach ( array( array( $source_category, $target_category, 'category' ), array( $source_tag, $target_tag, 'post_tag' ) ) as $translation ) {
			$source_tt  = $this->tt_id( $translation[0]->term_id, $translation[2] );
			$target_tt  = $this->tt_id( $translation[1]->term_id, $translation[2] );
			$term_group = $this->terms->insert_member( $source_tt, $translation[0]->term_id, $translation[2], 'de' );
			$this->terms->insert_member( $target_tt, $translation[1]->term_id, $translation[2], 'en', $term_group );
		}
		foreach ( array( $concurrent_a, $concurrent_b ) as $concurrent ) {
			$this->terms->insert_member( $this->tt_id( $concurrent->term_id, 'category' ), $concurrent->term_id, 'category', 'en' );
		}
		wp_set_object_terms( $source, array( $source_category->term_id ), 'category' );
		wp_set_object_terms( $source, array( $source_tag->term_id ), 'post_tag' );
		wp_set_object_terms( $target, array( $old_category->term_id ), 'category' );
		wp_set_object_terms( $target, array( $old_tag->term_id ), 'post_tag' );
		update_post_meta( $source, 'consumer_union_meta', 'source-value' );
		delete_post_meta( $target, 'consumer_union_meta' );
		$this->set_fields(
			'post',
			'post',
			array(),
			array( 'taxonomy_assignment:category', 'taxonomy_assignment:post_tag', 'consumer_union_meta' )
		);

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'post_tag', Content_Mode::LINKED );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->fields(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				if ( 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type ) {
					return array(
						'category' => array( 'link' => true ),
						'post_tag' => array( 'link' => true ),
					);
				}
				if ( 'pwmlang_post_fields' === $hook && 'post' === $post_type ) {
					$values['consumer_union_meta'] = array(
						'key'      => 'consumer_union_meta',
						'label'    => 'Consumer union meta',
						'storage'  => 'post_meta',
						'meta_key' => 'consumer_union_meta',
						'copy'     => false,
						'link'     => true,
					);
				}

				return $values;
			},
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
		$transaction = new Transaction(
			$wpdb,
			array( $wpdb->posts ),
			support_reader: static fn(): bool => false
		);
		$engine = $this->engine( $registry, $transaction );

		$prefix  = sys_get_temp_dir() . '/pwmlang-sync-union-' . wp_generate_uuid4();
		$ready   = $prefix . '-ready';
		$release = $prefix . '-release';
		$result  = $prefix . '-result';
		$worker  = null;
		$direct  = array( $concurrent_a->term_id, $concurrent_b->term_id );
		rsort( $direct, SORT_NUMERIC );
		$expected_direct = $direct;
		sort( $expected_direct, SORT_NUMERIC );
		$failure = function ( int $_meta_id, int $object_id, string $meta_key ) use ( $target, $direct, $ready, $release, $result, &$worker ): void {
			if ( $target !== $object_id || 'consumer_union_meta' !== $meta_key ) {
				return;
			}
			$worker = $this->start_assignment_worker(
				array(
					'type'          => 'assign',
					'post_id'       => $target,
					'term_ids'      => $direct,
					'taxonomy'      => 'category',
					'suppress_sync' => true,
				),
				$ready,
				$release,
				$result
			);
			$this->wait_for_race_file( $ready, $result, $worker );
			usleep( 250000 );
			self::assertFileDoesNotExist( $result, 'The direct assignment must wait on the complete target union through fallback restore.' );
			throw new RuntimeException( 'Deterministic failure after the later registered meta write.' );
		};

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		add_action( 'added_post_meta', $failure, 20, 3 );
		try {
			try {
				$failed = $engine->synchronize_post_as_system(
					$source,
					array( 'taxonomy_assignment:category', 'taxonomy_assignment:post_tag', 'consumer_union_meta' )
				);
			} finally {
				remove_action( 'added_post_meta', $failure, 20 );
			}
			self::assertIsArray( $worker );
			$this->wait_for_race_worker( $worker );
			$worker  = null;
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertTrue( $outcome['success'] ?? false, wp_json_encode( $outcome ) );
			self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
			self::assertSame( $expected_direct, $this->assigned_term_ids( $target, 'category' ), 'The newer direct assignment must commit after restore and must not be clobbered.' );
			self::assertSame( array( $old_tag->term_id ), $this->assigned_term_ids( $target, 'post_tag' ) );
			self::assertFalse( metadata_exists( 'post', $target, 'consumer_union_meta' ) );
			self::assertSame( array( $source_category->term_id ), $this->assigned_term_ids( $source, 'category' ) );
			self::assertSame( array( $source_tag->term_id ), $this->assigned_term_ids( $source, 'post_tag' ) );

			$observer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			foreach ( array( 'post:' . $target . ':category', 'post:' . $target . ':post_tag' ) as $key ) {
				$name = 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 );
				self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) ) );
				$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
			$observer->close();

			$retried = $engine->retry_as_system( $failed['id'] );
			self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
			self::assertSame( array( $target_category->term_id ), $this->assigned_term_ids( $target, 'category' ) );
			self::assertSame( array( $target_tag->term_id ), $this->assigned_term_ids( $target, 'post_tag' ) );
			self::assertSame( 'source-value', get_post_meta( $target, 'consumer_union_meta', true ) );
		} finally {
			remove_action( 'added_post_meta', $failure, 20 );
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $release, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			wp_delete_post( $target, true );
			wp_delete_post( $source, true );
			foreach ( array( $source_category, $target_category, $old_category, $concurrent_a, $concurrent_b ) as $term ) {
				wp_delete_term( $term->term_id, 'category' );
			}
			foreach ( array( $source_tag, $target_tag, $old_tag ) as $term ) {
				wp_delete_term( $term->term_id, 'post_tag' );
			}
			delete_option( Sync_Engine::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_direct_assignment_cannot_enter_between_taxonomy_snapshot_and_first_target_write(): void {
		global $wpdb;

		$source = self::factory()->post->create( array( 'comment_status' => 'closed' ) );
		$target = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$this->group_posts( $source, $target );
		$source_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$old_term    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$concurrent  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt   = $this->tt_id( $source_term->term_id, 'category' );
		$target_tt   = $this->tt_id( $target_term->term_id, 'category' );
		$group       = $this->terms->insert_member( $source_tt, $source_term->term_id, 'category', 'de' );
		$this->terms->insert_member( $target_tt, $target_term->term_id, 'category', 'en', $group );
		$this->terms->insert_member( $this->tt_id( $concurrent->term_id, 'category' ), $concurrent->term_id, 'category', 'en' );
		wp_set_object_terms( $source, array( $source_term->term_id ), 'category' );
		wp_set_object_terms( $target, array( $old_term->term_id ), 'category' );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status', 'taxonomy_assignment:category' ) );

		$modes = $this->content_modes();
		$modes->set_post_mode( 'post', Content_Mode::LINKED );
		$modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$mapper   = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );
		$registry = $this->fields(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				return 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type
				? array( 'category' => array( 'link' => true ) )
				: $values;
			},
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
		$transaction = new Transaction(
			$wpdb,
			array( $wpdb->posts ),
			support_reader: static fn(): bool => false
		);
		$engine  = $this->engine( $registry, $transaction );
		$prefix  = sys_get_temp_dir() . '/pwmlang-sync-before-write-' . wp_generate_uuid4();
		$ready   = $prefix . '-ready';
		$release = $prefix . '-release';
		$result  = $prefix . '-result';
		$worker  = null;
		$failures = 0;
		$failure = function ( int $post_id ) use ( $target, $concurrent, $ready, $release, $result, &$worker, &$failures ): void {
			if ( $target !== $post_id || 0 !== $failures++ ) {
				return;
			}
			$worker = $this->start_assignment_worker(
				array(
					'type'          => 'assign',
					'post_id'       => $target,
					'term_ids'      => array( $concurrent->term_id ),
					'taxonomy'      => 'category',
					'suppress_sync' => true,
				),
				$ready,
				$release,
				$result
			);
			$this->wait_for_race_file( $ready, $result, $worker );
			usleep( 250000 );
			self::assertFileDoesNotExist( $result, 'The direct assignment must not cross the snapshot-to-first-write window.' );
			throw new RuntimeException( 'Deterministic failure in the first sibling write.' );
		};

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		add_action( 'post_updated', $failure, 20, 1 );
		try {
			try {
				$failed = $engine->synchronize_post_as_system(
					$source,
					array( 'comment_status', 'taxonomy_assignment:category' )
				);
			} finally {
				remove_action( 'post_updated', $failure, 20 );
			}
			self::assertIsArray( $worker );
			$this->wait_for_race_worker( $worker );
			$worker  = null;
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertTrue( $outcome['success'] ?? false, wp_json_encode( $outcome ) );
			self::assertFalse( $failed['complete'], wp_json_encode( $failed ) );
			self::assertSame( 'open', get_post( $target )->comment_status );
			self::assertSame( array( $concurrent->term_id ), $this->assigned_term_ids( $target, 'category' ) );
			self::assertSame( 'closed', get_post( $source )->comment_status );
			self::assertSame( array( $source_term->term_id ), $this->assigned_term_ids( $source, 'category' ) );

			$retried = $engine->retry_as_system( $failed['id'] );
			self::assertTrue( $retried['complete'], wp_json_encode( $retried ) );
			self::assertSame( 'closed', get_post( $target )->comment_status );
			self::assertSame( array( $target_term->term_id ), $this->assigned_term_ids( $target, 'category' ) );
		} finally {
			remove_action( 'post_updated', $failure, 20 );
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $release, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			wp_delete_post( $target, true );
			wp_delete_post( $source, true );
			foreach ( array( $source_term, $target_term, $old_term, $concurrent ) as $term ) {
				wp_delete_term( $term->term_id, 'category' );
			}
			delete_option( Sync_Engine::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_outer_transaction_does_not_defer_real_operation_state_sql_failure(): void {
		global $wpdb;

		$source = self::factory()->post->create( array( 'comment_status' => 'closed' ) );
		$target = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$this->group_posts( $source, $target );
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$events   = 0;
		$pending  = \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb );
		$listener = static function () use ( &$events ): void {
			++$events;
		};
		$break    = static function ( string $query ): string {
			if (
				str_contains( $query, Sync_Engine::OPTION )
				&& str_contains( $query, 'SELECT option_value, autoload' )
			) {
				return 'SELECT option_value, autoload FROM pwmlang_missing_sync_state_table';
			}

			return $query;
		};
		add_action( 'pwmlang_object_synchronized', $listener );
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		try {
			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( 'synchronization state could not be read' );
			$this->engine()->synchronize_post_as_system( $source );
		} finally {
			$wpdb->suppress_errors( false );
			remove_filter( 'query', $break );
			remove_action( 'pwmlang_object_synchronized', $listener );
			self::assertSame( 'open', get_post( $target )->comment_status );
			self::assertSame( 0, $events );
			self::assertSame( $pending, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
		}
	}

	public function test_outer_repeatable_read_never_writes_a_replaced_target_membership(): void {
		global $wpdb;

		$source     = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'canonical',
			)
		);
		$old_target = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'old-unlinked',
			)
		);
		$new_target = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'new-member',
			)
		);
		$source_tt  = $this->tt_id( $source->term_id, 'category' );
		$old_tt     = $this->tt_id( $old_target->term_id, 'category' );
		$new_tt     = $this->tt_id( $new_target->term_id, 'category' );
		$group      = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
		$this->terms->insert_member( $old_tt, $old_target->term_id, 'category', 'en', $group );
		$field   = 'race_value';
		$setting = 'pwmlang_sync_outer_group_settings';
		$marker  = 'pwmlang_sync_outer_group_' . wp_generate_uuid4();
		$this->set_race_field_setting( $setting, $field );
		$ready  = tempnam( sys_get_temp_dir(), 'pwmlang-outer-group-ready-' );
		$result = tempnam( sys_get_temp_dir(), 'pwmlang-outer-group-result-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		$signal = $ready . '.go';
		$mover  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$mover->set_prefix( $wpdb->prefix );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$worker = null;
		try {
			$worker = $this->start_sync_race_worker( $source_tt, $field, $setting, $marker, $ready, $result, 'outer_group_wait' );
			$this->wait_for_race_trace( $ready, 'snapshot', $result, $worker );
			$table = $wpdb->prefix . 'pwmlang_term_translations';
			$mover->query( 'START TRANSACTION' );
			self::assertSame( 1, $mover->delete( $table, array( 'term_taxonomy_id' => $old_tt ), array( '%d' ) ) );
			self::assertSame(
				1,
				$mover->insert(
					$table,
					array(
						'group_id'         => $group,
						'term_taxonomy_id' => $new_tt,
						'term_id'          => $new_target->term_id,
						'taxonomy'         => 'category',
						'language'         => 'en',
						'created_at'       => gmdate( 'Y-m-d H:i:s' ),
					),
					array( '%s', '%d', '%d', '%s', '%s', '%s' )
				)
			);
			$mover->query( 'COMMIT' );
			touch( $signal );
			$this->wait_for_race_worker( $worker );
			$worker  = null;
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertStringContainsString( Repository_Conflict::class, $outcome['error'] ?? '', wp_json_encode( $outcome ) );
			self::assertSame( 'old-unlinked', $this->term_description( $old_tt ) );
			self::assertSame( 'new-member', $this->term_description( $new_tt ) );

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$this->set_fields( 'term', 'category', array(), array( $field ) );
			$adapter  = new PWMLANG_Race_Term_Adapter( $wpdb );
			$registry = $this->fields(
				static function ( string $hook, array $fields ) use ( $adapter, $field ): array {
					if ( 'pwmlang_term_fields' === $hook ) {
						$fields[ $field ] = new Field_Definition( 'term', $field, 'Race value', $adapter, true, true );
					}

					return $fields;
				},
				null,
				null,
				true
			);
			$fresh = $this->engine( $registry )->synchronize_term_as_system( $source_tt, 'category', array( $field ) );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertTrue( $fresh['complete'] );
			self::assertSame( 'canonical', $this->term_description( $new_tt ) );
			self::assertSame( 'old-unlinked', $this->term_description( $old_tt ) );
		} finally {
			$mover->query( 'ROLLBACK' );
			$mover->close();
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $result, $signal ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_outer_repeatable_read_rejects_membership_move_without_nesting_new_group_lock(): void {
		global $wpdb;

		$source        = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'current',
			)
		);
		$old_target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$new_target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt     = $this->tt_id( $source->term_id, 'category' );
		$old_target_tt = $this->tt_id( $old_target->term_id, 'category' );
		$new_target_tt = $this->tt_id( $new_target->term_id, 'category' );
		$old_group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
		$this->terms->insert_member( $old_target_tt, $old_target->term_id, 'category', 'en', $old_group );
		$new_group = $this->terms->insert_member( $new_target_tt, $new_target->term_id, 'category', 'en' );
		$field     = 'race_value';
		$setting   = 'pwmlang_sync_outer_membership_settings';
		$marker    = 'pwmlang_sync_outer_membership_' . wp_generate_uuid4();
		$this->set_race_field_setting( $setting, $field );
		$ready  = tempnam( sys_get_temp_dir(), 'pwmlang-outer-membership-ready-' );
		$result = tempnam( sys_get_temp_dir(), 'pwmlang-outer-membership-result-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		$mover      = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$new_locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$mover->set_prefix( $wpdb->prefix );
		$new_locker->set_prefix( $wpdb->prefix );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$new_name = Group_Lock::name( $new_group );
		self::assertSame( 1, (int) $new_locker->get_var( $new_locker->prepare( 'SELECT GET_LOCK(%s, %d)', $new_name, 5 ) ) );
		$signal = $ready . '.go';
		$worker = null;
		try {
			$worker = $this->start_sync_race_worker(
				$source_tt,
				$field,
				$setting,
				$marker,
				$ready,
				$result,
				'outer_membership_wait'
			);
			$this->wait_for_race_trace( $ready, 'snapshot', $result, $worker );
			$table = $wpdb->prefix . 'pwmlang_term_translations';
			self::assertSame(
				1,
				$mover->query(
					$mover->prepare(
						'UPDATE %i SET group_id = %s WHERE term_taxonomy_id = %d',
						$table,
						$new_group,
						$source_tt
					)
				)
			);
			$started = microtime( true );
			touch( $signal );
			$this->wait_for_race_worker( $worker );
			$worker = null;
			self::assertLessThan( 1.5, microtime( true ) - $started, 'The worker must not wait on the new group lock.' );
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertStringContainsString(
				Repository_Conflict::class,
				$outcome['error'] ?? '',
				wp_json_encode( compact( 'old_group', 'new_group', 'outcome' ) )
			);
		} finally {
			$new_locker->get_var( $new_locker->prepare( 'SELECT RELEASE_LOCK(%s)', $new_name ) );
			$mover->close();
			$new_locker->close();
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $result, $signal ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_outer_repeatable_read_merges_distinct_group_operation_committed_after_snapshot(): void {
		global $wpdb;

		$field   = 'race_value';
		$setting = 'pwmlang_sync_outer_state_settings';
		$marker  = 'pwmlang_sync_outer_state_' . wp_generate_uuid4();
		$this->set_race_field_setting( $setting, $field );
		$groups = array();
		foreach ( array( 'A', 'B' ) as $suffix ) {
			$source    = self::factory()->term->create_and_get(
				array(
					'taxonomy'    => 'category',
					'description' => 'canonical-' . $suffix,
				)
			);
			$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$source_tt = $this->tt_id( $source->term_id, 'category' );
			$target_tt = $this->tt_id( $target->term_id, 'category' );
			$group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
			$this->terms->insert_member( $target_tt, $target->term_id, 'category', 'en', $group );
			$groups[ $suffix ] = compact( 'source_tt' );
		}
		$ready_a  = tempnam( sys_get_temp_dir(), 'pwmlang-outer-state-ready-' );
		$ready_b  = tempnam( sys_get_temp_dir(), 'pwmlang-state-ready-' );
		$result_a = tempnam( sys_get_temp_dir(), 'pwmlang-outer-state-result-' );
		$result_b = tempnam( sys_get_temp_dir(), 'pwmlang-state-result-' );
		foreach ( array( $ready_a, $ready_b, $result_a, $result_b ) as $file ) {
			self::assertIsString( $file );
			unlink( $file );
		}
		$signal = $ready_a . '.go';
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$outer = null;
		try {
			$outer = $this->start_sync_race_worker( $groups['A']['source_tt'], $field, $setting, $marker, $ready_a, $result_a, 'outer_wait' );
			$this->wait_for_race_trace( $ready_a, 'snapshot', $result_a, $outer );
			$fresh = $this->start_sync_race_worker( $groups['B']['source_tt'], $field, $setting, $marker, $ready_b, $result_b, 'fresh' );
			$this->wait_for_race_worker( $fresh );
			touch( $signal );
			$this->wait_for_race_worker( $outer );
			$outer     = null;
			$outcome_a = json_decode( (string) file_get_contents( $result_a ), true, 512, JSON_THROW_ON_ERROR );
			$outcome_b = json_decode( (string) file_get_contents( $result_b ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $outcome_a, wp_json_encode( $outcome_a ) );
			self::assertArrayNotHasKey( 'error', $outcome_b, wp_json_encode( $outcome_b ) );
			$reader = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$reader->set_prefix( $wpdb->prefix );
			$operations = maybe_unserialize(
				(string) $reader->get_var(
					$reader->prepare(
						'SELECT option_value FROM %i WHERE option_name = %s',
						$reader->options,
						Sync_Engine::OPTION
					)
				)
			);
			self::assertIsArray( $operations );
			self::assertArrayHasKey( $outcome_a['operation']['id'], $operations );
			self::assertArrayHasKey( $outcome_b['operation']['id'], $operations );
			self::assertSame( '2', (string) $reader->get_var( $reader->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $reader->options, $marker ) ) );
			$reader->close();
		} finally {
			if ( is_array( $outer ) && is_resource( $outer['process'] ) ) {
				proc_terminate( $outer['process'], 9 );
				proc_close( $outer['process'] );
			}
			foreach ( array( $ready_a, $ready_b, $result_a, $result_b, $signal ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/**
	 * @dataProvider unconfirmed_outer_state_modes
	 */
	public function test_actual_deferred_state_is_discarded_without_confirmed_commit( string $mode ): void {
		global $wpdb;

		$field   = 'race_value';
		$setting = 'pwmlang_sync_unconfirmed_state_settings';
		$marker  = 'pwmlang_sync_unconfirmed_state_' . wp_generate_uuid4();
		$this->set_race_field_setting( $setting, $field );
		$groups = array();
		foreach ( array( 'A', 'B' ) as $suffix ) {
			$source    = self::factory()->term->create_and_get(
				array(
					'taxonomy'    => 'category',
					'description' => 'canonical-' . $suffix,
				)
			);
			$target    = self::factory()->term->create_and_get(
				array(
					'taxonomy'    => 'category',
					'description' => 'old-' . $suffix,
				)
			);
			$source_tt = $this->tt_id( $source->term_id, 'category' );
			$target_tt = $this->tt_id( $target->term_id, 'category' );
			$group     = $this->terms->insert_member( $source_tt, $source->term_id, 'category', 'de' );
			$this->terms->insert_member( $target_tt, $target->term_id, 'category', 'en', $group );
			$groups[ $suffix ] = compact( 'source_tt', 'target_tt' );
		}
		$ready_a  = tempnam( sys_get_temp_dir(), 'pwmlang-unconfirmed-ready-' );
		$ready_b  = tempnam( sys_get_temp_dir(), 'pwmlang-confirmed-ready-' );
		$result_a = tempnam( sys_get_temp_dir(), 'pwmlang-unconfirmed-result-' );
		$result_b = tempnam( sys_get_temp_dir(), 'pwmlang-confirmed-result-' );
		foreach ( array( $ready_a, $ready_b, $result_a, $result_b ) as $file ) {
			self::assertIsString( $file );
			unlink( $file );
		}
		$signal = $ready_a . '.go';
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$outer = null;
		try {
			$outer = $this->start_sync_race_worker( $groups['A']['source_tt'], $field, $setting, $marker, $ready_a, $result_a, $mode );
			$this->wait_for_race_trace( $ready_a, 'snapshot', $result_a, $outer );
			$fresh = $this->start_sync_race_worker( $groups['B']['source_tt'], $field, $setting, $marker, $ready_b, $result_b, 'fresh' );
			$this->wait_for_race_worker( $fresh );
			touch( $signal );
			$this->wait_for_race_worker( $outer );
			$outer     = null;
			$outcome_a = json_decode( (string) file_get_contents( $result_a ), true, 512, JSON_THROW_ON_ERROR );
			$outcome_b = json_decode( (string) file_get_contents( $result_b ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $outcome_a, wp_json_encode( $outcome_a ) );
			self::assertArrayNotHasKey( 'error', $outcome_b, wp_json_encode( $outcome_b ) );
			$reader = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$reader->set_prefix( $wpdb->prefix );
			$operations = maybe_unserialize(
				(string) $reader->get_var(
					$reader->prepare(
						'SELECT option_value FROM %i WHERE option_name = %s',
						$reader->options,
						Sync_Engine::OPTION
					)
				)
			);
			self::assertIsArray( $operations );
			self::assertArrayNotHasKey( $outcome_a['operation']['id'], $operations, wp_json_encode( $outcome_a ) );
			self::assertArrayHasKey( $outcome_b['operation']['id'], $operations );
			self::assertSame( '1', (string) $reader->get_var( $reader->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $reader->options, $marker ) ) );
			self::assertSame( 'old-A', $this->term_description( $groups['A']['target_tt'] ) );
			$reader->close();
		} finally {
			if ( is_array( $outer ) && is_resource( $outer['process'] ) ) {
				proc_terminate( $outer['process'], 9 );
				proc_close( $outer['process'] );
			}
			foreach ( array( $ready_a, $ready_b, $result_a, $result_b, $signal ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( $marker );
			delete_option( $setting );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function unconfirmed_outer_state_modes(): array {
		return array(
			'rollback'         => array( 'outer_rollback_wait' ),
			'unknown shutdown' => array( 'outer_unknown_wait' ),
		);
	}

	/**
	 * @dataProvider membership_mutation_modes
	 */
	public function test_outer_transaction_keeps_group_locked_against_membership_mutations( string $mode ): void {
		global $wpdb;

		$source = self::factory()->post->create(
			array(
				'post_status'    => 'publish',
				'comment_status' => 'closed',
			)
		);
		$target = self::factory()->post->create(
			array(
				'post_status'    => 'publish',
				'comment_status' => 'open',
			)
		);
		$this->group_posts( $source, $target );
		$group = (string) $this->posts->find_by_object( $source )['group_id'];
		$this->set_fields( 'post', 'post', array(), array( 'comment_status' ) );
		$worker_post = $target;
		$language    = 'fr';
		if ( 'replace' === $mode ) {
			$worker_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			$this->posts->insert_member( $worker_post, 'fr' );
			$language = 'en';
		}

		$ready  = tempnam( sys_get_temp_dir(), 'pwmlang-membership-ready-' );
		$result = tempnam( sys_get_temp_dir(), 'pwmlang-membership-result-' );
		self::assertIsString( $ready );
		self::assertIsString( $result );
		unlink( $ready );
		unlink( $result );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		$operation = $this->engine()->synchronize_post_as_system( $source, array( 'comment_status' ) );
		self::assertTrue( $operation['complete'] );
		$worker = $this->start_membership_worker( $mode, $worker_post, $group, $language, $ready, $result );
		try {
			$this->wait_for_race_file( $ready, $result, $worker );
			usleep( 250000 );
			self::assertFileDoesNotExist(
				$result,
				"The {$mode} mutation crossed synchronization's unresolved outer transaction."
			);

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$this->wait_for_race_worker( $worker );
			$worker  = null;
			$outcome = json_decode( (string) file_get_contents( $result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
			self::assertTrue( $outcome['result'] );
		} finally {
			if ( is_array( $worker ) && is_resource( $worker['process'] ) ) {
				proc_terminate( $worker['process'], 9 );
				proc_close( $worker['process'] );
			}
			foreach ( array( $ready, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'ROLLBACK' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function membership_mutation_modes(): array {
		return array(
			'unlink'  => array( 'remove' ),
			'change'  => array( 'change' ),
			'replace' => array( 'replace' ),
		);
	}

	/**
	 * @return array{process: resource, pipes: array<int, resource>, debug_file: string}
	 */
	private function start_sync_race_worker(
		int $source_id,
		string $field_key,
		string $settings_option,
		string $marker,
		string $ready_file,
		string $result_file,
		string $mode
	): array {
		global $wpdb;

		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-sync-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			(string) $source_id,
			'category',
			$marker,
			$ready_file,
			$result_file,
			$mode,
			$field_key,
			$settings_option,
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
			'process'    => $process,
			'pipes'      => $pipes,
			'debug_file' => $ready_file,
		);
	}

	/**
	 * @param array<string, mixed> $operation Worker assignment.
	 * @return array{process: resource, pipes: array<int, resource>, debug_file: string}
	 */
	private function start_assignment_worker(
		array $operation,
		string $ready_file,
		string $release_file,
		string $result_file
	): array {
		global $wpdb;

		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-term-assignment-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			(string) get_current_user_id(),
			wp_json_encode( $operation, JSON_THROW_ON_ERROR ),
			$ready_file,
			$release_file,
			$result_file,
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
			'process'    => $process,
			'pipes'      => $pipes,
			'debug_file' => $ready_file,
		);
	}

	/**
	 * @return array{process: resource, pipes: array<int, resource>, debug_file: string}
	 */
	private function start_membership_worker(
		string $mode,
		int $post_id,
		string $group_id,
		string $language,
		string $ready_file,
		string $result_file
	): array {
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
			$mode,
			(string) $post_id,
			$group_id,
			$language,
			$ready_file,
			$result_file,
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
			'process'    => $process,
			'pipes'      => $pipes,
			'debug_file' => $ready_file,
		);
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>, debug_file: string} $worker Worker.
	 */
	private function wait_for_race_file( string $file, string $result_file, array $worker ): void {
		$deadline = microtime( true ) + 5.0;
		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			if ( ! proc_get_status( $worker['process'] )['running'] ) {
				self::fail(
					"The stale synchronization worker exited before its handshake.\n"
					. stream_get_contents( $worker['pipes'][1] )
					. "\n"
					. stream_get_contents( $worker['pipes'][2] )
					. "\n"
					. ( file_exists( $result_file ) ? file_get_contents( $result_file ) : 'No result file.' )
				);
			}
			usleep( 20000 );
		}
		self::assertFileExists( $file, 'The synchronization race handshake timed out.' );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>, debug_file: string} $worker Worker.
	 */
	private function wait_for_race_trace( string $file, string $needle, string $result_file, array $worker ): void {
		$deadline = microtime( true ) + 5.0;
		while (
			( ! file_exists( $file ) || ! str_contains( (string) file_get_contents( $file ), $needle ) )
			&& microtime( true ) < $deadline
		) {
			if ( ! proc_get_status( $worker['process'] )['running'] ) {
				self::fail(
					"The synchronization worker exited before trace {$needle}.\n"
					. stream_get_contents( $worker['pipes'][1] )
					. "\n"
					. stream_get_contents( $worker['pipes'][2] )
					. "\n"
					. ( file_exists( $result_file ) ? file_get_contents( $result_file ) : 'No result file.' )
				);
			}
			usleep( 20000 );
		}
		self::assertFileExists( $file );
		self::assertStringContainsString( $needle, (string) file_get_contents( $file ) );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>, debug_file: string} $worker Worker.
	 */
	private function wait_for_race_worker( array $worker ): void {
		global $wpdb;

		$deadline = microtime( true ) + 8.0;
		do {
			$status = proc_get_status( $worker['process'] );
			if ( ! $status['running'] ) {
				$stderr = stream_get_contents( $worker['pipes'][2] );
				fclose( $worker['pipes'][1] );
				fclose( $worker['pipes'][2] );
				proc_close( $worker['process'] );
				self::assertSame( 0, $status['exitcode'], $stderr );
				return;
			}
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );

		$debug = file_exists( $worker['debug_file'] ) ? (string) file_get_contents( $worker['debug_file'] ) : 'No worker trace.';
		$id    = preg_match( '/^boot:(\d+)/', $debug, $matches ) ? (int) $matches[1] : 0;
		$state = 0 < $id
		? $wpdb->get_row( $wpdb->prepare( 'SELECT STATE, INFO FROM information_schema.PROCESSLIST WHERE ID = %d', $id ), ARRAY_A )
		: null;
		proc_terminate( $worker['process'], 9 );
		$stdout = stream_get_contents( $worker['pipes'][1] );
		$stderr = stream_get_contents( $worker['pipes'][2] );
		proc_close( $worker['process'] );
		self::fail( "The synchronization race worker exceeded its deadline.\n{$stdout}\n{$stderr}\n{$debug}\n" . wp_json_encode( $state ) );
	}

	private function worker_connection_id( string $ready_file ): int {
		$trace = (string) file_get_contents( $ready_file );
		self::assertSame( 1, preg_match( '/^boot:(\d+)/', $trace, $matches ) );

		return (int) $matches[1];
	}

	private function wait_for_worker_state( int $connection_id, string $expected ): void {
		global $wpdb;

		$deadline = microtime( true ) + 5.0;
		$state    = '';
		do {
			$state = (string) $wpdb->get_var(
				$wpdb->prepare( 'SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = %d', $connection_id )
			);
			if ( $expected === $state ) {
				return;
			}
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );

		self::assertSame( $expected, $state );
	}

	private function engine(
		?Field_Registry $registry = null,
		?Transaction $transaction = null
	): Sync_Engine {
		global $wpdb;

		$registry ??= $this->fields( null, $this->post_mapper(), $this->term_mapper() );
		$plan       = new Sync_Plan( $registry, Explicit_Dependency_Test_Factory::settings() );
		$group_lock = new Group_Lock( $wpdb, $transaction );
		return new Sync_Engine(
			$plan,
			$this->posts,
			$this->terms,
			$this->languages->catalog,
			$this->languages->availability,
			$group_lock,
			$wpdb,
			$transaction
		);
	}

	private function fields(
		?callable $filter = null,
		?callable $post_id_mapper = null,
		?callable $term_id_mapper = null,
		bool $allow_object_registrations = false,
		?callable $term_assignment_mapper = null,
		?callable $taxonomy_is_linked = null
	): Field_Registry {
		global $wpdb;

		return new Field_Registry(
			$wpdb,
			new Term_Identity_Reader( $wpdb ),
			filter: $filter,
			post_id_mapper: $post_id_mapper,
			term_id_mapper: $term_id_mapper,
			allow_object_registrations: $allow_object_registrations,
			term_assignment_mapper: $term_assignment_mapper,
			taxonomy_is_linked: $taxonomy_is_linked
		);
	}

	private function content_modes(): Content_Mode_Registry {
		return new Content_Mode_Registry(
			new Type_Registry(),
			new Taxonomy_Registry(),
			Explicit_Dependency_Test_Factory::settings()
		);
	}

	/** @return array<int, int> */
	private function assigned_term_ids( int $post_id, string $taxonomy ): array {
		global $wpdb;

		$query = $wpdb->prepare(
			'SELECT tt.term_id FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s
			ORDER BY tt.term_id',
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$post_id,
			$taxonomy
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', $wpdb->get_col( $query ) );
	}

	private function registered_assignment_registry(
		Taxonomy_Assignment_Mapper $mapper,
		Content_Mode_Registry $modes
	): Field_Registry {
		return $this->fields(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				return 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type
					? array(
						'category' => array(
							'copy' => true,
							'link' => true,
						),
					)
					: $values;
			},
			post_id_mapper: $this->post_mapper(),
			term_id_mapper: $this->term_mapper(),
			term_assignment_mapper: array( $mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
	}

	private function commit_sync_events(): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
	}

	private function link_posts_through_public_rest( int $source_id, int $target_id, string $language ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/post/' . $source_id . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'target_id' => $target_id,
				'language'  => $language,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function link_terms_through_public_rest(
		int $source_id,
		int $target_id,
		string $taxonomy,
		string $language
	): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/term/' . $source_id . '/link' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'taxonomy'  => $taxonomy,
				'target_id' => $target_id,
				'language'  => $language,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function post_mapper(): callable {
		return function ( mixed $value, int $_source, int $_target, string $language ): int {
			if ( 1 > (int) $value ) {
				return 0;
			}
			$row = $this->posts->find_by_object( (int) $value );
			if ( null === $row ) {
				return 0;
			}
			foreach ( $this->posts->find_group( (string) $row['group_id'] ) as $member ) {
				if ( $language === (string) $member['language'] ) {
					return (int) $member['post_id'];
				}
			}

			return 0;
		};
	}

	private function term_mapper(): callable {
		return function ( int $term_id, string $taxonomy, string $language ): ?int {
			global $wpdb;

			$query = $wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				$taxonomy
			);
			$tt_id = (int) $wpdb->get_var( $query );
			$row   = $this->terms->find_by_object( $tt_id );
			if ( null === $row ) {
				return null;
			}
			foreach ( $this->terms->find_group( (string) $row['group_id'] ) as $member ) {
				if ( $language === (string) $member['language'] ) {
					return (int) $member['term_id'];
				}
			}

			return null;
		};
	}

	private function group_posts( int ...$posts ): void {
		$codes = array( 'de', 'en', 'fr' );
		$group = null;
		foreach ( $posts as $index => $post_id ) {
			$this->posts->insert_member( $post_id, $codes[ $index ], $group );
			$group ??= (string) $this->posts->find_by_object( $post_id )['group_id'];
		}
	}

	private function set_race_field_setting( string $setting, string $field ): void {
		update_option(
			$setting,
			array(
				'field_selections' => array(
					'term' => array(
						'category' => array(
							'copy' => array(),
							'link' => array( $field ),
						),
					),
				),
			),
			false
		);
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

	/**
	 * Update directly so a save hook cannot mask the explicit test pass.
	 *
	 * @param array<string, scalar> $fields Fields.
	 */
	private function wpdb_update_post( int $post_id, array $fields ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	private function tt_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				$taxonomy
			)
		);
	}

	private function term_description( int $term_taxonomy_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT description FROM %i WHERE term_taxonomy_id = %d',
				$wpdb->term_taxonomy,
				$term_taxonomy_id
			)
		);
	}
}

final class PWMLANG_Failing_Meta_Adapter {

	/**
	 * @var array<int, int>
	 */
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
}

final class PWMLANG_Race_Term_Adapter {

	public function __construct( private wpdb $database ) {}

	public function read( int $object_id ): string {
		return (string) $this->database->get_var(
			$this->database->prepare(
				'SELECT description FROM %i WHERE term_taxonomy_id = %d',
				$this->database->term_taxonomy,
				$object_id
			)
		);
	}

	public function write( int $object_id, mixed $value ): void {
		$this->database->query(
			$this->database->prepare(
				'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d',
				$this->database->term_taxonomy,
				(string) $value,
				$object_id
			)
		);
	}
}

final class PWMLANG_Unsupported_Value_Adapter {

	/**
	 * @var resource
	 */
	private $value;

	public function __construct() {
		$this->value = fopen( 'php://memory', 'r+' );
	}

	public function __destruct() {
		if ( is_resource( $this->value ) ) {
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
}
