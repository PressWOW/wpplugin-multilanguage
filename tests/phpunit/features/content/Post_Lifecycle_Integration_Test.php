<?php
/**
 * Post language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Post_Language_Change_Result;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Map;

final class Post_Lifecycle_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $types;
	private Post_Translation_Repository $repository;
	private Post_Translations $translations;
	private Post_Language_Lifecycle $lifecycle;
	private Pending_Remapping_Migrator $pending;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		Job_Store::clear_locks( $wpdb );
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de', array( 'post' => Content_Mode::LINKED ), array( 'category' => Content_Mode::LINKED ) );
		$this->languages    = Test_Service_Factory::languages();
		$this->types        = Test_Service_Factory::modes();
		$this->repository   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->translations = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->lifecycle    = new Post_Language_Lifecycle( $this->types, $this->languages->catalog, $this->languages->availability, $wpdb, new Language_Mutation_Barrier( $wpdb ) );
		$this->pending      = new Pending_Remapping_Migrator( $wpdb );
		$this->lifecycle->register_hooks();
		$this->translations->register_hooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_action( 'wp_after_insert_post', array( $this->lifecycle, 'assign_after_insert' ), 10 );
		remove_action( 'deleted_post', array( $this->translations, 'delete_post' ), 10 );
		parent::tear_down();
	}

	public function test_scoped_insert_and_update_persist_the_requested_direct_language(): void {
		global $wpdb;
		$insert_args = array(
			'post_type'   => 'post',
			'post_status' => 'draft',
			'post_title'  => 'English',
		);
		$post_id     = $this->lifecycle->with_language( 'en', static fn(): int|WP_Error => wp_insert_post( $insert_args, true ) );
		self::assertIsInt( $post_id );
		self::assertSame( array( 'en', '' ), array( $this->post_language( $post_id ), get_post( $post_id )->post_content_filtered ) );
		$wpdb->update( $wpdb->posts, array( 'post_content_filtered' => 'preserved-filtered-content' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
		$update_args = array(
			'ID'         => $post_id,
			'post_title' => 'Français',
		);
		$result      = $this->lifecycle->with_language( 'fr', static fn(): int|WP_Error => wp_update_post( $update_args, true ) );
		self::assertSame( array( $post_id, 'fr', 'preserved-filtered-content', 'de' ), array( $result, $this->post_language( $post_id ), get_post( $post_id )->post_content_filtered, $this->post_language( self::factory()->post->create() ) ) );
	}

	public function test_scoped_language_is_visible_to_save_hooks_without_leaking_to_nested_saves(): void {
		$observed = array();
		$nested   = 0;
		$nesting  = false;
		$lower    = function ( array $data ) use ( &$observed, &$nested, &$nesting ): array {
			if ( 'Scoped outer' === $data['post_title'] && ! $nesting ) {
				$observed['lower_field'] = $data['post_content_filtered'];
				$nesting                 = true;
				$nested                  = $this->create_post_in_language( 'fr', 'Nested explicit', 'nested-original' );
				$nesting                 = false;
			}
			return $data;
		};
		$latest   = static function ( array $data ) use ( &$observed ): array {
			if ( 'Scoped outer' === $data['post_title'] ) {
				$observed['latest_field'] = $data['post_content_filtered'];
			}
			return $data;
		};
		$save     = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( 'Scoped outer' === $post->post_title ) {
				$observed['save']       = $this->post_language( $post_id );
				$observed['save_field'] = $post->post_content_filtered;
			}
		};
		$after    = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( 'Scoped outer' === $post->post_title ) {
				$observed['after'] = $this->post_language( $post_id );
			}
		};
		$outer    = $this->with_hooks( array( array( 'wp_insert_post_data', $lower, 20, 1 ), array( 'wp_insert_post_data', $latest, PHP_INT_MAX, 1 ), array( 'save_post', $save, 20, 2 ), array( 'wp_after_insert_post', $after, 20, 2 ) ), fn(): int => $this->create_post_in_language( 'en', 'Scoped outer', 'outer-original' ) );
		self::assertSame( array( 'outer-original', 'outer-original', 'en', 'outer-original', 'en', 'en', 'fr', 'outer-original', 'nested-original' ), array( $observed['lower_field'] ?? null, $observed['latest_field'] ?? null, $observed['save'] ?? null, $observed['save_field'] ?? null, $observed['after'] ?? null, $this->post_language( $outer ), $this->post_language( $nested ), get_post( $outer )->post_content_filtered, get_post( $nested )->post_content_filtered ) );
	}

	public function test_failed_post_data_frame_does_not_poison_the_next_nested_scoped_save(): void {
		try {
			$this->with_filter( 'wp_insert_post_data', static fn( array $data ): array => 'Fail before transition' === $data['post_title'] ? throw new RuntimeException( 'synthetic failure after the completed data frame' ) : $data, static fn() => wp_insert_post( array( 'post_title' => 'Fail before transition' ) ), PHP_INT_MAX, 1 );
			self::fail( 'The synthetic post-data failure should interrupt the insert.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'synthetic failure after the completed data frame', $error->getMessage() );
		}
		$observed = array();
		$nesting  = false;
		$lower    = function ( array $data ) use ( &$nesting ): array {
			if ( 'Outer after failure' === $data['post_title'] && ! $nesting ) {
				$nesting = true;
				$this->create_post_in_language( 'fr', 'Nested after failure' );
				$nesting = false;
			}
			return $data;
		};
		$save     = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( in_array( $post->post_title, array( 'Outer after failure', 'Nested after failure' ), true ) ) {
				$observed[ $post->post_title ] = $this->post_language( $post_id );
			}
		};
		$this->with_hooks( array( array( 'wp_insert_post_data', $lower, 20, 1 ), array( 'save_post', $save, 20, 2 ) ), fn(): int => $this->create_post_in_language( 'en', 'Outer after failure' ) );
		self::assertSame( array( 'fr', 'en' ), array( $observed['Nested after failure'] ?? null, $observed['Outer after failure'] ?? null ) );
	}

	public function test_revisions_and_autosaves_inherit_language_but_never_membership(): void {
		$post_id     = $this->attached_post();
		$revision_id = wp_save_post_revision( $post_id );
		self::assertIsInt( $revision_id );
		$autosave_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $post_id,
				'post_name'   => $post_id . '-autosave-v1',
			)
		);
		foreach ( array( $revision_id, $autosave_id ) as $derived_id ) {
			self::assertSame( array( 'en', null ), array( $this->post_language( $derived_id ), $this->repository->find_by_object( $derived_id ) ) );
		}
	}

	public function test_language_changer_checks_capability_and_invokes_remapping_seams(): void {
		global $wpdb;
		$post_id = $this->attached_post();
		$calls   = array();
		$changer = $this->changer(
			static function ( int $id, string $old_lang, string $new_lang ) use ( &$calls ): void {
				$calls[] = array( 'terms', $id, $old_lang, $new_lang );
			},
			static function ( int $id, string $old_lang, string $new_lang ) use ( &$calls ): void {
				$calls[] = array( 'comments', $id, $old_lang, $new_lang );
			}
		);
		$this->autocommit(
			array( $post_id ),
			function () use ( $wpdb, $changer, $post_id, &$calls ): void {
				$wpdb->query( 'START TRANSACTION' );
				$result = $changer->change( $post_id, 'fr' );
				self::assertInstanceOf( Post_Language_Change_Result::class, $result );
				self::assertInstanceOf( Translation_Map::class, $result->map() );
				self::assertSame( array( false, 'fr', array() ), array( $result->remapping_complete(), $this->post_language( $post_id ), $calls ) );
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( array( array( 'terms', $post_id, 'en', 'fr' ), array( 'comments', $post_id, 'en', 'fr' ) ), $calls );
				wp_set_current_user( 0 );
				$this->expect_change_error( static fn() => $changer->change( $post_id, 'de' ), 'pwmlang_forbidden', 'The application command must reject a user without edit access.' );
				self::assertSame( 'fr', $this->post_language( $post_id ) );
			}
		);
	}

	/**
	 * @dataProvider reference_remapping_cases
	 */
	public function test_language_change_remaps_clears_retains_and_retries_references( string $scenario ): void {
		$all_linked = array(
			'post'       => Content_Mode::LINKED,
			'page'       => Content_Mode::LINKED,
			'attachment' => Content_Mode::LINKED,
		);
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de', 'unlinked_attachment' === $scenario ? array( 'page' => Content_Mode::LINKED ) : $all_linked );
		$parents    = 'linked_targets' === $scenario ? $this->linked_post_pair( 'page' ) : array();
		$images     = 'linked_targets' === $scenario ? $this->linked_post_pair( 'attachment' ) : array();
		$parent_id  = 'linked_targets' === $scenario ? $parents[0] : ( 'missing_targets' === $scenario ? $this->attached_post( 'en', 'page' ) : null );
		$image      = 'linked_targets' === $scenario ? $images[0] : ( 'unlinked_attachment' === $scenario ? self::factory()->post->create( array( 'post_type' => 'attachment' ) ) : $this->attached_post( 'en', 'attachment' ) );
		$page       = $this->attached_post( 'en', 'page', $parent_id, $image );
		$attachment = 'linked_targets' === $scenario ? $this->attached_post( 'en', 'attachment', $parents[0] ) : null;
		$this->autocommit(
			array_values( array_filter( array_merge( array( $page, $attachment, $parent_id, $image ), $parents, $images ) ) ),
			function () use ( $scenario, $page, $attachment, $parents, $images, $image ): void {
				$changer = $this->changer();
				if ( 'linked_targets' === $scenario ) {
					$att_changer = $this->changer();
					$changer->change( $page, 'fr' );
					$att_changer->change( $attachment, 'fr' );
					self::assertSame( array( $parents[1], $images[1], $parents[1], false, false ), array( get_post( $page )->post_parent, (int) get_post_meta( $page, '_thumbnail_id', true ), get_post( $attachment )->post_parent, $this->remapper( $changer )->has_pending( $page ), $this->remapper( $att_changer )->has_pending( $attachment ) ) );
					return;
				}
				if ( 'failed_clear_retry' === $scenario ) {
					$this->with_filter( 'delete_post_metadata', static fn( mixed $check, int $object_id, string $meta_key ): mixed => $page === $object_id && '_thumbnail_id' === $meta_key ? false : $check, static fn() => $changer->change( $page, 'fr' ), 10, 3 );
					self::assertSame( array( $image, true, true, '' ), array( (int) get_post_meta( $page, '_thumbnail_id', true ), $this->remapper( $changer )->has_pending( $page ), $this->remapper( $changer )->retry( $page )->remapping_complete(), get_post_meta( $page, '_thumbnail_id', true ) ) );
					return;
				}
				$changer->change( $page, 'fr' );
				self::assertSame( 'missing_targets' === $scenario ? array( 0, '', false ) : array( 0, (string) $image, false ), array( get_post( $page )->post_parent, (string) get_post_meta( $page, '_thumbnail_id', true ), $this->remapper( $changer )->has_pending( $page ) ) );
			}
		);
	}

	/** @return array<string, array{string}> */
	public function reference_remapping_cases(): array {
		return array(
			'linked targets remapped'     => array( 'linked_targets' ),
			'missing targets cleared'     => array( 'missing_targets' ),
			'unlinked attachment kept'    => array( 'unlinked_attachment' ),
			'failed clear stays and runs' => array( 'failed_clear_retry' ),
		);
	}

	public function test_language_change_uses_locked_old_language_and_retries_failed_remapping_truthfully(): void {
		global $wpdb;
		$post_id           = $this->create_post_in_language( 'en' );
		$armed             = false;
		$advanced          = false;
		$table             = $wpdb->prefix . 'pwmlang_post_translations';
		list( , $service ) = $this->service_with_checkpoint(
			static function ( string $checkpoint ) use ( &$armed, &$advanced, $wpdb, $table, $post_id ): void {
				if ( $armed && ! $advanced && 'group_locked' === $checkpoint ) {
					$advanced = true;
					$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
					$wpdb->update( $table, array( 'language' => 'de' ), array( 'post_id' => $post_id ) );
					clean_post_cache( $post_id );
				}
			}
		);
		$service->attach( $post_id, 'en' );
		$armed    = true;
		$calls    = array();
		$attempts = 0;
		$changer  = $this->changer(
			static function ( int $id, string $old_lang, string $new_lang ) use ( &$calls, &$attempts ): void {
				$calls[] = array( $id, $old_lang, $new_lang );
				if ( 1 === ++$attempts ) {
					throw new RuntimeException( 'synthetic remapping interruption' );
				}
			},
			null,
			$service
		);
		$this->autocommit(
			array( $post_id ),
			function () use ( $wpdb, $changer, $post_id, &$calls ): void {
				$wpdb->query( 'START TRANSACTION' );
				$changed = $changer->change( $post_id, 'fr' );
				self::assertInstanceOf( Post_Language_Change_Result::class, $changed );
				self::assertSame( array( 'de', 'fr', false, 'fr', true, array() ), array( $changed->old_language(), $changed->new_language(), $changed->remapping_complete(), $this->post_language( $post_id ), $this->remapper( $changer )->has_pending( $post_id ), $calls ) );
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertTrue( $this->remapper( $changer )->has_pending( $post_id ) );
				$retried = $this->remapper( $changer )->retry( $post_id );
				self::assertInstanceOf( Post_Language_Change_Result::class, $retried );
				self::assertSame( array( true, false, array( array( $post_id, 'de', 'fr' ), array( $post_id, 'de', 'fr' ) ) ), array( $retried->remapping_complete(), $this->remapper( $changer )->has_pending( $post_id ), $calls ) );
			}
		);
	}

	public function test_remapping_runs_only_after_confirmed_outer_commit_and_is_discarded_on_rollback(): void {
		global $wpdb;
		$post_id = $this->attached_post();
		$remaps  = 0;
		$changer = $this->changer(
			static function () use ( &$remaps ): void {
				++$remaps;
			}
		);
		$this->autocommit(
			array( $post_id ),
			function () use ( $wpdb, $changer, $post_id, &$remaps ): void {
				$wpdb->query( 'START TRANSACTION' );
				self::assertSame( array( false, 0, 'fr', true ), array( $changer->change( $post_id, 'fr' )->remapping_complete(), $remaps, $this->post_language( $post_id ), $this->remapper( $changer )->has_pending( $post_id ) ) );
				$wpdb->query( 'ROLLBACK' );
				After_Commit_Publications::discard_deferred( $wpdb );
				wp_cache_delete( $post_id, 'post_meta' );
				self::assertSame( array( 0, 'en', false ), array( $remaps, $this->post_language( $post_id ), $this->remapper( $changer )->has_pending( $post_id ) ) );
				$wpdb->query( 'START TRANSACTION' );
				self::assertSame( array( false, 0 ), array( $changer->change( $post_id, 'fr' )->remapping_complete(), $remaps ) );
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( array( 1, 'fr', false ), array( $remaps, $this->post_language( $post_id ), $this->remapper( $changer )->has_pending( $post_id ) ) );
			}
		);
	}

	public function test_throwing_language_observers_never_misreport_immediate_or_deferred_durability(): void {
		global $wpdb;
		$post_id = $this->attached_post();
		$changer = $this->changer();
		$this->autocommit(
			array( $post_id ),
			function () use ( $wpdb, $changer, $post_id ): void {
				$this->with_filter(
					'pwmlang_language_changed',
					static fn(): never => throw new RuntimeException( 'synthetic lifecycle observer failure' ),
					function () use ( $wpdb, $changer, $post_id ): void {
						self::assertSame( array( true, 'fr' ), array( $changer->change( $post_id, 'fr' )->remapping_complete(), $this->post_language( $post_id ) ) );
						$wpdb->query( 'START TRANSACTION' );
						$changer->change( $post_id, 'de' );
						$later = false;
						After_Commit_Publications::defer_semantic_after_commit(
							$wpdb,
							'after-throwing-language-listener',
							static function () use ( &$later ): void {
								$later = true;
							}
						);
						$wpdb->query( 'COMMIT' );
						After_Commit_Publications::flush_deferred( $wpdb );
						self::assertSame( array( true, 'de', false ), array( $later, $this->post_language( $post_id ), ( new Transaction( $wpdb ) )->is_active() ) );
					},
					10,
					4
				);
			}
		);
	}

	/**
	 * @dataProvider pending_remapping_cases
	 */
	public function test_pending_remapping_resume_and_store_faults( string $scenario ): void {
		global $wpdb;
		$post_id  = $this->attached_post();
		$attempts = 0;
		$store    = 'resume' === $scenario ? null : new Pending_Remapping_Migrator( $wpdb, 'create' === $scenario ? static fn(): never => throw new RuntimeException( 'synthetic pending-state persistence failure' ) : null, 'delete' === $scenario ? static fn(): bool => false : null );
		$terms    = static function (): void {};
		if ( 'resume' === $scenario ) {
			$terms = static function () use ( &$attempts ): void {
				if ( 1 === ++$attempts ) {
					throw new RuntimeException( 'synthetic first remapping interruption' );
				}
			};
		}
		$changer = $this->changer( $terms, null, null, $store );
		$this->autocommit(
			array( $post_id ),
			function () use ( $scenario, $changer, $post_id, &$attempts ): void {
				if ( 'create' === $scenario ) {
					$this->expect_change_error( static fn() => $changer->change( $post_id, 'fr' ), 'pwmlang_language_change_failed', 'Pending-state persistence failure must abort the language change.' );
					self::assertSame( array( 'en', 'en', false ), array( $this->post_language( $post_id ), $this->repository->find_by_object( $post_id )['language'] ?? null, $this->remapper( $changer )->has_pending( $post_id ) ) );
					return;
				}
				self::assertFalse( $changer->change( $post_id, 'fr' )->remapping_complete() );
				if ( 'resume' === $scenario ) {
					wp_cache_delete( $post_id, 'post_meta' );
					self::assertIsArray( get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true ) );
					$resumed = $changer->change( $post_id, 'fr' );
					self::assertSame( array( true, 'fr', 2, false ), array( $resumed->remapping_complete(), $resumed->new_language(), $attempts, $this->remapper( $changer )->has_pending( $post_id ) ) );
					return;
				}
				self::assertTrue( $this->remapper( $changer )->has_pending( $post_id ) );
				$retrier = $this->changer();
				self::assertSame( array( true, false ), array( $this->remapper( $retrier )->retry( $post_id )->remapping_complete(), $this->remapper( $retrier )->has_pending( $post_id ) ) );
			}
		);
	}

	/** @return array<string, array{string}> */
	public function pending_remapping_cases(): array {
		return array(
			'same target resumes existing operation' => array( 'resume' ),
			'create failure rolls back atomically'   => array( 'create' ),
			'delete failure remains retryable'       => array( 'delete' ),
		);
	}

	/**
	 * @dataProvider concurrent_worker_cases
	 */
	public function test_concurrent_changer_and_resume_workers_enforce_conflict_and_lease_boundaries( bool $retry_mode ): void {
		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );
		$post_id = $this->attached_post();
		$pending = $retry_mode ? $this->changer( static fn(): never => throw new RuntimeException( 'leave operation pending for concurrent resume' ) ) : null;
		$this->autocommit(
			array( $post_id ),
			function () use ( $retry_mode, $pending, $post_id ): void {
				if ( $retry_mode ) {
					self::assertFalse( $pending->change( $post_id, 'fr' )->remapping_complete() );
					list( , , $calls ) = $this->run_concurrent_changer_workers( $post_id, array( 'fr', '1' ), array( 'fr', '0' ), true );
					self::assertCount( 1, $calls, 'Only the lease owner may execute the pending remapper.' );
					wp_cache_delete( $post_id, 'post_meta' );
					self::assertFalse( $this->remapper( $pending )->has_pending( $post_id ) );
				} else {
					list( $first, $second ) = $this->run_concurrent_changer_workers( $post_id, array( 'fr', '1' ), array( 'de', '0' ) );
					self::assertSame( array( 'fr', false, 'pwmlang_language_conflict', 409 ), array( $first['new_language'] ?? null, $first['remapping_complete'] ?? true, $second['error_code'] ?? null, $second['status'] ?? null ) );
					wp_cache_delete( $post_id, 'post_meta' );
					$state = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
					self::assertIsArray( $state );
					self::assertSame( 'fr', $state['new_language'] ?? null );
				}
				self::assertSame( array( 'fr', 'fr' ), array( $this->post_language( $post_id ), $this->repository->find_by_object( $post_id )['language'] ?? null ) );
			}
		);
	}

	/** @return array<string, array{bool}> */
	public function concurrent_worker_cases(): array {
		return array(
			'conflicting intent rejected' => array( false ),
			'resume serialized by lease'  => array( true ),
		);
	}

	/**
	 * @dataProvider partial_repair_cases
	 */
	public function test_retry_repairs_nontransactional_partial_language_change( bool $grouped ): void {
		$post_id                = $this->create_post_in_language( 'en' );
		$armed                  = ! $grouped;
		$failed                 = false;
		list( $repo, $service ) = $this->service_with_checkpoint(
			static function ( string $checkpoint ) use ( &$armed, &$failed ): void {
				if ( $armed && ! $failed && 'membership_language_updated' === $checkpoint ) {
					$failed = true;
					throw new RuntimeException( 'synthetic crash before direct update' );
				}
			},
			static fn(): bool => false
		);
		if ( $grouped ) {
			$service->attach( $post_id, 'en' );
			$armed = true;
		}
		$remap_calls = 0;
		$changer     = $this->changer(
			static function () use ( &$remap_calls ): void {
				++$remap_calls;
			},
			null,
			$service
		);
		$this->autocommit(
			array( $post_id ),
			function () use ( $changer, $repo, $post_id, $grouped, &$remap_calls ): void {
				$this->expect_change_error( static fn() => $changer->change( $post_id, 'fr' ), null, 'The uncertain transaction must not report a completed change.' );
				self::assertSame( array( 'en', $grouped ? 'fr' : null, true, 0 ), array( $this->post_language( $post_id ), $repo->find_by_object( $post_id )['language'] ?? null, $this->remapper( $changer )->has_pending( $post_id ), $remap_calls ) );
				$repaired = $this->remapper( $changer )->retry( $post_id );
				self::assertInstanceOf( Post_Language_Change_Result::class, $repaired );
				self::assertSame( array( true, 'fr', $grouped ? 'fr' : null, false, 1 ), array( $repaired->remapping_complete(), $this->post_language( $post_id ), $repo->find_by_object( $post_id )['language'] ?? null, $this->remapper( $changer )->has_pending( $post_id ), $remap_calls ) );
			}
		);
	}

	/** @return array<string, array{bool}> */
	public function partial_repair_cases(): array {
		return array(
			'grouped post'   => array( true ),
			'ungrouped post' => array( false ),
		);
	}

	public function test_permanent_deletion_removes_only_deleted_membership_and_never_sibling_content(): void {
		$de = $this->attached_post( 'de' );
		$en = $this->attached_post( 'en', group_target: $de );
		self::assertNotNull( wp_delete_post( $en, true ) );
		self::assertNotNull( get_post( $de ) );
		self::assertNotNull( $this->repository->find_by_object( $de ) );
		self::assertSame( array( null, null, array( 'de' => $de ) ), array( get_post( $en ), $this->repository->find_by_object( $en ), $this->translations->get_map( $de )->translations() ) );
	}

	private function create_post_in_language( string $language, ?string $title = null, ?string $filtered = null ): int {
		$args = null !== $title ? array( 'post_title' => $title ) : array();
		if ( null !== $filtered ) {
			$args['post_content_filtered'] = $filtered;
		}
		return $this->lifecycle->with_language( $language, static fn(): int => self::factory()->post->create( $args ) );
	}

	private function attached_post( string $language = 'en', string $post_type = 'post', ?int $parent_id = null, ?int $thumbnail = null, ?int $group_target = null ): int {
		$post_id = 'post' === $post_type ? $this->create_post_in_language( $language ) : self::factory()->post->create( array( 'post_type' => $post_type ) );
		if ( 'post' !== $post_type ) {
			$this->set_post_language( $post_id, $language );
		}
		$this->translations->attach( $post_id, $language, $group_target );
		if ( null !== $parent_id ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_parent' => $parent_id,
				)
			);
		}
		if ( null !== $thumbnail ) {
			update_post_meta( $post_id, '_thumbnail_id', $thumbnail );
		}
		return $post_id;
	}

	private function post_language( int $post_id ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		return is_string( $value ) ? $value : null;
	}

	/** @return array{0: int, 1: int} */
	private function linked_post_pair( string $post_type ): array {
		$english = $this->attached_post( 'en', $post_type );
		return array( $english, $this->attached_post( 'fr', $post_type, group_target: $english ) );
	}

	/** @return array{0: Post_Translation_Repository, 1: Post_Translations} */
	private function service_with_checkpoint( callable $checkpoint, ?callable $transactional = null ): array {
		global $wpdb;
		$repo = Explicit_Dependency_Test_Factory::posts( $wpdb, null, $checkpoint, $transactional );
		return array( $repo, Translation_Service_Test_Factory::posts( $repo, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb ) );
	}

	private function changer( ?callable $terms = null, ?callable $comments = null, ?Post_Translations $service = null, ?Pending_Remapping_Migrator $pending = null ): object {
		global $wpdb;
		return Explicit_Dependency_Test_Factory::post_changer( $this->types, $service ?? $this->translations, $pending ?? $this->pending, $terms, $comments, null !== $pending ? $wpdb : null );
	}

	private function remapper( object $changer ): object {
		return Explicit_Dependency_Test_Factory::remapping_runner( $changer );
	}

	/** @param array<int, array{0: string, 1: callable, 2: int, 3: int}> $hooks Hooks to register around callback. */
	private function with_hooks( array $hooks, callable $callback ): mixed {
		foreach ( $hooks as $hook ) {
			add_filter( $hook[0], $hook[1], $hook[2], $hook[3] );
		}
		try {
			return $callback();
		} finally {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook[0], $hook[1], $hook[2] );
			}
		}
	}

	/** @param array<int, int> $post_ids Post IDs to remove after autocommit execution. */
	private function autocommit( array $post_ids, callable $callback ): void {
		$this->without_test_transaction(
			$callback,
			static function () use ( $post_ids ): void {
				foreach ( $post_ids as $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
		);
	}

	private function expect_change_error( callable $action, ?string $expected_code, string $message ): void {
		try {
			$action();
			self::fail( $message );
		} catch ( Throwable $error ) {
			$mapped = Post_Language_Change_Error_Mapper::map( $error );
		}
		self::assertWPError( $mapped );
		if ( null !== $expected_code ) {
			self::assertSame( $expected_code, $mapped->get_error_code() );
		}
	}

	/**
	 * @param array<int, string> $first_head  Target language and hold flag for worker 1.
	 * @param array<int, string> $second_head Target language and hold flag for worker 2.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<int, string>}
	 */
	private function run_concurrent_changer_workers( int $post_id, array $first_head, array $second_head, bool $retry_mode = false ): array {
		global $wpdb;
		$out    = array( array(), array(), array() );
		$script = dirname( __DIR__, 3 ) . '/helpers/concurrent-post-language-changer-worker.php';
		$this->with_temp_files(
			4,
			function ( string $ready_file, string $call_file, string $first_result, string $second_result ) use ( $wpdb, $script, $post_id, $first_head, $second_head, $retry_mode, &$out ): void {
				$base   = array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix, get_current_user_id(), $post_id );
				$suffix = $retry_mode ? array( 'retry', $call_file ) : array();
				$first  = $this->start_worker( $script, array_merge( $base, $first_head, array( $ready_file, $first_result ), $suffix ) );
				$second = null;
				try {
					$this->wait_for_file( $ready_file, 10.0 );
					$second = $this->start_worker( $script, array_merge( $base, $second_head, array( $ready_file, $second_result ), $suffix ) );
					foreach ( array( $first_result, $second_result ) as $result_file ) {
						$this->wait_for_file( $result_file, 10.0 );
					}
					$this->finish_worker( $first, 10.0 );
					$first = null;
					$this->finish_worker( $second, 10.0 );
					$second = null;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local worker JSON results.
					$outcomes = array_map( static fn( string $path ): array => json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ), array( $first_result, $second_result ) );
					foreach ( $outcomes as $outcome ) {
						self::assertArrayNotHasKey( 'exception', $outcome, wp_json_encode( $outcome ) );
					}
					$raw_calls = file_exists( $call_file ) ? file( $call_file, FILE_IGNORE_NEW_LINES ) : array();
					$out       = array( $outcomes[0], $outcomes[1], is_array( $raw_calls ) ? array_values( array_filter( $raw_calls ) ) : array() );
				} finally {
					foreach ( array( $first, $second ) as $worker ) {
						if ( is_array( $worker ) ) {
							$this->terminate_worker( $worker );
						}
					}
				}
			}
		);
		return $out;
	}
}
