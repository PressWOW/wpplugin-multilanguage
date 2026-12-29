<?php
/**
 * Term translation service integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;

/** Verifies taxonomy-bound term translation behavior. */
final class Term_Translations_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private Term_Translation_Repository $repository;
	private Term_Translations $translations;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de' );
		$this->languages    = Test_Service_Factory::languages();
		$this->repository   = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$this->translations = $this->fresh_service();
		$this->translations->register_hooks();
	}

	public function tear_down(): void {
		remove_action( 'delete_term', array( $this->translations, 'delete_term' ) );
		parent::tear_down();
	}

	public function test_any_member_lookup_prefetches_a_taxonomy_bound_group(): void {
		list( $de_id, $de_tt ) = $this->create_term();
		list( $en_id, $en_tt ) = $this->create_term();
		$this->translations->attach( $de_tt, $de_id, 'category', 'de' );
		$this->translations->attach( $en_tt, $en_id, 'category', 'en', $de_tt );
		$fresh                   = $this->fresh_service();
		list( $maps, $queries )  = $this->count_table_queries( static fn(): array => array( $fresh->get_map( $en_tt ), $fresh->get_map( $de_tt ) ) );
		list( $en_map, $de_map ) = $maps;

		self::assertSame( array_combine( array( 'de', 'en' ), array( $de_tt, $en_tt ) ), $en_map->translations() );
		self::assertSame( 'category', $en_map->taxonomy() );
		self::assertSame( $en_map, $de_map );
		self::assertCount( 2, $queries );
	}

	public function test_cross_taxonomy_attach_and_replace_are_rejected_without_source_mutation(): void {
		list( $cat_id, $cat_tt ) = $this->create_term( 'category' );
		list( $tag_id, $tag_tt ) = $this->create_term( 'post_tag' );
		$this->translations->attach( $cat_tt, $cat_id, 'category', 'de' );

		self::assert_conflict( fn() => $this->translations->attach( $tag_tt, $tag_id, 'post_tag', 'en', $cat_tt ) );
		self::assertNull( $this->repository->find_by_object( $tag_tt ) );
		self::assertSame( 'de', $this->repository->find_by_object( $cat_tt )['language'] );
	}

	public function test_unlink_relink_confirmed_replace_and_delete_cleanup_preserve_terms(): void {
		list( $de_id, $de_tt )           = $this->create_term();
		list( $old_en_id, $old_en_tt )   = $this->create_term();
		list( $replace_id, $replace_tt ) = $this->create_term();
		$group                           = $this->translations->attach( $de_tt, $de_id, 'category', 'de' )->group_id();
		$this->translations->attach( $old_en_tt, $old_en_id, 'category', 'en', $de_tt );
		$this->translations->attach( $replace_tt, $replace_id, 'category', 'fr' );

		self::assert_conflict( fn() => $this->translations->replace( $de_tt, $replace_tt, $replace_id, 'category', 'en' ), true );
		$map = $this->translations->replace( $de_tt, $replace_tt, $replace_id, 'category', 'en', true );
		self::assertSame( $group, $map->group_id() );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $de_tt, $replace_tt ) ), $map->translations() );
		self::assertNotNull( get_term( $old_en_id, 'category' ) );

		$this->translations->unlink( $de_tt );
		self::assertNotSame( $group, $this->translations->attach( $de_tt, $de_id, 'category', 'de' )->group_id() );

		$existed_during_delete = false;
		$delete_observer       = function ( int $term_id, int $tt_id ) use ( $replace_id, $replace_tt, &$existed_during_delete ): void {
			if ( $replace_id === $term_id && $replace_tt === $tt_id ) {
				$existed_during_delete = null !== $this->repository->find_by_object( $replace_tt );
			}
		};
		add_action( 'delete_term', $delete_observer, 9, 2 );
		try {
			wp_delete_term( $replace_id, 'category' );
		} finally {
			remove_action( 'delete_term', $delete_observer, 9 );
		}
		self::assertTrue( $existed_during_delete );
		self::assertNull( $this->repository->find_by_object( $replace_tt ) );
		self::assertSame( array(), $this->repository->find_group( $group ) );
	}

	public function test_term_lifecycle_order_language_change_and_rollback_are_post_commit(): void {
		list( $de_id, $de_tt )           = $this->create_term();
		list( $old_en_id, $old_en_tt )   = $this->create_term();
		list( $replace_id, $replace_tt ) = $this->create_term();
		$hooks                           = array( 'pwmlang_translation_linked', 'pwmlang_translation_unlinked', 'pwmlang_language_changed' );

		$this->with_committed_cleanup(
			array( $de_id, $old_en_id, $replace_id ),
			function () use ( $de_id, $de_tt, $old_en_id, $old_en_tt, $replace_id, $replace_tt, $hooks ): void {
				$commit_events = fn( array $expected ) => $this->assert_actions( $expected, $hooks, fn() => $this->commit_and_flush() );
				$group         = $this->translations->attach( $de_tt, $de_id, 'category', 'de' )->group_id();
				$this->translations->attach( $old_en_tt, $old_en_id, 'category', 'en', $de_tt );
				$old_group = $this->translations->attach( $replace_tt, $replace_id, 'category', 'fr' )->group_id();
				$commit_events(
					array(
						self::event( 'pwmlang_translation_linked', 'term', $group, $de_id, 'de', 'category' ),
						self::event( 'pwmlang_translation_linked', 'term', $group, $old_en_id, 'en', 'category' ),
						self::event( 'pwmlang_translation_linked', 'term', $old_group, $replace_id, 'fr', 'category' ),
					)
				);

				$this->translations->replace( $de_tt, $replace_tt, $replace_id, 'category', 'en', true );
				$commit_events(
					array(
						self::event( 'pwmlang_translation_unlinked', 'term', $group, $old_en_id, 'en', 'category' ),
						self::event( 'pwmlang_translation_unlinked', 'term', $old_group, $replace_id, 'fr', 'category' ),
						self::event( 'pwmlang_translation_linked', 'term', $group, $replace_id, 'en', 'category' ),
					)
				);

				$this->assert_actions( array(), $hooks, fn() => $this->in_tx( fn() => $this->translations->change_language( $de_tt, 'fr' ) ) );
				$this->assert_actions( array( self::event( 'pwmlang_language_changed', 'term', $de_id, 'de', 'fr', 'category' ) ), $hooks, fn() => $this->in_tx( fn() => $this->translations->change_language( $de_tt, 'fr' ), true ) );
				$this->assert_actions( array( self::event( 'pwmlang_translation_unlinked', 'term', $group, $de_id, 'fr', 'category' ) ), $hooks, fn() => $this->in_tx( fn() => $this->translations->unlink( $de_tt ), true ) );
			}
		);
	}

	public function test_outer_rollback_cannot_leave_transaction_visible_term_maps_cached(): void {
		list( $de_id, $de_tt )             = $this->create_term();
		list( $en_id, $en_tt )             = $this->create_term();
		list( $replace_id, $replace_tt )   = $this->create_term();
		list( $attached_id, $attached_tt ) = $this->create_term();

		$this->with_committed_cleanup(
			array( $de_id, $en_id, $replace_id, $attached_id ),
			function () use ( $de_id, $de_tt, $en_id, $en_tt, $replace_id, $replace_tt, $attached_id, $attached_tt ): void {
				$this->translations->attach( $de_tt, $de_id, 'category', 'de' );
				$this->translations->attach( $en_tt, $en_id, 'category', 'en', $de_tt );
				$this->translations->attach( $replace_tt, $replace_id, 'category', 'fr' );
				$this->commit_and_flush();
				$pair  = array_combine( array( 'de', 'en' ), array( $de_tt, $en_tt ) );
				$cases = array(
					array( static fn( Term_Translations $s ) => $s->attach( $attached_tt, $attached_id, 'category', 'fr', $de_tt ), $de_tt, $pair ),
					array( static fn( Term_Translations $s ) => $s->replace( $de_tt, $replace_tt, $replace_id, 'category', 'en', true ), $replace_tt, array( 'fr' => $replace_tt ) ),
					array( static fn( Term_Translations $s ) => $s->unlink( $en_tt ), $de_tt, $pair ),
					array( static fn( Term_Translations $s ) => $s->change_language( $en_tt, 'fr' ), $en_tt, $pair ),
				);
				foreach ( $cases as list( $mutation, $probe_tt, $expected ) ) {
					$service = $this->fresh_service();
					$this->in_tx( static fn() => $mutation( $service ) );
					self::assertSame( $expected, $service->get_map( $probe_tt )->translations() );
				}
			}
		);
	}

	public function test_term_group_creation_retries_uuid_collision_through_service(): void {
		global $wpdb;
		$first_uuid               = '90000000-0000-4000-8000-000000000001';
		$second_uuid              = '90000000-0000-4000-8000-000000000002';
		list( $first_id, $first ) = $this->create_term();
		list( $sec_id, $second )  = $this->create_term();
		$candidates               = array( $first_uuid, $second_uuid );
		( Explicit_Dependency_Test_Factory::terms( $wpdb, static fn(): string => $first_uuid ) )->insert_member( $first, $first_id, 'category', 'de' );
		$next_uuid = static function () use ( &$candidates ): string {
			return (string) array_shift( $candidates );
		};
		$service   = $this->fresh_service( Explicit_Dependency_Test_Factory::terms( $wpdb, $next_uuid ) );
		self::assertSame( $second_uuid, $service->attach( $second, $sec_id, 'category', 'en' )->group_id() );
	}

	public function test_permanent_delete_repairs_an_orphan_membership_with_a_null_core_language(): void {
		list( $term_id, $tt_id ) = $this->create_term();
		$this->insert_raw_row( '80000000-0000-4000-8000-000000000002', $term_id, $tt_id, 'de' );
		self::assertNull( get_term( $term_id, 'category' )->language );
		wp_delete_term( $term_id, 'category' );
		self::assertNull( $this->repository->find_by_object( $tt_id ) );
	}

	public function test_empty_term_translation_map_is_negatively_cached_and_invalidated_across_peers_and_flush(): void {
		global $wpdb;
		list( $unlinked_id, $unlinked_tt ) = $this->create_term();
		list( $first_id, $first_tt )       = $this->create_term();
		list( $second_id, $second_tt )     = $this->create_term();

		list( $first_map, $first_queries ) = $this->count_table_queries( fn(): array => $this->translations->get_map( $unlinked_tt )->translations() );
		self::assertSame( array(), $first_map );
		self::assertCount( 1, $first_queries );

		list( $cached_maps, $cached_queries ) = $this->count_table_queries( fn(): array => array( $this->translations->get_map( $unlinked_tt )->translations(), $this->translations->get_map( $unlinked_tt )->translations() ) );
		self::assertSame( array( array(), array() ), $cached_maps );
		self::assertCount( 0, $cached_queries );
		$this->translations->attach( $unlinked_tt, $unlinked_id, 'category', 'de' );
		self::assertSame( array( 'de' => $unlinked_tt ), $this->translations->get_map( $unlinked_tt )->translations() );

		$peer = $this->fresh_service( Explicit_Dependency_Test_Factory::terms( $wpdb ) );
		self::assertSame( array(), $peer->get_map( $first_tt )->translations() );
		$this->translations->attach( $first_tt, $first_id, 'category', 'de' );
		self::assertSame( array( 'de' => $first_tt ), $peer->get_map( $first_tt )->translations() );

		self::assertSame( array(), $peer->get_map( $second_tt )->translations() );
		$this->insert_raw_row( '80000000-0000-4000-8000-000000000098', $second_id, $second_tt, 'en' );
		wp_cache_flush_group( 'pwmlang_database' );
		self::assertSame( array( 'en' => $second_tt ), $peer->get_map( $second_tt )->translations() );
	}

	private function create_term( string $taxonomy = 'category' ): array {
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
		self::assertInstanceOf( WP_Term::class, $term );
		return array( $term->term_id, $this->term_taxonomy_id( $term->term_id, $taxonomy ) );
	}

	private function fresh_service( ?Term_Translation_Repository $repository = null ): Term_Translations {
		global $wpdb;
		return Translation_Service_Test_Factory::terms( $repository ?? $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
	}

	private function commit_and_flush(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
	}

	private function in_tx( callable $callback, bool $commit = false ): void {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$callback();
		if ( $commit ) {
			$this->commit_and_flush();
			return;
		}
		$wpdb->query( 'ROLLBACK' );
		After_Commit_Publications::discard_deferred( $wpdb );
	}

	private function with_committed_cleanup( array $term_ids, callable $callback, string $taxonomy = 'category' ): void {
		global $wpdb;
		try {
			$callback();
		} finally {
			array_map( static fn( int $id ) => wp_delete_term( $id, $taxonomy ), $term_ids );
			$this->commit_and_flush();
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function count_table_queries( callable $callback ): array {
		global $wpdb;
		$table    = $wpdb->prefix . 'pwmlang_term_translations';
		$measured = $this->count_queries( $callback );
		return array( $measured['result'], array_values( array_filter( $measured['queries'], static fn( string $q ): bool => str_contains( $q, $table ) ) ) );
	}

	private function insert_raw_row( string $group_id, int $term_id, int $term_taxonomy_id, string $language, string $taxonomy = 'category' ): void {
		global $wpdb;
		$created_at = current_time( 'mysql', true );
		$wpdb->insert( $wpdb->prefix . 'pwmlang_term_translations', compact( 'group_id', 'term_taxonomy_id', 'term_id', 'taxonomy', 'language', 'created_at' ), array( '%s', '%d', '%d', '%s', '%s', '%s' ) );
	}

	private function assert_actions( array $expected, array $hooks, callable $callback, string $message = '' ): void {
		self::assertSame( $expected, $this->record_actions( $hooks, $callback ), $message );
	}

	private static function event( string $hook, mixed ...$args ): array {
		return compact( 'hook', 'args' );
	}

	private static function assert_conflict( callable $operation, ?bool $requires_confirmation = null ): void {
		try {
			$operation();
			self::fail( 'Expected Translation_Conflict.' );
		} catch ( Translation_Conflict $error ) {
			self::assertNotSame( '', $error->getMessage() );
			if ( null !== $requires_confirmation ) {
				self::assertSame( $requires_confirmation, $error->requires_confirmation() );
			}
		}
	}
}
