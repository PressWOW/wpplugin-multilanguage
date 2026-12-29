<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;

final class Type_Backfill_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Job_Store $store;
	private Content_Mode_Registry $modes;
	private Test_Linked_Mode_Runtime $activator;
	private Job_Runner $runner;

	public function set_up(): void {
		parent::set_up();
		$this->languages = Test_Service_Factory::languages();
		$this->store     = Job_Store_Test_Factory::create();
		$this->modes     = Test_Service_Factory::modes();
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, $this->store, modes: $this->modes );
		$this->runner    = $this->new_type_runner();
	}

	public function test_backfill_uses_bounded_cursors_and_is_idempotent_across_interruption(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		$ids    = self::factory()->post->create_many( 7, array( 'post_type' => 'post' ) );
		$job_id = $this->activator->activate_post_type( 'post' );
		$first  = $this->with_filter( 'pwmlang_batch_size', static fn(): int => 3, fn(): Job => $this->runner->run( $job_id ) );
		self::assertSame( array( 'pending', 3, 3, true ), array( $first->status(), $first->processed(), (int) $this->db_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ), $this->activator->is_backfilling_post_type( 'post' ) ) );
		$reloaded = $this->new_type_runner( store: Job_Store_Test_Factory::create() );
		$this->run_to_terminal( $job_id, $reloaded );
		self::assertSame( array( 7, false, 'complete', array_fill( 0, 7, 'de' ) ), array( (int) $this->db_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ), $this->activator->is_backfilling_post_type( 'post' ), $reloaded->run( $job_id )->status(), array_map( fn( int $id ): ?string => $this->db_var( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $id ), $ids ) ) );
	}

	public function test_entering_linked_backfills_neutral_comments_from_nondefault_parents_in_resumable_batches(): void {
		global $wpdb;
		$this->seed_languages( array( 'de', 'en' ), default: 'de', post_type_modes: array( 'post' => Content_Mode::INTEGRATED ) );
		$default_post = self::factory()->post->create();
		$english_post = self::factory()->post->create();
		$this->set_post_language( $english_post, 'en' );
		$comments = array_map( static fn( int $p ): int => self::factory()->comment->create( array( 'comment_post_ID' => $p ) ), array( $english_post, $default_post, $english_post ) );
		$this->db_exec( $wpdb->prepare( 'UPDATE %i SET language = NULL WHERE comment_ID IN (%d, %d, %d)', $wpdb->comments, $comments[0], $comments[1], $comments[2] ) );
		$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
		$job_id       = $this->activator->backfill_job_id( 'post' );
		$resumed      = $this->new_type_runner( store: Job_Store_Test_Factory::create() );
		$run_comments = function () use ( $job_id, $comments, $resumed ): void {
			$state = null;
			for ( $attempt = 0; 500 > $attempt; ++$attempt ) {
				$state = $this->runner->run( $job_id );
				if ( 1 === $this->count_assigned_objects( 'comment', $comments ) ) {
					break;
				}
			}
			self::assertSame( 'pending', $state?->status() );
			$this->run_to_terminal( $job_id, $resumed );
		};
		$this->with_filter( 'pwmlang_batch_size', static fn(): int => 1, $run_comments );
		self::assertSame( array( 'en', 'de', 'en', 'complete' ), array_merge( array_map( fn( int $id ): ?string => $this->db_var( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $id ), $comments ), array( $resumed->run( $job_id )->status() ) ) );
	}

	public function test_successful_batches_reset_handler_error_quarantine_budget(): void {
		$job    = $this->save_job( 'test-consecutive-errors', 'consecutive-errors' );
		$calls  = 0;
		$flaky  = static function ( Job $current ) use ( &$calls ): Job {
			++$calls;
			if ( in_array( $calls, array( 3, 4, 5 ), true ) ) {
				throw new RuntimeException( 'transient handler failure' );
			}
			return $current->advance( $current->cursor() + 1, 1, array(), false, 1 );
		};
		$runner = $this->new_runner( array( 'test-consecutive-errors' => $flaky ) );
		self::assertSame( array( 'pending', 'pending' ), array( $runner->run( $job->id() )->status(), $runner->run( $job->id() )->status() ) );
		$this->assert_quarantined_in_three_attempts( $runner, false, $job->id() );
		$this->store->save( $this->store->get( $job->id() )->retry() );
		$retried = $runner->run( $job->id() );
		self::assertSame( array( 'pending', 0, '' ), array( $retried->status(), $retried->to_array()['attempts'], $retried->to_array()['last_error'] ) );
	}

	public function test_failure_is_bounded_and_retry_only_changes_null_rows(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		$ids    = self::factory()->post->create_many( 4 );
		$job_id = $this->activator->activate_post_type( 'post' );
		$this->run_to_terminal( $job_id, $this->new_type_runner( Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator(), static fn( int $post_id ): bool => $post_id !== $ids[1] ) ) );
		$failed = $this->store->get( $job_id );
		self::assertNotNull( $failed );
		self::assertContains( $ids[1], $failed->failed_ids() );
		self::assertSame( array( 'failed', true, null ), array( $failed->status(), $this->activator->is_backfilling_post_type( 'post' ), $this->db_var( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $ids[1] ) ) );
		$this->store->save( $failed->retry() );
		$this->run_to_terminal( $job_id, $this->new_type_runner() );
		self::assertSame( array( 'complete', 4 ), array( $this->store->get( $job_id )?->status(), (int) $this->db_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ) ) );
	}

	public function test_interrupted_running_job_is_reclaimed_and_resumed(): void {
		$this->seed_languages( array( 'de' ), default: 'de' );
		self::factory()->post->create_many( 3 );
		$job_id  = $this->activator->activate_post_type( 'post' );
		$pending = $this->store->get( $job_id );
		self::assertNotNull( $pending );
		self::assertSame( array( true, 'running' ), array( $this->store->replace_if_matches( $pending, $pending->start() ), $this->store->get( $job_id )?->status() ) );
		$this->run_to_terminal( $job_id, $this->new_type_runner( store: Job_Store_Test_Factory::create() ), true );
		self::assertSame( 'complete', $this->store->get( $job_id )?->status() );
	}

	public function test_in_flight_batch_stops_without_writing_after_type_is_disabled(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		$post_id = self::factory()->post->create();
		$running = $this->store->get( $this->activator->activate_post_type( 'post' ) )->start();
		$this->activator->leave_post_type( 'post', null );
		$result = Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() )->process( $running, 100 );
		self::assertSame( array( 'complete', null ), array( $result->status(), $this->db_var( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
	}

	public function test_store_is_bounded_by_job_count_and_serialized_bytes(): void {
		$seed                  = function ( int $count, int $pad ): array {
			delete_option( Job_Store::OPTION );
			for ( $i = 0; $i < $count; ++$i ) {
				$payload = 0 < $pad ? array( 'padding' => str_repeat( (string) ( $i % 10 ), $pad ) ) : array( 'index' => $i );
				$this->store->save( Job::create( 'type-backfill', $payload, "bound-{$pad}-{$i}" )->start()->advance( 0, 0, array(), true, 0 ) );
			}
			$stored = get_option( Job_Store::OPTION );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verifying serialized option size bound.
			return array( count( $stored ), strlen( serialize( $stored ) ) );
		};
		list( $count, $bytes ) = $seed( Job_Store::JOB_LIMIT + 5, 0 );
		self::assertSame( Job_Store::JOB_LIMIT, $count );
		self::assertLessThan( 100000, $bytes );
		list( $padded_count, $padded_bytes ) = $seed( Job_Store::JOB_LIMIT, 12000 );
		self::assertLessThanOrEqual( Job_Store::BYTE_LIMIT, $padded_bytes );
		self::assertLessThan( Job_Store::JOB_LIMIT, $padded_count );
	}

	public function test_taxonomy_backfill_assigns_terms_directly_and_preserves_them_when_disabled(): void {
		$this->seed_languages( array( 'de' ), default: 'de' );
		$term_ids = self::factory()->term->create_many( 2, array( 'taxonomy' => 'category' ) );
		$this->run_to_terminal( $this->activator->activate_taxonomy( 'category' ) );
		self::assertSame( 2, $this->count_assigned_objects( 'term', $term_ids, 'de' ) );
		$this->activator->leave_taxonomy( 'category', null );
		self::assertSame( array( false, 2 ), array( $this->modes->is_linked_taxonomy( 'category' ), $this->count_assigned_objects( 'term', $term_ids, 'de' ) ) );
	}

	public function test_backfill_refreshes_warm_post_and_term_objects_once_and_hreflang_reads_the_new_language(): void {
		$this->seed_languages( array( 'de' ), default: 'de' );
		$post_id      = self::factory()->post->create( array_combine( array( 'post_name', 'post_status' ), array( 'warm-backfill-post', 'publish' ) ) );
		$term_id      = self::factory()->term->create( array_combine( array( 'taxonomy', 'slug' ), array( 'category', 'warm-backfill-term' ) ) );
		$assert_langs = static function ( ?string $expected ) use ( $post_id, $term_id ): array {
			$post = get_post( $post_id );
			$term = get_term( $term_id, 'category' );
			self::assertInstanceOf( WP_Post::class, $post );
			self::assertInstanceOf( WP_Term::class, $term );
			self::assertSame( array( $expected, $expected ), array( get_object_vars( $post )['language'] ?? null, get_object_vars( $term )['language'] ?? null ) );
			return array( $post, $term );
		};
		$assert_langs( null );
		$post_events   = $this->record_actions( array( 'clean_post_cache' ), fn(): Job => $this->run_to_terminal( $this->activator->activate_post_type( 'post' ) ) );
		$term_events   = $this->record_actions( array( 'clean_term_cache' ), fn(): Job => $this->run_to_terminal( $this->activator->activate_taxonomy( 'category' ) ) );
		$cleaned_posts = array_map( static fn( array $e ): int => (int) $e['args'][0], $post_events );
		$cleaned_terms = array_merge( array(), ...array_values( array_filter( array_map( static fn( array $e ): mixed => $e['args'][0] ?? null, $term_events ), 'is_array' ) ) );
		self::assertSame( array( 1, count( array_unique( $cleaned_posts ) ), 1, count( array_unique( $cleaned_terms ) ) ), array( count( array_keys( $cleaned_posts, $post_id, true ) ), count( $cleaned_posts ), count( array_keys( $cleaned_terms, $term_id, true ) ), count( $cleaned_terms ) ) );
		list( $refreshed_post, $refreshed_term ) = $assert_langs( 'de' );

		$context  = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$paths    = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$links    = Link_Resolver_Test_Factory::create( $this->languages->catalog, $this->languages->availability, $this->modes, Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() ), Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() ), $context, $paths, new Canonical_Redirect_Policy( $paths ), Test_Service_Factory::database() );
		$hreflang = Test_Service_Factory::hreflang( $this->modes, $this->languages, $links, $context );
		$old      = $GLOBALS['wp_query'] ?? null;
		try {
			foreach ( array( array( $refreshed_post, $post_id, 'is_single', 'is_singular' ), array( $refreshed_term, $term_id, 'is_category', 'is_archive' ) ) as list( $obj, $obj_id, $flag_a, $flag_b ) ) {
				$query                    = new WP_Query();
				$query->queried_object    = $obj;
				$query->queried_object_id = $obj_id;
				$query->$flag_a           = true;
				$query->$flag_b           = true;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates main query.
				$GLOBALS['wp_query'] = $query;
				self::assertSame( array( 'de-DE' ), array_keys( $hreflang->entries() ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test main query.
			$GLOBALS['wp_query'] = $old;
		}
	}

	public function test_runner_clamps_batch_size(): void {
		$filter_arguments = array();
		$observed_batch   = 0;
		$job              = $this->save_job( 'test-batch', 'bounded-batch' );
		$batch_handler    = static function ( Job $current, int $batch_size ) use ( &$observed_batch ): Job {
			$observed_batch = $batch_size;
			return $current->advance( 0, 0, array(), true, 0 );
		};
		$runner           = $this->new_runner( array( 'test-batch' => $batch_handler ) );
		$capture          = static function ( mixed ...$arguments ) use ( &$filter_arguments ): int {
			$filter_arguments = $arguments;
			return 50000;
		};
		$this->with_filter( 'pwmlang_batch_size', $capture, static fn(): Job => $runner->run( $job->id() ), 10, 10 );
		self::assertSame( array( array( 100, 'test-batch' ), 500 ), array( $filter_arguments, $observed_batch ) );
	}

	public function test_poison_jobs_are_bounded_quarantined_and_do_not_starve_later_work(): void {
		$throwing  = $this->save_job( 'test-throwing', 'poison-throwing' );
		$malformed = $this->save_job( 'test-malformed', 'poison-malformed' );
		$healthy   = $this->save_job( 'test-healthy', 'healthy-after-poison' );
		$runner    = $this->new_runner( array_combine( array( 'test-throwing', 'test-malformed', 'test-healthy' ), array( 'poison handler', static fn( Job $current ): Job => $current, null ) ) );

		$this->assert_quarantined_in_three_attempts( $runner, true, $throwing->id(), $malformed->id() );
		$completed = $runner->run_next();
		self::assertSame( array( $healthy->id(), 'complete', 'poison handler' ), array( $completed?->id(), $completed?->status(), $this->store->get( $throwing->id() )?->to_array()['last_error'] ) );
		self::assertNotSame( '', $this->store->get( $malformed->id() )?->to_array()['last_error'] );
		$this->store->save( $this->store->get( $throwing->id() )->retry() );
		$recovered = $this->new_runner( array( 'test-throwing' => null ) )->run( $throwing->id() );
		self::assertSame( array( 'complete', '' ), array( $recovered->status(), $recovered->to_array()['last_error'] ) );
	}

	public function test_held_and_crashed_job_locks_always_leave_runnable_cron_scheduled(): void {
		global $wpdb;
		$job       = $this->save_job( 'test-lock', 'held-lock-job' );
		$runner    = $this->new_runner( array( 'test-lock' => null ) );
		$lock_name = Job_Runner::lock_name( $job->id() );
		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		$held = Option_Lease::acquire( $lock_name, Job_Runner::LOCK_TTL, $wpdb );
		self::assertNotNull( $held );
		try {
			self::assertSame( array( 'pending', true ), array( $runner->run( $job->id() )->status(), $held->is_owner() ) );
			self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
			$this->expire_lease( $lock_name, Job_Runner::LOCK_TTL + 1 );
			self::assertSame( array( 'complete', false, false ), array( $runner->run( $job->id() )->status(), $held->is_owner(), get_option( $lock_name, false ) ) );
		} finally {
			$held->release();
		}
		$crash_job = $this->save_job( 'test-lock', 'crash-lock-job' );
		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		$crashed = $this->new_runner( array( 'test-lock' => 'crash' ) )->run( $crash_job->id() );
		self::assertSame( array( 'pending', 1, 'crash', false ), array( $crashed->status(), $crashed->to_array()['attempts'], $crashed->to_array()['last_error'], get_option( Job_Runner::lock_name( $crash_job->id() ), false ) ) );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
	}

	public function test_stolen_lease_cannot_be_deleted_by_the_expired_owner(): void {
		global $wpdb;
		$name = 'pwmlang_job_lock_lease-ownership';
		$old  = Option_Lease::acquire( $name, 1, $wpdb );
		self::assertNotNull( $old );
		$new = null;
		try {
			$this->expire_lease( $name, 1000 );
			$new = Option_Lease::acquire( $name, 1, $wpdb );
			self::assertNotNull( $new );
			self::assertNotSame( $old->owner(), $new->owner() );
			$old->release();
			self::assertSame( array( false, true ), array( $old->is_owner(), $new->is_owner() ) );
			$new->release();
			self::assertFalse( get_option( $name, false ) );
		} finally {
			$old->release();
			$new?->release();
		}
	}

	public function test_expired_runner_cannot_regress_a_real_takeover_runners_progress(): void {
		global $wpdb;
		self::assertTrue( function_exists( 'proc_open' ) );
		$job  = $this->save_job( 'test-takeover', 'expired-runner-takeover' );
		$body = function () use ( $wpdb, $job ): void {
			$handler = function ( Job $current ) use ( $wpdb ): Job {
				$this->expire_lease( Job_Runner::lock_name( $current->id() ), Job_Runner::LOCK_TTL + 1 );
				$result = $this->run_worker_json( 'job-takeover-worker.php', array( $wpdb->prefix, $current->id(), 20 ), false );
				if ( isset( $result['error'] ) || 20 !== ( $result['cursor'] ?? null ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test failure message.
					throw new RuntimeException( 'Takeover worker failed: ' . wp_json_encode( $result ) );
				}
				return $current->advance( 10, 10, array(), true, 10 );
			};
			$result  = $this->new_runner( array( 'test-takeover' => $handler ) )->run( $job->id() );
			$stored  = $this->store->get( $job->id() );
			self::assertSame( array( 20, 20, 20, 20, 0 ), array( $result->cursor(), $stored?->cursor(), $stored?->processed(), $stored?->succeeded(), $stored?->to_array()['attempts'] ) );
		};
		$this->without_test_transaction(
			$body,
			static function () use ( $wpdb ): void {
				delete_option( Job_Store::OPTION );
				Job_Store::clear_locks( $wpdb );
			}
		);
	}

	public function test_completing_one_job_schedules_the_next_runnable_job(): void {
		$first  = $this->save_job( 'test-queue', 'queue-first' );
		$second = $this->save_job( 'test-queue', 'queue-second' );
		$runner = $this->new_runner( array( 'test-queue' => null ) );
		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		self::assertSame( array( 'complete', 'pending' ), array( $runner->run( $first->id() )->status(), $this->store->get( $second->id() )?->status() ) );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
	}

	public function test_disable_during_first_write_stops_post_and_term_batches_and_rejects_stale_saves(): void {
		$this->seed_languages( array( 'de' ), default: 'de' );
		foreach ( $this->create_post_and_term_batches() as list( $kind, $type, $ids ) ) {
			$job_id = $this->toggle_kind( $kind, $type, true );
			$this->store->save( $this->store->get( $job_id )->start()->advance( min( $ids ) - 1, 0, array(), false, 0 ) );
			$disabled   = false;
			$on_attempt = function () use ( &$disabled, $kind, $type ): void {
				if ( ! $disabled ) {
					$disabled = true;
					$this->toggle_kind( $kind, $type, false );
				}
			};
			$this->new_type_runner( Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator(), null, null, $on_attempt ) )->run( $job_id );
			self::assertSame( array( true, null, 1 ), array( $disabled, $this->store->get( $job_id ), $this->count_assigned_objects( $kind, $ids, 'de' ) ), $kind );
		}
	}

	public function test_cross_request_disable_after_cache_priming_prevents_writes_resurrection_and_job_loss(): void {
		global $wpdb;
		self::assertTrue( function_exists( 'proc_open' ) );
		$this->seed_languages( array( 'de' ), default: 'de' );
		$fixtures = $this->create_post_and_term_batches();
		$this->without_test_transaction(
			function () use ( $wpdb, $fixtures ): void {
				foreach ( $fixtures as list( $kind, $type, $ids ) ) {
					array_map( static fn( string $k ): bool => wp_cache_delete( $k, 'options' ), array( Test_Language_Runtime::OPTION, Job_Store::OPTION ) );
					$job_id = $this->toggle_kind( $kind, $type, true );
					get_option( Test_Language_Runtime::OPTION );
					$this->store->get( $job_id );
					$result = $this->run_worker_json( 'concurrent-type-enable-worker.php', array( $wpdb->prefix, $kind, $type ), true );
					self::assertArrayNotHasKey( 'error', $result, wp_json_encode( $result ) );
					try {
						$this->new_type_runner()->run( $job_id );
						self::fail( 'Expected DomainException for disabled job.' );
					} catch ( DomainException ) {
						self::assertNotNull( $this->store->get( $result['unrelated_job_id'] ) );
						self::assertSame( array( null, 0 ), array( $this->store->get( $job_id ), $this->count_assigned_objects( $kind, $ids ) ), $kind );
					}
				}
			},
			static function () use ( $wpdb, $fixtures ): void {
				array_map( static fn( int $id ): mixed => wp_delete_post( $id, true ), $fixtures[0][2] );
				array_map( static fn( int $id ): mixed => wp_delete_term( $id, 'category' ), $fixtures[1][2] );
				array_map( 'delete_option', array( Test_Language_Runtime::OPTION, Job_Store::OPTION ) );
				Job_Store::clear_locks( $wpdb );
			}
		);
	}

	public function test_synthetic_thousand_rows_complete_over_multiple_batches(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
		$now    = esc_sql( current_time( 'mysql' ) );
		$this->db_exec( "INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count, language) SELECT 900001 + ones.n + tens.n * 10 + hundreds.n * 100, 1, '{$now}', '{$now}', '', 'Synthetic', '', 'publish', 'closed', 'closed', '', CONCAT('synthetic-', ones.n + tens.n * 10 + hundreds.n * 100), '', '', '{$now}', '{$now}', '', 0, '', 0, 'post', '', 0, NULL FROM {$digits} ones CROSS JOIN {$digits} tens CROSS JOIN {$digits} hundreds" );
		$job_id   = $this->activator->activate_post_type( 'post' );
		$batches  = 0;
		$run_loop = function () use ( $job_id, &$batches ): void {
			do {
				$result = $this->runner->run( $job_id );
				++$batches;
			} while ( ! $result->is_terminal() );
		};
		$this->with_filter( 'pwmlang_batch_size', static fn(): int => 100, $run_loop );
		self::assertGreaterThanOrEqual( 10, $batches );
		self::assertSame( 1000, (int) $this->db_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID BETWEEN 900001 AND 901000 AND language = 'de'" ) );
	}

	public function test_sparse_post_and_term_backfills_advance_over_primary_key_windows_not_matches(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		$ids = range( 0, 59 );
		$this->db_exec( "INSERT INTO {$wpdb->posts} (ID, post_type, post_status, post_title, post_date, post_date_gmt, post_modified, post_modified_gmt, language) VALUES " . implode( ', ', array_map( static fn( int $i ): string => $wpdb->prepare( '(%d, %s, %s, %s, %s, %s, %s, %s, NULL)', 920000 + $i, 59 === $i ? 'post' : 'page', 'publish', 'Sparse fixture', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-01 00:00:00' ), $ids ) ) );
		$this->db_exec( "INSERT INTO {$wpdb->terms} (term_id, name, slug, term_group, language) VALUES " . implode( ', ', array_map( static fn( int $i ): string => $wpdb->prepare( '(%d, %s, %s, 0, NULL)', 930000 + $i, 'Sparse ' . $i, 'sparse-' . ( 930000 + $i ) ), $ids ) ) );
		$this->db_exec( "INSERT INTO {$wpdb->term_taxonomy} (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES " . implode( ', ', array_map( static fn( int $i ): string => $wpdb->prepare( '(%d, %d, %s, %s, 0, 0)', 930000 + $i, 930000 + $i, 59 === $i ? 'category' : 'post_tag', '' ), $ids ) ) );
		$handler = Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() );
		foreach ( array( array( $this->activator->activate_post_type( 'post' ), 919999, 920024, $wpdb->posts, 'ID' ), array( $this->activator->activate_taxonomy( 'category' ), 929999, 930024, $wpdb->terms, 'term_id' ) ) as list( $job_id, $start, $expected_cursor, $table, $id_col ) ) {
			$job   = $this->store->get( $job_id )->start()->advance( $start, 0, array(), false, 0 )->start();
			$trace = $this->count_queries( static fn(): Job => $handler->process( $job, 25 ) );
			self::assertSame( array( $expected_cursor, 0, 'pending' ), array( $trace['result']->cursor(), $trace['result']->processed(), $trace['result']->status() ) );
			$selects = array_values( array_filter( $trace['queries'], static fn( string $sql ): bool => 1 === preg_match( '/^\s*SELECT\b/i', $sql ) && str_contains( $sql, $table ) && str_contains( $sql, 'ORDER BY ' . $id_col ) ) );
			self::assertCount( 1, $selects );
			self::assertMatchesRegularExpression( '/\bWHERE\s+' . $id_col . '\s*>\s*' . $start . '\b.*\bORDER\s+BY\s+' . $id_col . '\s+ASC\s+LIMIT\s+25\b/is', $selects[0] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- EXPLAIN on captured SELECT query.
			$plan = $wpdb->get_row( 'EXPLAIN ' . $selects[0], ARRAY_A );
			self::assertSame( 'PRIMARY', is_array( $plan ) ? ( $plan['key'] ?? null ) : null );
		}
	}

	public function test_backfill_coordination_cached_read_path_skips_repeated_option_sql_and_refreshes_on_completion(): void {
		global $wpdb;
		$this->seed_languages( array( 'de' ), default: 'de' );
		self::factory()->post->create_many( 2, array( 'post_type' => 'post' ) );
		$job_id         = $this->activator->activate_post_type( 'post' );
		$coordination   = $this->activator->coordination_repository();
		$post_type      = Linked_Object_Type::post_type( 'post' );
		$taxonomy_type  = Linked_Object_Type::taxonomy( 'category' );
		$option_queries = 0;
		self::assertSame( array( true, false ), array( $coordination->is_backfilling_cached( $post_type ), $coordination->is_backfilling_cached( $taxonomy_type ) ) );
		$count_opt = static function ( string $query ) use ( &$option_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->options ) && str_contains( $query, Test_Language_Runtime::OPTION ) ) {
				++$option_queries;
			}
			return $query;
		};
		$check     = static function () use ( $coordination, $post_type, $taxonomy_type, &$option_queries ): void {
			for ( $i = 0; 5 > $i; ++$i ) {
				self::assertSame( array( true, false ), array( $coordination->is_backfilling_cached( $post_type ), $coordination->is_backfilling_cached( $taxonomy_type ) ) );
			}
			self::assertSame( 0, $option_queries );
		};
		$this->with_filter( 'query', $count_opt, $check );
		$this->run_to_terminal( $job_id );
		self::assertFalse( $coordination->is_backfilling_cached( $post_type ) );
	}

	private function save_job( string $type, string $id ): Job {
		$job = Job::create( $type, array(), $id );
		$this->store->save( $job );
		return $job;
	}

	private function assert_quarantined_in_three_attempts( Job_Runner $runner, bool $use_next, string ...$job_ids ): void {
		foreach ( $job_ids as $job_id ) {
			for ( $attempt = 1; 3 >= $attempt; ++$attempt ) {
				$result = $use_next ? $runner->run_next() : $runner->run( $job_id );
				self::assertSame( array( $job_id, 3 > $attempt ? 'pending' : 'failed', $attempt ), array( $result?->id(), $result?->status(), $result?->to_array()['attempts'] ) );
			}
		}
	}

	private function run_to_terminal( string $job_id, ?Job_Runner $runner = null, bool $use_next = false ): Job {
		$active = $runner ?? $this->runner;
		for ( $attempt = 0; 200 > $attempt; ++$attempt ) {
			$job = $use_next ? $active->run_next() : $active->run( $job_id );
			self::assertNotNull( $job );
			if ( $job->is_terminal() ) {
				return $job;
			}
		}
		self::fail( 'The job did not reach a terminal state.' );
	}

	private function new_type_runner( ?Type_Backfill_Handler $handler = null, ?Job_Store $store = null ): Job_Runner {
		return $this->new_runner( array( 'type-backfill' => $handler ?? Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) ), $store );
	}

	private function new_runner( array $handlers, ?Job_Store $store = null ): Job_Runner {
		$runner = new Job_Runner( $store ?? $this->store, Test_Service_Factory::database() );
		foreach ( $handlers as $type => $h ) {
			if ( ! $h instanceof Job_Handler ) {
				$cb = is_string( $h ) ? static function () use ( $h ): Job {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception fixture.
					throw new RuntimeException( $h );
				} : ( $h ?? static fn( Job $j ): Job => $j->advance( 0, 0, array(), true, 0 ) );
				$h  = new class( $cb ) implements Job_Handler {
					public function __construct( private Closure $cb ) {}
					public function process( Job $job, int $batch_size ): Job {
						return ( $this->cb )( $job, $batch_size );
					}
				};
			}
			$runner->register_handler( $type, $h );
		}
		return $runner;
	}

	private function create_post_and_term_batches(): array {
		return array( array( 'post', 'post', self::factory()->post->create_many( 3 ) ), array( 'term', 'category', self::factory()->term->create_many( 3, array( 'taxonomy' => 'category' ) ) ) );
	}

	private function toggle_kind( string $kind, string $type, bool $activate ): ?string {
		if ( $activate ) {
			return 'post' === $kind ? $this->activator->activate_post_type( $type ) : $this->activator->activate_taxonomy( $type );
		}
		'post' === $kind ? $this->activator->leave_post_type( $type, null ) : $this->activator->leave_taxonomy( $type, null );
		return null;
	}

	private function run_worker_json( string $script, array $worker_args, bool $with_handshake ): array {
		$run = function ( string ...$files ) use ( $script, $worker_args, $with_handshake ): array {
			$result_file = $files[ $with_handshake ? 2 : 0 ];
			$worker      = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/' . $script, array_merge( array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ), $worker_args, $files ) );
			try {
				if ( $with_handshake ) {
					$this->wait_for_file( $files[0], 5.0 );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary IPC trigger file.
					file_put_contents( $files[1], 'go' );
				}
				$this->wait_for_file( $result_file, 5.0 );
				$finished = $this->finish_worker( $worker, 5.0 );
				$worker   = null;
				self::assertSame( 0, $finished['exit_code'], $finished['stdout'] . $finished['stderr'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads temporary IPC result file.
				return json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			} finally {
				if ( null !== $worker ) {
					$this->terminate_worker( $worker );
				}
			}
		};
		return $this->with_temp_files( $with_handshake ? 3 : 1, $run );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct test fixture and assertion DB helpers.
	private function expire_lease( string $name, int $age_seconds ): void {
		global $wpdb;
		$value                = get_option( $name );
		$value['acquired_at'] = time() - $age_seconds;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $name ) );
		wp_cache_delete( $name, 'options' );
	}

	private function count_assigned_objects( string $kind, array $ids, ?string $language = null ): int {
		global $wpdb;
		$table  = 'post' === $kind ? $wpdb->posts : ( 'term' === $kind ? $wpdb->terms : $wpdb->comments );
		$id_col = 'post' === $kind ? 'ID' : ( 'term' === $kind ? 'term_id' : 'comment_ID' );
		$list   = implode( ',', array_map( 'intval', $ids ) );
		$where  = null === $language ? 'language IS NOT NULL' : $wpdb->prepare( 'language = %s', $language );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$id_col} IN ({$list}) AND {$where}" );
	}

	private function db_var( string $sql, mixed ...$args ): ?string {
		global $wpdb;
		return $wpdb->get_var( array() === $args ? $sql : $wpdb->prepare( $sql, ...$args ) );
	}

	private function db_exec( string $sql ): void {
		global $wpdb;
		$wpdb->query( $sql );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
