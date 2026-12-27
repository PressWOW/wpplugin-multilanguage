<?php
/**
 * Post translation service integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Operation_Failed;

/**
 * Verifies post translation-group behavior through the domain service.
 */
final class Post_Translations_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Post_Translation_Repository $repository;

	private Post_Translations $translations;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en', 'fr', 'it' ) as $position => $code ) {
			$this->languages->add( $this->language_data( $code, $position ) );
		}
		$this->repository   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->translations = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->translations->register_hooks();
	}

	public function tear_down(): void {
		global $wpdb;

		try {
			remove_action( 'deleted_post', array( $this->translations, 'delete_post' ) );
			parent::tear_down();
		} finally {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		}
	}

	public function test_any_member_lookup_reuses_one_prefetched_group_without_n_plus_one_queries(): void {
		global $wpdb;

		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$fr = self::factory()->post->create();

		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );
		$this->translations->attach( $fr, 'fr', $en );
		$fresh = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );

		$queries = array();
		$watcher = static function ( string $query ) use ( &$queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->prefix . 'pwmlang_post_translations' ) ) {
				$queries[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $watcher );
		try {
			$from_fr = $fresh->get_map( $fr );
			$from_de = $fresh->get_map( $de );
			$from_en = $fresh->get_map( $en );
		} finally {
			remove_filter( 'query', $watcher );
		}

		self::assertSame(
			array(
				'de' => $de,
				'en' => $en,
				'fr' => $fr,
			),
			$from_fr->translations()
		);
		self::assertSame( $from_fr, $from_de );
		self::assertSame( $from_fr, $from_en );
		self::assertSame( $en, $fresh->get_translation( $de, 'en' ) );
		self::assertCount( 2, $queries, 'One membership lookup and one prefetched group query are sufficient.' );
		self::assertSame(
			1,
			count( array_filter( $queries, static fn( string $query ): bool => str_contains( $query, 'ORDER BY language' ) ) )
		);
	}

	public function test_unlink_relink_and_confirmed_occupied_replacement_do_not_delete_content(): void {
		$de          = self::factory()->post->create();
		$old_en      = self::factory()->post->create();
		$replacement = self::factory()->post->create();

		$group = $this->translations->attach( $de, 'de' )->group_id();
		$this->translations->attach( $old_en, 'en', $de );
		$old_group = $this->translations->attach( $replacement, 'fr' )->group_id();

		try {
			$this->translations->replace( $de, $replacement, 'en' );
			self::fail( 'Replacing an occupied language must require confirmation.' );
		} catch ( Translation_Conflict $error ) {
			self::assertTrue( $error->requires_confirmation() );
		}

		$map = $this->translations->replace( $de, $replacement, 'en', true );
		self::assertSame( $group, $map->group_id() );
		self::assertSame(
			array(
				'de' => $de,
				'en' => $replacement,
			),
			$map->translations()
		);
		self::assertNull( $this->repository->find_by_object( $old_en ) );
		self::assertSame( array(), $this->repository->find_group( $old_group ) );
		self::assertNotNull( get_post( $old_en ) );

		$remaining = $this->translations->unlink( $de );
		self::assertSame( array( 'en' => $replacement ), $remaining->translations() );
		$new_group = $this->translations->attach( $de, 'de' )->group_id();
		self::assertNotSame( $group, $new_group );
		self::assertSame( $group, $this->translations->get_map( $replacement )->group_id() );
	}

	public function test_coordinated_replace_merges_compatible_singleton_groups(): void {
		global $wpdb;

		$english = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$german  = self::factory()->post->create( array( 'post_type' => 'post' ) );

		$english_group = $this->translations->attach( $english, 'en' )->group_id();
		$german_group  = $this->translations->attach( $german, 'de' )->group_id();
		$prepared      = false;
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			$map = $this->translations->coordinated_replace(
				$english,
				$german,
				'de',
				true,
				static fn(): bool => true,
				static function () use ( &$prepared ): bool {
					$prepared = true;
					return true;
				}
			);

			self::assertTrue( $prepared );
			self::assertSame( $english_group, $map->group_id() );
			self::assertSame(
				array(
					'de' => $german,
					'en' => $english,
				),
				$map->translations()
			);
			self::assertSame( array(), $this->repository->find_group( (string) $german_group ) );
			self::assertNotNull( get_post( $english ) );
			self::assertNotNull( get_post( $german ) );
		} finally {
			wp_delete_post( $german, true );
			wp_delete_post( $english, true );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_authoritative_type_lock_rejects_a_concurrent_cross_type_target_and_rolls_back_group_mutation(): void {
		global $wpdb;

		$source = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$target = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->translations->attach( $source, 'de' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $target ) );
		clean_post_cache( $target );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		$other      = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->prefix );
		$checkpoint = static function () use ( $other, $target ): void {
			$updated = $other->update(
				$other->posts,
				array( 'post_type' => 'page' ),
				array( 'ID' => $target )
			);
			self::assertSame( 1, $updated, $other->last_error );
		};
		$service    = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb,
			$checkpoint
		);

		try {
			$service->replace( $source, $target, 'en' );
			self::fail( 'The cross-post-type target should be rejected.' );
		} catch ( Translation_Operation_Failed $error ) {
			self::assertSame( 'pwmlang_invalid_assignment', $error->error->get_error_code() );
		} finally {
			self::assertSame( 'page', $other->get_var( $other->prepare( 'SELECT post_type FROM %i WHERE ID = %d', $other->posts, $target ) ) );
			self::assertNull( ( Explicit_Dependency_Test_Factory::posts( $other ) )->find_by_object( $target ) );
			self::assertSame( array( 'de' => $source ), $service->get_map( $source )->translations() );
			wp_delete_post( $target, true );
			wp_delete_post( $source, true );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_change_language_rejects_an_occupied_slot_and_refreshes_cached_maps(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );
		$before = $this->translations->get_map( $de );

		$this->expectException( Translation_Conflict::class );
		try {
			$this->translations->change_language( $en, 'de' );
		} finally {
			self::assertSame( $before, $this->translations->get_map( $de ) );
			self::assertSame( 'en', $this->repository->find_by_object( $en )['language'] );
		}
	}

	public function test_inactive_unknown_and_reserved_alias_languages_are_rejected(): void {
		$post = self::factory()->post->create();
		$this->languages->activate( 'it', false );

		foreach ( array( 'it', 'nl' ) as $code ) {
			try {
				$this->translations->attach( $post, $code );
				self::fail( 'Unavailable language was accepted.' );
			} catch ( Translation_Conflict $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}

		$this->languages->plan_code_change( 'fr', 'ch' );
		$this->translations->attach( $post, 'fr' );
		$alias_post = self::factory()->post->create();
		$this->expectException( Translation_Conflict::class );
		$this->translations->attach( $alias_post, 'ch' );
	}

	public function test_duplicate_repository_failures_are_exposed_as_domain_conflicts(): void {
		$de    = self::factory()->post->create();
		$other = self::factory()->post->create();
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $other, 'en' );

		$this->expectException( Translation_Conflict::class );
		$this->translations->attach( $other, 'fr', $de );
	}

	public function test_frozen_lifecycle_actions_publish_only_after_commit_with_uuid_payloads(): void {
		global $wpdb;

		$post_id  = self::factory()->post->create();
		$events   = array();
		$linked   = static function (
			string $object_kind,
			string $group_id,
			int $object_id,
			string $language,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( 'linked', $object_kind, $group_id, $object_id, $language, $taxonomy );
		};
		$unlinked = static function (
			string $object_kind,
			string $group_id,
			int $object_id,
			string $language,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( 'unlinked', $object_kind, $group_id, $object_id, $language, $taxonomy );
		};
		add_action( 'pwmlang_translation_linked', $linked, 10, 5 );
		add_action( 'pwmlang_translation_unlinked', $unlinked, 10, 5 );

		try {
			$group_id = $this->translations->attach( $post_id, 'de' )->group_id();
			self::assertSame( array(), $events, 'No lifecycle action may escape an uncommitted transaction.' );
			self::assertNotNull( $group_id );
			self::assertMatchesRegularExpression(
				'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
				$group_id
			);

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array( array( 'linked', 'post', $group_id, $post_id, 'de', '' ) ),
				$events
			);

			$this->translations->unlink( $post_id );
			self::assertCount( 1, $events, 'Unlink publication must also wait for its owning transaction.' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array(
					array( 'linked', 'post', $group_id, $post_id, 'de', '' ),
					array( 'unlinked', 'post', $group_id, $post_id, 'de', '' ),
				),
				$events
			);
		} finally {
			remove_action( 'pwmlang_translation_linked', $linked, 10 );
			remove_action( 'pwmlang_translation_unlinked', $unlinked, 10 );
			wp_delete_post( $post_id, true );
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_request_shutdown_discards_semantic_actions_when_outer_transaction_outcome_is_unknown(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$events  = array();
		$listener = static function () use ( &$events ): void {
			$events[] = current_action();
		};
		add_action( 'pwmlang_translation_linked', $listener, 10, 4 );

		try {
			$this->translations->attach( $post_id, 'de' );
			self::assertSame( array(), $events );
			self::assertTrue( ( new \PressWOW\MultiLanguage\Database\Transaction( $wpdb ) )->is_active() );

			\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
			$wpdb->query( 'ROLLBACK' );

			self::assertSame( array(), $events );
		} finally {
			remove_action( 'pwmlang_translation_linked', $listener, 10 );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_confirmed_replacement_publishes_authoritative_events_in_exact_order(): void {
		global $wpdb;

		$de          = self::factory()->post->create();
		$old_en      = self::factory()->post->create();
		$replacement = self::factory()->post->create();
		$events      = array();
		$listener    = static function (
			string $object_kind,
			string $group_id,
			int $object_id,
			string $language,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( current_action(), $object_kind, $group_id, $object_id, $language, $taxonomy );
		};
		add_action( 'pwmlang_translation_linked', $listener, 10, 5 );
		add_action( 'pwmlang_translation_unlinked', $listener, 10, 5 );

		try {
			$group     = $this->translations->attach( $de, 'de' )->group_id();
			$old_group = $this->translations->attach( $replacement, 'fr' )->group_id();
			$this->translations->attach( $old_en, 'en', $de );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$events = array();

			$this->translations->replace( $de, $replacement, 'en', true );
			self::assertSame( array(), $events );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

			self::assertSame(
				array(
					array( 'pwmlang_translation_unlinked', 'post', $group, $old_en, 'en', '' ),
					array( 'pwmlang_translation_unlinked', 'post', $old_group, $replacement, 'fr', '' ),
					array( 'pwmlang_translation_linked', 'post', $group, $replacement, 'en', '' ),
				),
				$events
			);
		} finally {
			remove_action( 'pwmlang_translation_linked', $listener, 10 );
			remove_action( 'pwmlang_translation_unlinked', $listener, 10 );
			foreach ( array( $de, $old_en, $replacement ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_language_changed_is_post_commit_and_skips_rollback_noop_and_failure(): void {
		global $wpdb;

		$unassigned = self::factory()->post->create();
		$de         = self::factory()->post->create();
		$en         = self::factory()->post->create();
		$events     = array();
		$listener   = static function (
			string $object_kind,
			int $object_id,
			string $old_code,
			string $new_code,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( $object_kind, $object_id, $old_code, $new_code, $taxonomy );
		};
		add_action( 'pwmlang_language_changed', $listener, 10, 5 );

		try {
			$this->translations->change_language( $unassigned, 'fr' );
			self::assertSame( array(), $events );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame( array( array( 'post', $unassigned, '', 'fr', '' ) ), $events );

			$wpdb->query( 'START TRANSACTION' );
			$this->translations->change_language( $unassigned, 'it' );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertCount( 1, $events );

			$wpdb->query( 'START TRANSACTION' );
			$this->translations->change_language( $unassigned, 'fr' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertCount( 1, $events );

			$wpdb->query( 'START TRANSACTION' );
			$this->translations->attach( $de, 'de' );
			$this->translations->attach( $en, 'en', $de );
			try {
				$this->translations->change_language( $en, 'de' );
				self::fail( 'An occupied language change must fail.' );
			} catch ( Translation_Conflict $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertCount( 1, $events );
		} finally {
			remove_action( 'pwmlang_language_changed', $listener, 10 );
			foreach ( array( $unassigned, $de, $en ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_outer_rollback_cannot_leave_transaction_visible_post_maps_cached(): void {
		global $wpdb;

		$de          = self::factory()->post->create();
		$en          = self::factory()->post->create();
		$replacement = self::factory()->post->create();
		$attached    = self::factory()->post->create();

		try {
			$this->translations->attach( $de, 'de' );
			$this->translations->attach( $en, 'en', $de );
			$this->translations->attach( $replacement, 'fr' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

			$observed = array();

			$service = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->attach( $attached, 'it', $de );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['attach'] = $service->get_map( $de )->translations();

			$service = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->replace( $de, $replacement, 'en', true );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['replace'] = $service->get_map( $replacement )->translations();

			$service = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->unlink( $en );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['unlink'] = $service->get_map( $de )->translations();

			$service = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->change_language( $en, 'it' );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['change'] = $service->get_map( $en )->translations();

			self::assertSame(
				array(
					'attach'  => array( 'de' => $de, 'en' => $en ),
					'replace' => array( 'fr' => $replacement ),
					'unlink'  => array( 'de' => $de, 'en' => $en ),
					'change'  => array( 'de' => $de, 'en' => $en ),
				),
				$observed
			);
		} finally {
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			foreach ( array( $de, $en, $replacement, $attached ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_permanent_delete_cleans_only_the_deleted_membership(): void {
		$de = self::factory()->post->create();
		$en = self::factory()->post->create();
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );

		wp_delete_post( $de, true );

		self::assertNull( $this->repository->find_by_object( $de ) );
		self::assertSame( array( 'en' => $en ), $this->translations->get_map( $en )->translations() );

		wp_delete_post( $en, true );
		self::assertTrue( $this->translations->get_map( $en )->is_empty() );
	}

	public function test_ungrouped_delete_precheck_preserves_caller_owned_autocommit_mode(): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 0' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction( $wpdb, 'delete-precheck-ownership' );

		try {
			$transaction_context = new \PressWOW\MultiLanguage\Database\Transaction( $wpdb );
			if ( $transaction_context->supports_in_transaction_variable() ) {
				self::assertFalse( $transaction_context->is_active() );
			} else {
				self::assertSame( 0, (int) $wpdb->get_var( 'SELECT @@session.autocommit' ) );
			}
			$this->translations->delete_post( PHP_INT_MAX );
			self::assertTrue( $transaction_context->is_active() );
			self::assertSame( 1, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		} finally {
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_cleanup_runs_only_after_successful_post_and_attachment_deletion(): void {
		global $wpdb;

		$post       = self::factory()->post->create();
		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->translations->attach( $post, 'de' );
		$this->translations->attach( $attachment, 'en' );
		$observed_before_cleanup = array();
		$observer                = function ( int $post_id ) use ( &$observed_before_cleanup ): void {
			$observed_before_cleanup[ $post_id ] = null !== $this->repository->find_by_object( $post_id );
		};
		add_action( 'deleted_post', $observer, 9, 1 );

		$block = static function ( mixed $delete, WP_Post $candidate ) use ( $post ): mixed {
			return $post === $candidate->ID ? false : $delete;
		};
		add_filter( 'pre_delete_post', $block, 10, 2 );
		try {
			self::assertFalse( wp_delete_post( $post, true ) );
			self::assertNotNull( $this->repository->find_by_object( $post ) );
		} finally {
			remove_filter( 'pre_delete_post', $block, 10 );
		}

		wp_delete_post( $post, true );
		wp_delete_attachment( $attachment, true );
		remove_action( 'deleted_post', $observer, 9 );

		self::assertSame(
			array(
				$post       => true,
				$attachment => true,
			),
			$observed_before_cleanup
		);
		self::assertNull( $this->repository->find_by_object( $post ) );
		self::assertNull( $this->repository->find_by_object( $attachment ) );
	}

	public function test_permanent_delete_repairs_an_orphan_membership_with_a_null_core_language(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$table   = $wpdb->prefix . 'pwmlang_post_translations';
		$wpdb->insert(
			$table,
			array(
				'group_id'   => '80000000-0000-4000-8000-000000000001',
				'post_id'    => $post_id,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		self::assertNull( get_post( $post_id )->language );

		wp_delete_post( $post_id, true );

		self::assertNull( $this->repository->find_by_object( $post_id ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function language_data( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_CH',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	public function test_empty_translation_map_is_negatively_cached_and_invalidated_on_attach(): void {
		global $wpdb;

		$unlinked_id         = self::factory()->post->create();
		$translation_queries = 0;
		$watcher             = static function ( string $query ) use ( &$translation_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->prefix . 'pwmlang_post_translations' ) ) {
				++$translation_queries;
			}

			return $query;
		};

		add_filter( 'query', $watcher );
		try {
			self::assertSame( array(), $this->translations->get_map( $unlinked_id )->translations() );
			self::assertSame( 1, $translation_queries );

			self::assertSame( array(), $this->translations->get_map( $unlinked_id )->translations() );
			self::assertSame( array(), $this->translations->get_map( $unlinked_id )->translations() );
			self::assertSame( 1, $translation_queries );
		} finally {
			remove_filter( 'query', $watcher );
		}

		$this->translations->attach( $unlinked_id, 'de' );
		self::assertSame( array( 'de' => $unlinked_id ), $this->translations->get_map( $unlinked_id )->translations() );
	}

	public function test_empty_map_cache_invalidates_across_peers_in_transaction_and_on_group_flush(): void {
		global $wpdb;

		$first_id  = self::factory()->post->create();
		$second_id = self::factory()->post->create();
		$peer      = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);

		self::assertSame( array(), $peer->get_map( $first_id )->translations() );
		$this->translations->attach( $first_id, 'de' );
		self::assertSame( array( 'de' => $first_id ), $peer->get_map( $first_id )->translations() );

		self::assertSame( array(), $peer->get_map( $second_id )->translations() );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => '80000000-0000-4000-8000-000000000099',
				'post_id'    => $second_id,
				'language'   => 'en',
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%s' )
		);
		wp_cache_flush_group( 'pwmlang_database' );
		self::assertSame( array( 'en' => $second_id ), $peer->get_map( $second_id )->translations() );
	}
}
