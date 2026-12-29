<?php
/**
 * Post translation service integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Operation_Failed;

/** Verifies post translation-group behavior through the domain service. */
final class Post_Translations_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private Post_Translation_Repository $repository;
	private Post_Translations $translations;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$this->seed_languages( array( 'de', 'en', 'fr', 'it' ), 'de' );
		$this->languages    = Test_Service_Factory::languages();
		$this->repository   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->translations = $this->fresh_service();
		$this->translations->register_hooks();
	}

	public function tear_down(): void {
		remove_action( 'deleted_post', array( $this->translations, 'delete_post' ) );
		parent::tear_down();
	}

	public function test_any_member_lookup_reuses_one_prefetched_group_without_n_plus_one_queries(): void {
		list( $de, $en, $fr ) = self::factory()->post->create_many( 3 );
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );
		$this->translations->attach( $fr, 'fr', $en );
		$fresh                            = $this->fresh_service();
		list( $maps, $queries )           = $this->count_table_queries( static fn(): array => array( $fresh->get_map( $fr ), $fresh->get_map( $de ), $fresh->get_map( $en ) ) );
		list( $fr_map, $de_map, $en_map ) = $maps;

		self::assertSame( array_combine( array( 'de', 'en', 'fr' ), array( $de, $en, $fr ) ), $fr_map->translations() );
		self::assertSame( array( $fr_map, $fr_map ), array( $de_map, $en_map ) );
		self::assertSame( $en, $fresh->get_translation( $de, 'en' ) );
		self::assertCount( 2, $queries, 'One membership lookup and one prefetched group query are sufficient.' );
		self::assertCount( 1, array_filter( $queries, static fn( string $q ): bool => str_contains( $q, 'ORDER BY language' ) ) );
	}

	public function test_unlink_relink_and_confirmed_occupied_replacement_do_not_delete_content(): void {
		list( $de, $old_en, $replacement ) = self::factory()->post->create_many( 3 );
		$group                             = $this->translations->attach( $de, 'de' )->group_id();
		$this->translations->attach( $old_en, 'en', $de );
		$old_group = $this->translations->attach( $replacement, 'fr' )->group_id();

		self::assert_conflict( fn() => $this->translations->replace( $de, $replacement, 'en' ), true );
		$map = $this->translations->replace( $de, $replacement, 'en', true );
		self::assertSame( $group, $map->group_id() );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $de, $replacement ) ), $map->translations() );
		self::assertNull( $this->repository->find_by_object( $old_en ) );
		self::assertSame( array(), $this->repository->find_group( $old_group ) );
		self::assertNotNull( get_post( $old_en ) );

		self::assertSame( array( 'en' => $replacement ), $this->translations->unlink( $de )->translations() );
		self::assertNotSame( $group, $this->translations->attach( $de, 'de' )->group_id() );
		self::assertSame( $group, $this->translations->get_map( $replacement )->group_id() );
	}

	public function test_coordinated_replace_merges_compatible_singleton_groups(): void {
		list( $english, $german ) = self::factory()->post->create_many( 2, array( 'post_type' => 'post' ) );
		$english_group            = $this->translations->attach( $english, 'en' )->group_id();
		$german_group             = $this->translations->attach( $german, 'de' )->group_id();
		$prepared                 = false;

		$this->without_test_transaction(
			function () use ( $english, $german, $english_group, $german_group, &$prepared ): void {
				$prepare = static function () use ( &$prepared ): bool {
					$prepared = true;
					return true;
				};
				$map     = $this->translations->coordinated_replace( $english, $german, 'de', true, static fn(): bool => true, $prepare );
				self::assertTrue( $prepared );
				self::assertSame( $english_group, $map->group_id() );
				self::assertSame( array_combine( array( 'de', 'en' ), array( $german, $english ) ), $map->translations() );
				self::assertSame( array(), $this->repository->find_group( (string) $german_group ) );
				self::assertNotNull( get_post( $english ) );
				self::assertNotNull( get_post( $german ) );
			},
			static fn() => array_map( static fn( int $id ) => wp_delete_post( $id, true ), array( $german, $english ) )
		);
	}

	public function test_authoritative_type_lock_rejects_a_concurrent_cross_type_target_and_rolls_back_group_mutation(): void {
		global $wpdb;
		list( $source, $target ) = self::factory()->post->create_many( 2, array( 'post_type' => 'post' ) );
		$this->translations->attach( $source, 'de' );
		$this->set_post_language( $target, 'en' );

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->prefix );
		$checkpoint = static function () use ( $other, $target ): void {
			self::assertSame( 1, $other->update( $other->posts, array( 'post_type' => 'page' ), array( 'ID' => $target ) ), $other->last_error );
		};
		$service    = $this->fresh_service( Explicit_Dependency_Test_Factory::posts( $wpdb ), $checkpoint );

		$this->without_test_transaction(
			static function () use ( $service, $other, $source, $target ): void {
				try {
					$service->replace( $source, $target, 'en' );
					self::fail( 'The cross-post-type target should be rejected.' );
				} catch ( Translation_Operation_Failed $error ) {
					self::assertSame( 'pwmlang_invalid_assignment', $error->error->get_error_code() );
				}
				self::assertSame( 'page', $other->get_var( $other->prepare( 'SELECT post_type FROM %i WHERE ID = %d', $other->posts, $target ) ) );
				self::assertNull( ( Explicit_Dependency_Test_Factory::posts( $other ) )->find_by_object( $target ) );
				self::assertSame( array( 'de' => $source ), $service->get_map( $source )->translations() );
			},
			static fn() => array_map( static fn( int $id ) => wp_delete_post( $id, true ), array( $target, $source ) )
		);
	}

	public function test_conflicting_language_and_membership_mutations_are_rejected(): void {
		list( $de, $en, $other, $post, $alias_post ) = self::factory()->post->create_many( 5 );
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );
		$before = $this->translations->get_map( $de );
		self::assert_conflict( fn() => $this->translations->change_language( $en, 'de' ) );
		self::assertSame( $before, $this->translations->get_map( $de ) );
		self::assertSame( 'en', $this->repository->find_by_object( $en )['language'] );

		$this->translations->attach( $other, 'en' );
		self::assert_conflict( fn() => $this->translations->attach( $other, 'fr', $de ) );

		$this->languages->commands->activate( 'it', false );
		foreach ( array( 'it', 'nl' ) as $code ) {
			self::assert_conflict( fn() => $this->translations->attach( $post, $code ) );
		}
		$this->languages->mutations->plan_code_change( 'fr', 'ch' );
		$this->translations->attach( $post, 'fr' );
		self::assert_conflict( fn() => $this->translations->attach( $alias_post, 'ch' ) );
	}

	public function test_link_unlink_and_confirmed_replace_lifecycle_actions_publish_after_commit_in_order(): void {
		list( $post_id, $de, $old_en, $replacement ) = self::factory()->post->create_many( 4 );
		$hooks                                       = array( 'pwmlang_translation_linked', 'pwmlang_translation_unlinked' );

		$this->with_committed_cleanup(
			array( $post_id, $de, $old_en, $replacement ),
			function () use ( $post_id, $de, $old_en, $replacement, $hooks ): void {
				$group_id = null;
				$attach   = function () use ( $post_id, &$group_id ): void {
					$group_id = $this->translations->attach( $post_id, 'de' )->group_id();
				};
				$this->assert_actions( array(), $hooks, $attach, 'No lifecycle action may escape an uncommitted transaction.' );
				self::assertNotNull( $group_id );
				self::assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $group_id );
				$this->assert_actions( array( self::event( 'pwmlang_translation_linked', 'post', $group_id, $post_id, 'de', '' ) ), $hooks, fn() => $this->commit_and_flush() );
				$this->assert_actions( array(), $hooks, fn() => $this->translations->unlink( $post_id ), 'Unlink publication must also wait for its owning transaction.' );
				$this->assert_actions( array( self::event( 'pwmlang_translation_unlinked', 'post', $group_id, $post_id, 'de', '' ) ), $hooks, fn() => $this->commit_and_flush() );

				$group     = $this->translations->attach( $de, 'de' )->group_id();
				$old_group = $this->translations->attach( $replacement, 'fr' )->group_id();
				$this->translations->attach( $old_en, 'en', $de );
				$this->commit_and_flush();
				$this->assert_actions( array(), $hooks, fn() => $this->translations->replace( $de, $replacement, 'en', true ) );
				$this->assert_actions(
					array(
						self::event( 'pwmlang_translation_unlinked', 'post', $group, $old_en, 'en', '' ),
						self::event( 'pwmlang_translation_unlinked', 'post', $old_group, $replacement, 'fr', '' ),
						self::event( 'pwmlang_translation_linked', 'post', $group, $replacement, 'en', '' ),
					),
					$hooks,
					fn() => $this->commit_and_flush()
				);
			}
		);
	}

	public function test_request_shutdown_discards_semantic_actions_when_outer_transaction_outcome_is_unknown(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		try {
			$check = function () use ( $post_id, $wpdb ): void {
				$this->translations->attach( $post_id, 'de' );
				self::assertTrue( ( new Transaction( $wpdb ) )->is_active() );
				After_Commit_Publications::finish_request();
				$wpdb->query( 'ROLLBACK' );
			};
			$this->assert_actions( array(), array( 'pwmlang_translation_linked' ), $check );
		} finally {
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_language_changed_is_post_commit_and_skips_rollback_noop_and_failure(): void {
		list( $unassigned, $de, $en ) = self::factory()->post->create_many( 3 );
		$hooks                        = array( 'pwmlang_language_changed' );

		$this->with_committed_cleanup(
			array( $unassigned, $de, $en ),
			function () use ( $unassigned, $de, $en, $hooks ): void {
				$this->assert_actions( array(), $hooks, fn() => $this->translations->change_language( $unassigned, 'fr' ) );
				$this->assert_actions( array( self::event( 'pwmlang_language_changed', 'post', $unassigned, '', 'fr', '' ) ), $hooks, fn() => $this->commit_and_flush() );
				$this->assert_actions( array(), $hooks, fn() => $this->in_tx( fn() => $this->translations->change_language( $unassigned, 'it' ) ) );
				$this->assert_actions( array(), $hooks, fn() => $this->in_tx( fn() => $this->translations->change_language( $unassigned, 'fr' ), true ) );
				$failing_change = function () use ( $de, $en ): void {
					$this->translations->attach( $de, 'de' );
					$this->translations->attach( $en, 'en', $de );
					self::assert_conflict( fn() => $this->translations->change_language( $en, 'de' ) );
				};
				$this->assert_actions( array(), $hooks, fn() => $this->in_tx( $failing_change ) );
			}
		);
	}

	public function test_outer_rollback_cannot_leave_transaction_visible_post_maps_cached(): void {
		list( $de, $en, $replacement, $attached ) = self::factory()->post->create_many( 4 );
		$this->with_committed_cleanup(
			array( $de, $en, $replacement, $attached ),
			function () use ( $de, $en, $replacement, $attached ): void {
				$this->translations->attach( $de, 'de' );
				$this->translations->attach( $en, 'en', $de );
				$this->translations->attach( $replacement, 'fr' );
				$this->commit_and_flush();
				$pair  = array_combine( array( 'de', 'en' ), array( $de, $en ) );
				$cases = array(
					array( static fn( Post_Translations $s ) => $s->attach( $attached, 'it', $de ), $de, $pair ),
					array( static fn( Post_Translations $s ) => $s->replace( $de, $replacement, 'en', true ), $replacement, array( 'fr' => $replacement ) ),
					array( static fn( Post_Translations $s ) => $s->unlink( $en ), $de, $pair ),
					array( static fn( Post_Translations $s ) => $s->change_language( $en, 'it' ), $en, $pair ),
				);
				foreach ( $cases as list( $mutation, $probe_id, $expected ) ) {
					$service = $this->fresh_service();
					$this->in_tx( static fn() => $mutation( $service ) );
					self::assertSame( $expected, $service->get_map( $probe_id )->translations() );
				}
			}
		);
	}

	public function test_permanent_delete_cleans_only_deleted_membership_and_repairs_orphans(): void {
		list( $de, $en, $orphan ) = self::factory()->post->create_many( 3 );
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );

		wp_delete_post( $de, true );
		self::assertNull( $this->repository->find_by_object( $de ) );
		self::assertSame( array( 'en' => $en ), $this->translations->get_map( $en )->translations() );
		wp_delete_post( $en, true );
		self::assertTrue( $this->translations->get_map( $en )->is_empty() );

		$this->insert_raw_row( '80000000-0000-4000-8000-000000000001', $orphan, 'de' );
		self::assertNull( get_post( $orphan )->language );
		wp_delete_post( $orphan, true );
		self::assertNull( $this->repository->find_by_object( $orphan ) );
	}

	public function test_ungrouped_delete_precheck_preserves_caller_owned_autocommit_mode(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 0' );
		After_Commit_Publications::discard_deferred( $wpdb );
		After_Commit_Publications::defer_after_transaction( $wpdb, 'delete-precheck-ownership' );
		try {
			$tx = new Transaction( $wpdb );
			self::assertSame(
				$tx->supports_in_transaction_variable() ? false : 0,
				$tx->supports_in_transaction_variable() ? $tx->is_active() : (int) $wpdb->get_var( 'SELECT @@session.autocommit' )
			);
			$this->translations->delete_post( PHP_INT_MAX );
			self::assertTrue( $tx->is_active() );
			self::assertSame( 1, After_Commit_Publications::pending_deferred( $wpdb ) );
		} finally {
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_cleanup_runs_only_after_successful_post_and_attachment_deletion(): void {
		$post                    = self::factory()->post->create();
		$attachment              = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$observed_before_cleanup = array();
		$this->translations->attach( $post, 'de' );
		$this->translations->attach( $attachment, 'en' );

		$observer = function ( int $post_id ) use ( &$observed_before_cleanup ): void {
			$observed_before_cleanup[ $post_id ] = null !== $this->repository->find_by_object( $post_id );
		};
		add_action( 'deleted_post', $observer, 9, 1 );
		try {
			$blocked_delete = function () use ( $post ): void {
				self::assertFalse( wp_delete_post( $post, true ) );
				self::assertNotNull( $this->repository->find_by_object( $post ) );
			};
			$this->with_filter( 'pre_delete_post', static fn( mixed $d, WP_Post $c ): mixed => $post === $c->ID ? false : $d, $blocked_delete, 10, 2 );
			wp_delete_post( $post, true );
			wp_delete_attachment( $attachment, true );
		} finally {
			remove_action( 'deleted_post', $observer, 9 );
		}

		self::assertSame( array_combine( array( $post, $attachment ), array( true, true ) ), $observed_before_cleanup );
		self::assertNull( $this->repository->find_by_object( $post ) );
		self::assertNull( $this->repository->find_by_object( $attachment ) );
	}

	public function test_empty_translation_map_is_negatively_cached_and_invalidated_across_peers_and_flush(): void {
		global $wpdb;
		list( $unlinked_id, $first_id, $second_id ) = self::factory()->post->create_many( 3 );
		list( $first_map, $first_queries )          = $this->count_table_queries( fn(): array => $this->translations->get_map( $unlinked_id )->translations() );
		self::assertSame( array(), $first_map );
		self::assertCount( 1, $first_queries );

		list( $cached_maps, $cached_queries ) = $this->count_table_queries( fn(): array => array( $this->translations->get_map( $unlinked_id )->translations(), $this->translations->get_map( $unlinked_id )->translations() ) );
		self::assertSame( array( array(), array() ), $cached_maps );
		self::assertCount( 0, $cached_queries );
		$this->translations->attach( $unlinked_id, 'de' );
		self::assertSame( array( 'de' => $unlinked_id ), $this->translations->get_map( $unlinked_id )->translations() );

		$peer = $this->fresh_service( Explicit_Dependency_Test_Factory::posts( $wpdb ) );
		self::assertSame( array(), $peer->get_map( $first_id )->translations() );
		$this->translations->attach( $first_id, 'de' );
		self::assertSame( array( 'de' => $first_id ), $peer->get_map( $first_id )->translations() );

		self::assertSame( array(), $peer->get_map( $second_id )->translations() );
		$this->insert_raw_row( '80000000-0000-4000-8000-000000000099', $second_id, 'en' );
		wp_cache_flush_group( 'pwmlang_database' );
		self::assertSame( array( 'en' => $second_id ), $peer->get_map( $second_id )->translations() );
	}

	private function fresh_service( ?Post_Translation_Repository $repository = null, ?callable $checkpoint = null ): Post_Translations {
		global $wpdb;
		return Translation_Service_Test_Factory::posts( $repository ?? $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb, $checkpoint );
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

	private function with_committed_cleanup( array $post_ids, callable $callback ): void {
		global $wpdb;
		try {
			$callback();
		} finally {
			array_map( static fn( int $id ) => wp_delete_post( $id, true ), $post_ids );
			$this->commit_and_flush();
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function count_table_queries( callable $callback ): array {
		global $wpdb;
		$table    = $wpdb->prefix . 'pwmlang_post_translations';
		$measured = $this->count_queries( $callback );
		return array( $measured['result'], array_values( array_filter( $measured['queries'], static fn( string $q ): bool => str_contains( $q, $table ) ) ) );
	}

	private function insert_raw_row( string $group_id, int $post_id, string $language ): void {
		global $wpdb;
		$created_at = current_time( 'mysql', true );
		$wpdb->insert( $wpdb->prefix . 'pwmlang_post_translations', compact( 'group_id', 'post_id', 'language', 'created_at' ), array( '%s', '%d', '%s', '%s' ) );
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
