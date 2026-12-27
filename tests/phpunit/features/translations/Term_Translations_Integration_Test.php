<?php
/**
 * Term translation service integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;

/**
 * Verifies taxonomy-bound term translation behavior.
 */
final class Term_Translations_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Term_Translation_Repository $repository;

	private Term_Translations $translations;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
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
		$this->repository   = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$this->translations = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->translations->register_hooks();
	}

	public function tear_down(): void {
		global $wpdb;

		try {
			remove_action(
				'delete_term',
				array( $this->translations, 'delete_term' )
			);
			parent::tear_down();
		} finally {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		}
	}

	public function test_any_member_lookup_prefetches_a_taxonomy_bound_group(): void {
		global $wpdb;

		$de    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$en    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$de_tt = $this->term_taxonomy_id( $de->term_id, 'category' );
		$en_tt = $this->term_taxonomy_id( $en->term_id, 'category' );
		$this->translations->attach( $de_tt, $de->term_id, 'category', 'de' );
		$this->translations->attach( $en_tt, $en->term_id, 'category', 'en', $de_tt );
		$fresh = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );

		$queries = array();
		$watcher = static function ( string $query ) use ( &$queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->prefix . 'pwmlang_term_translations' ) ) {
				$queries[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $watcher );
		try {
			$from_en = $fresh->get_map( $en_tt );
			$from_de = $fresh->get_map( $de_tt );
		} finally {
			remove_filter( 'query', $watcher );
		}

		self::assertSame(
			array(
				'de' => $de_tt,
				'en' => $en_tt,
			),
			$from_en->translations()
		);
		self::assertSame( 'category', $from_en->taxonomy() );
		self::assertSame( $from_en, $from_de );
		self::assertCount( 2, $queries );
	}

	public function test_cross_taxonomy_attach_and_replace_are_rejected_without_source_mutation(): void {
		$category    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$tag         = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$category_tt = $this->term_taxonomy_id( $category->term_id, 'category' );
		$tag_tt      = $this->term_taxonomy_id( $tag->term_id, 'post_tag' );
		$this->translations->attach( $category_tt, $category->term_id, 'category', 'de' );

		try {
			$this->translations->attach( $tag_tt, $tag->term_id, 'post_tag', 'en', $category_tt );
			self::fail( 'A group accepted a member from another taxonomy.' );
		} catch ( Translation_Conflict $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		self::assertNull( $this->repository->find_by_object( $tag_tt ) );
		self::assertSame( 'de', $this->repository->find_by_object( $category_tt )['language'] );
	}

	public function test_unlink_relink_confirmed_replace_and_delete_cleanup_preserve_terms(): void {
		$de          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$old_en      = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$replacement = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$de_tt       = $this->term_taxonomy_id( $de->term_id, 'category' );
		$old_en_tt   = $this->term_taxonomy_id( $old_en->term_id, 'category' );
		$replace_tt  = $this->term_taxonomy_id( $replacement->term_id, 'category' );

		$group = $this->translations->attach( $de_tt, $de->term_id, 'category', 'de' )->group_id();
		$this->translations->attach( $old_en_tt, $old_en->term_id, 'category', 'en', $de_tt );
		$this->translations->attach( $replace_tt, $replacement->term_id, 'category', 'fr' );

		try {
			$this->translations->replace( $de_tt, $replace_tt, $replacement->term_id, 'category', 'en' );
			self::fail( 'Occupied replacement did not require confirmation.' );
		} catch ( Translation_Conflict $error ) {
			self::assertTrue( $error->requires_confirmation() );
		}

		$map = $this->translations->replace(
			$de_tt,
			$replace_tt,
			$replacement->term_id,
			'category',
			'en',
			true
		);
		self::assertSame( $group, $map->group_id() );
		self::assertSame(
			array(
				'de' => $de_tt,
				'en' => $replace_tt,
			),
			$map->translations()
		);
		self::assertNotNull( get_term( $old_en->term_id, 'category' ) );

		$this->translations->unlink( $de_tt );
		$new_group = $this->translations->attach( $de_tt, $de->term_id, 'category', 'de' )->group_id();
		self::assertNotSame( $group, $new_group );

		$membership_existed_during_core_delete = false;
		$delete_observer                       = function (
			int $term_id,
			int $term_taxonomy_id
		) use (
			$replacement,
			$replace_tt,
			&$membership_existed_during_core_delete
		): void {
			if ( $replacement->term_id === $term_id && $replace_tt === $term_taxonomy_id ) {
				$membership_existed_during_core_delete = null !== $this->repository->find_by_object( $replace_tt );
			}
		};
		add_action( 'delete_term', $delete_observer, 9, 2 );
		try {
			wp_delete_term( $replacement->term_id, 'category' );
		} finally {
			remove_action( 'delete_term', $delete_observer, 9 );
		}

		self::assertTrue( $membership_existed_during_core_delete );
		self::assertNull( $this->repository->find_by_object( $replace_tt ) );
		self::assertTrue( $this->repository->find_group( $group ) === array() );
	}

	public function test_term_lifecycle_order_language_change_and_rollback_are_post_commit(): void {
		global $wpdb;

		$de                  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$old_en              = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$replacement         = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$de_tt               = $this->term_taxonomy_id( $de->term_id, 'category' );
		$old_en_tt           = $this->term_taxonomy_id( $old_en->term_id, 'category' );
		$replace_tt          = $this->term_taxonomy_id( $replacement->term_id, 'category' );
		$events              = array();
		$membership_listener = static function (
			string $object_kind,
			string $group_id,
			int $object_id,
			string $language,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( current_action(), $object_kind, $group_id, $object_id, $language, $taxonomy );
		};
		$language_listener   = static function (
			string $object_kind,
			int $object_id,
			string $old_code,
			string $new_code,
			string $taxonomy
		) use ( &$events ): void {
			$events[] = array( current_action(), $object_kind, $object_id, $old_code, $new_code, $taxonomy );
		};
		add_action( 'pwmlang_translation_linked', $membership_listener, 10, 5 );
		add_action( 'pwmlang_translation_unlinked', $membership_listener, 10, 5 );
		add_action( 'pwmlang_language_changed', $language_listener, 10, 5 );

		try {
			$group = $this->translations->attach( $de_tt, $de->term_id, 'category', 'de' )->group_id();
			$this->translations->attach( $old_en_tt, $old_en->term_id, 'category', 'en', $de_tt );
			$old_group = $this->translations->attach(
				$replace_tt,
				$replacement->term_id,
				'category',
				'fr'
			)->group_id();
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array(
					array( 'pwmlang_translation_linked', 'term', $group, $de->term_id, 'de', 'category' ),
					array( 'pwmlang_translation_linked', 'term', $group, $old_en->term_id, 'en', 'category' ),
					array( 'pwmlang_translation_linked', 'term', $old_group, $replacement->term_id, 'fr', 'category' ),
				),
				$events
			);
			$events = array();

			$this->translations->replace(
				$de_tt,
				$replace_tt,
				$replacement->term_id,
				'category',
				'en',
				true
			);
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array(
					array( 'pwmlang_translation_unlinked', 'term', $group, $old_en->term_id, 'en', 'category' ),
					array( 'pwmlang_translation_unlinked', 'term', $old_group, $replacement->term_id, 'fr', 'category' ),
					array( 'pwmlang_translation_linked', 'term', $group, $replacement->term_id, 'en', 'category' ),
				),
				$events
			);

			$events = array();
			$wpdb->query( 'START TRANSACTION' );
			$this->translations->change_language( $de_tt, 'fr' );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( array(), $events );

			$wpdb->query( 'START TRANSACTION' );
			$this->translations->change_language( $de_tt, 'fr' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array( array( 'pwmlang_language_changed', 'term', $de->term_id, 'de', 'fr', 'category' ) ),
				$events
			);

			$events = array();
			$wpdb->query( 'START TRANSACTION' );
			$this->translations->unlink( $de_tt );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array( array( 'pwmlang_translation_unlinked', 'term', $group, $de->term_id, 'fr', 'category' ) ),
				$events
			);
		} finally {
			remove_action( 'pwmlang_translation_linked', $membership_listener, 10 );
			remove_action( 'pwmlang_translation_unlinked', $membership_listener, 10 );
			remove_action( 'pwmlang_language_changed', $language_listener, 10 );
			foreach ( array( $de, $old_en, $replacement ) as $term ) {
				wp_delete_term( $term->term_id, 'category' );
			}
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_outer_rollback_cannot_leave_transaction_visible_term_maps_cached(): void {
		global $wpdb;

		$de          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$en          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$replacement = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$attached    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$de_tt       = $this->term_taxonomy_id( $de->term_id, 'category' );
		$en_tt       = $this->term_taxonomy_id( $en->term_id, 'category' );
		$replace_tt  = $this->term_taxonomy_id( $replacement->term_id, 'category' );
		$attached_tt = $this->term_taxonomy_id( $attached->term_id, 'category' );

		try {
			$this->translations->attach( $de_tt, $de->term_id, 'category', 'de' );
			$this->translations->attach( $en_tt, $en->term_id, 'category', 'en', $de_tt );
			$this->translations->attach( $replace_tt, $replacement->term_id, 'category', 'fr' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

			$observed = array();

			$service = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->attach( $attached_tt, $attached->term_id, 'category', 'fr', $de_tt );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['attach'] = $service->get_map( $de_tt )->translations();

			$service = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->replace( $de_tt, $replace_tt, $replacement->term_id, 'category', 'en', true );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['replace'] = $service->get_map( $replace_tt )->translations();

			$service = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->unlink( $en_tt );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['unlink'] = $service->get_map( $de_tt )->translations();

			$service = Translation_Service_Test_Factory::terms( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$service->change_language( $en_tt, 'fr' );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			$observed['change'] = $service->get_map( $en_tt )->translations();

			self::assertSame(
				array(
					'attach'  => array( 'de' => $de_tt, 'en' => $en_tt ),
					'replace' => array( 'fr' => $replace_tt ),
					'unlink'  => array( 'de' => $de_tt, 'en' => $en_tt ),
					'change'  => array( 'de' => $de_tt, 'en' => $en_tt ),
				),
				$observed
			);
		} finally {
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			foreach ( array( $de, $en, $replacement, $attached ) as $term ) {
				wp_delete_term( $term->term_id, 'category' );
			}
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_term_group_creation_retries_uuid_collision_through_service(): void {
		global $wpdb;

		$first_uuid  = '90000000-0000-4000-8000-000000000001';
		$second_uuid = '90000000-0000-4000-8000-000000000002';
		$first       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$second      = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$first_tt    = $this->term_taxonomy_id( $first->term_id, 'category' );
		$second_tt   = $this->term_taxonomy_id( $second->term_id, 'category' );
		( Explicit_Dependency_Test_Factory::terms( $wpdb, static fn(): string => $first_uuid ) )
			->insert_member( $first_tt, $first->term_id, 'category', 'de' );
		$candidates = array( $first_uuid, $second_uuid );
		$repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			static function () use ( &$candidates ): string {
				return (string) array_shift( $candidates );
			}
		);
		$service    = Translation_Service_Test_Factory::terms( $repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );

		self::assertSame(
			$second_uuid,
			$service->attach( $second_tt, $second->term_id, 'category', 'en' )->group_id()
		);
	}

	public function test_permanent_delete_repairs_an_orphan_membership_with_a_null_core_language(): void {
		global $wpdb;

		$term  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$tt_id = $this->term_taxonomy_id( $term->term_id, 'category' );
		$table = $wpdb->prefix . 'pwmlang_term_translations';
		$wpdb->insert(
			$table,
			array(
				'group_id'         => '80000000-0000-4000-8000-000000000002',
				'term_taxonomy_id' => $tt_id,
				'term_id'          => $term->term_id,
				'taxonomy'         => 'category',
				'language'         => 'de',
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		self::assertNull( get_term( $term->term_id, 'category' )->language );

		wp_delete_term( $term->term_id, 'category' );

		self::assertNull( $this->repository->find_by_object( $tt_id ) );
	}

	/**
	 * Return one taxonomy row ID.
	 */
	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$term_id,
				$taxonomy
			)
		);
	}

	public function test_empty_term_translation_map_is_negatively_cached_and_invalidated_on_attach(): void {
		global $wpdb;

		$term  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term );
		$tt_id               = $this->term_taxonomy_id( $term->term_id, 'category' );
		$translation_queries = 0;
		$watcher             = static function ( string $query ) use ( &$translation_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->prefix . 'pwmlang_term_translations' ) ) {
				++$translation_queries;
			}

			return $query;
		};

		add_filter( 'query', $watcher );
		try {
			self::assertSame( array(), $this->translations->get_map( $tt_id )->translations() );
			self::assertSame( 1, $translation_queries );

			self::assertSame( array(), $this->translations->get_map( $tt_id )->translations() );
			self::assertSame( array(), $this->translations->get_map( $tt_id )->translations() );
			self::assertSame( 1, $translation_queries );
		} finally {
			remove_filter( 'query', $watcher );
		}

		$this->translations->attach( $tt_id, $term->term_id, 'category', 'de' );
		self::assertSame( array( 'de' => $tt_id ), $this->translations->get_map( $tt_id )->translations() );
	}

	public function test_empty_term_map_cache_invalidates_across_peers_in_transaction_and_on_group_flush(): void {
		global $wpdb;

		$first  = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$second = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $first );
		self::assertInstanceOf( WP_Term::class, $second );
		$first_tt  = $this->term_taxonomy_id( $first->term_id, 'category' );
		$second_tt = $this->term_taxonomy_id( $second->term_id, 'category' );
		$peer      = Translation_Service_Test_Factory::terms(
			Explicit_Dependency_Test_Factory::terms( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);

		self::assertSame( array(), $peer->get_map( $first_tt )->translations() );
		$this->translations->attach( $first_tt, $first->term_id, 'category', 'de' );
		self::assertSame( array( 'de' => $first_tt ), $peer->get_map( $first_tt )->translations() );

		self::assertSame( array(), $peer->get_map( $second_tt )->translations() );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_term_translations',
			array(
				'group_id'         => '80000000-0000-4000-8000-000000000098',
				'term_taxonomy_id' => $second_tt,
				'term_id'          => $second->term_id,
				'taxonomy'         => 'category',
				'language'         => 'en',
				'created_at'       => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s' )
		);
		wp_cache_flush_group( 'pwmlang_database' );
		self::assertSame( array( 'en' => $second_tt ), $peer->get_map( $second_tt )->translations() );
	}
}
