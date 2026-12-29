<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use PressWOW\MultiLanguage\Query\Post_Query_Filter;
use PressWOW\MultiLanguage\Query\Term_Query_Filter;
use PressWOW\MultiLanguage\Routing\Hierarchical_Page_Resolver;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;

final class Language_Operations_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Job_Store $store;
	private Job_Test_Runtime $runtime;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'de', 'en', 'fr' ), default: 'de' );
		$this->languages = Test_Service_Factory::languages();
		$this->store     = Job_Store_Test_Factory::create();
		$this->runtime   = Job_Runtime_Factory::create( $this->languages, $this->store );
	}

	public function test_code_change_is_resumable_and_keeps_old_code_canonical_until_atomic_finalization(): void {
		global $wpdb;
		$post_id    = self::factory()->post->create();
		$term       = $this->create_category();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->seed_post_group( array( 'de' => $post_id ) );
		$this->seed_term_group( 'category', array( 'de' => $term->term_id ) );
		$this->db_update( $wpdb->comments, array( 'language' => 'de' ), array( 'comment_ID' => $comment_id ) );
		update_option( Option_Value_Repository::OPTION, array( 'de' => array( 'blogname' => array( '' => 'Deutsch' ) ) ), false );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'pwmlang_admin_language', 'de' );
		$this->store->save( Job::create( 'synthetic', array( 'language' => 'de' ), 'synthetic-language-job' ) );

		$job_id = $this->runtime->controller->change_code( 'de', 'it' );
		self::assertSame( array( true, true, 'de', true, false, null, true, false ), array( $this->languages->availability->is_frozen( 'de' ), $this->languages->availability->is_frozen( 'it' ), $this->languages->catalog->default()?->code, array_key_exists( 'de', $this->languages->catalog->all( true ) ), array_key_exists( 'it', $this->languages->catalog->all( true ) ), $this->languages->catalog->get( 'it' ), $this->languages->availability->accepts_content_writes( 'de' ), $this->languages->availability->accepts_content_writes( 'it' ) ) );
		self::assertNotNull( $this->languages->catalog->get_for_internal_read( 'it' ), 'Internal reads accept the reserved alias.' );

		$first = $this->with_filter( 'pwmlang_batch_size', static fn(): int => 1, fn(): Job => $this->runtime->runner->run( $job_id ) );
		self::assertSame( array( 'pending', 'de' ), array( $first->status(), $this->languages->catalog->default()?->code ) );
		$this->run_job( $job_id, 5 );
		self::assertSame( $post_id, Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() )->get_translation( $post_id, 'it' ) );

		do {
			$this->expose_uncommitted_settings_to_test_services();
			$this->languages = Test_Service_Factory::languages();
			$this->store     = Job_Store_Test_Factory::create();
			$this->runtime   = Job_Runtime_Factory::create( $this->languages, $this->store );
			$job             = $this->runtime->runner->run( $job_id );
		} while ( ! $job->is_terminal() );

		$option = get_option( Option_Value_Repository::OPTION );
		self::assertSame( array( 'complete', 'it', null, 'it', 'it', 'it', 'it', 'it', 'it', true, false, 'it' ), array( $job->status(), $this->languages->catalog->default()?->code, $this->languages->catalog->get( 'de' ), $this->db_col( $wpdb->posts, 'language', 'ID', $post_id ), $this->db_col( $wpdb->terms, 'language', 'term_id', $term->term_id ), $this->db_col( $wpdb->comments, 'language', 'comment_ID', $comment_id ), $this->db_col( $wpdb->prefix . 'pwmlang_post_translations', 'language', 'post_id', $post_id ), $this->db_col( $wpdb->prefix . 'pwmlang_term_translations', 'language', 'term_taxonomy_id', $term->term_taxonomy_id ), get_user_meta( $user_id, 'pwmlang_admin_language', true ), array_key_exists( 'it', $option ), array_key_exists( 'de', $option ), $this->store->get( 'synthetic-language-job' )?->payload()['language'] ) );
	}

	public function test_code_change_can_be_cancelled_by_repeat_safe_inverse_batches(): void {
		global $wpdb;
		$posts = self::factory()->post->create_many( 3 );
		array_map( fn( int $id ) => $this->set_post_language( $id, 'de' ), $posts );
		$job_id = $this->runtime->controller->change_code( 'de', 'it' );
		$this->with_filter( 'pwmlang_batch_size', static fn(): int => 1, fn(): Job => $this->runtime->runner->run( $job_id ) );
		$this->runtime->controller->cancel( 'de', $job_id );
		$this->run_job( $job_id );
		self::assertSame( array( null, 'de', null, array( 'de', 'de', 'de' ) ), array( $this->languages->mutations->mutation( 'de' ), $this->languages->catalog->default()?->code, $this->languages->catalog->get( 'it' ), array_map( fn( int $id ): ?string => $this->db_col( $wpdb->posts, 'language', 'ID', $id ), $posts ) ) );
	}

	public function test_cancellation_cannot_race_a_runner_and_rereads_progress_after_the_job_lease(): void {
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$lease  = Option_Lease::acquire( Job_Runner::lock_name( $job_id ), Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $lease );
		try {
			$this->assert_throws( DomainException::class, fn() => $this->runtime->controller->cancel( 'fr', $job_id ) );
			self::assertSame( 'deleting', $this->languages->mutations->mutation( 'fr' )['state'] ?? null );
			$current = $this->store->get( $job_id );
			self::assertNotNull( $current );
			$this->store->save( $current->start()->advance_with_payload( array_merge( $current->payload(), array( 'phase' => 1 ) ), 1, 1, array(), false, 1 ) );
		} finally {
			$lease->release();
		}
		$this->expectException( DomainException::class );
		$this->runtime->controller->cancel( 'fr', $job_id );
	}

	public function test_code_change_migrates_and_inverse_cancellation_restores_pending_remapping_codes(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, $this->pending_remap_meta( 'de', 'en' ) );
		$job_id   = $this->runtime->controller->change_code( 'de', 'it' );
		$job      = $this->run_job( $job_id, 6 );
		$migrated = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( array( 'it', 'en' ), array( $migrated['old_language'] ?? null, $migrated['new_language'] ?? null ) );
		$this->runtime->controller->cancel( 'de', $job_id );
		$this->run_job( $job_id );
		$restored = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( array( 'de', 'en' ), array( $restored['old_language'] ?? null, $restored['new_language'] ?? null ), wp_json_encode( $job->to_array() ) );
	}

	public function test_deletion_migrates_pending_remapping_codes_before_finalization(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, $this->pending_remap_meta( 'fr', 'de' ) );
		$job     = $this->run_job( $this->runtime->controller->delete_language( 'fr', 'en' ) );
		$pending = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( array( 'complete', 'en', 'de' ), array( $job->status(), $pending['old_language'] ?? null, $pending['new_language'] ?? null ), wp_json_encode( $job->to_array() ) );
	}

	/** @dataProvider leased_mutation_retry_cases */
	public function test_language_mutation_retries_leased_work_before_finalization( string $mode, string $source_code, string $meta_new_code, string $target_code ): void {
		$post_id = 0;
		if ( 'queued_payload' === $mode ) {
			$this->store->save( Job::create( 'synthetic', array( 'language' => $source_code ), 'leased-delete-reference' ) );
			list( $lease_name, $ttl ) = array( Job_Runner::lock_name( 'leased-delete-reference' ), Job_Runner::LOCK_TTL );
		} else {
			$post_id = self::factory()->post->create();
			update_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, $this->pending_remap_meta( $source_code, $meta_new_code ) );
			list( $lease_name, $ttl ) = array( Pending_Remapping_Runner::lease_name( $post_id ), Pending_Remapping_Runner::LEASE_TTL );
		}
		$lease = Option_Lease::acquire( $lease_name, $ttl, Test_Service_Factory::database() );
		self::assertNotNull( $lease );
		$job_id = 'code_change' === $mode ? $this->runtime->controller->change_code( $source_code, $target_code ) : $this->runtime->controller->delete_language( $source_code, $target_code );
		try {
			$job = null;
			for ( $attempt = 0; 20 > $attempt; ++$attempt ) {
				$job = $this->runtime->runner->run( $job_id );
			}
			self::assertSame( array( false, 0, true ), array( $job?->is_terminal(), $job?->failed(), 'queued_payload' === $mode || null !== $this->languages->mutations->mutation( $source_code ) ), wp_json_encode( $job?->to_array() ) );
		} finally {
			$lease->release();
		}
		$job    = $this->run_job( $job_id );
		$actual = 'queued_payload' === $mode ? $this->store->get( 'leased-delete-reference' )?->payload()['language'] : ( get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true )['old_language'] ?? null );
		self::assertSame( array( 'complete', $target_code ), array( $job->status(), $actual ), wp_json_encode( $job->to_array() ) );
	}

	public static function leased_mutation_retry_cases(): array {
		return array( array( 'code_change', 'de', 'en', 'it' ), array( 'delete', 'fr', 'de', 'en' ), array( 'queued_payload', 'fr', '', 'en' ) );
	}

	public function test_final_verification_freezes_canonical_writes_but_keeps_both_storage_codes_readable(): void {
		$this->languages->mutations->plan_code_change( 'en', 'it' );
		self::assertTrue( $this->languages->availability->accepts_content_writes( 'en' ) );
		$this->languages->mutations->prepare_code_finalization( 'en', 'it' );
		self::assertSame( array( false, array( 'en', 'it' ), 'it', true, false ), array( $this->languages->availability->accepts_content_writes( 'en' ), $this->languages->availability->storage_codes( 'en' ), $this->languages->catalog->get_for_internal_read( 'it' )?->code, array_key_exists( 'en', $this->languages->catalog->all( true ) ), array_key_exists( 'it', $this->languages->catalog->all( true ) ) ) );
	}

	public function test_option_writer_rechecks_canonical_availability_inside_the_shared_barrier(): void {
		$values = Explicit_Dependency_Test_Factory::option_values( null, null, null, null, $this->languages->availability );
		$this->languages->mutations->plan_code_change( 'en', 'it' );
		$this->assert_throws( RuntimeException::class, static fn() => $values->write( 'it', 'blogname', '', 'Reserved alias' ) );
		self::assertTrue( $values->write( 'en', 'blogname', '', 'English' ) );
		$this->languages->mutations->prepare_code_finalization( 'en', 'it' );
		$this->expectException( RuntimeException::class );
		$values->write( 'en', 'blogname', '', 'Late write' );
	}

	public function test_two_connection_stale_writer_waits_for_finalization_then_rejects(): void {
		global $wpdb;
		$this->languages->mutations->plan_code_change( 'en', 'it' );
		$lock       = 'pwmlang_language_mutation_barrier';
		$run_worker = function ( string $trigger, string $result ) use ( $wpdb, $lock ): void {
			$worker = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/stale-option-writer-worker.php', array( ABSPATH, dirname( __DIR__, 4 ), 'en', $wpdb->prefix, $trigger, $result ) );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Signals worker barrier file.
				touch( $trigger );
				$this->wait_for_mysql_lock_waiter( $lock );
				self::assertFileDoesNotExist( $result );
				$this->languages->mutations->prepare_code_finalization( 'en', 'it' );
				$this->db_var( 'SELECT RELEASE_LOCK(%s)', $lock );
				$finished = $this->finish_worker( $worker, 10.0 );
				$worker   = null;
				self::assertSame( 0, $finished['exit_code'], $finished['stdout'] . $finished['stderr'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads worker result file.
				self::assertSame( RuntimeException::class, file_get_contents( $result ) );
			} finally {
				$this->db_var( 'SELECT RELEASE_LOCK(%s)', $lock );
				if ( null !== $worker ) {
					$this->terminate_worker( $worker );
				}
			}
		};
		$this->without_test_transaction(
			function () use ( $lock, $run_worker ): void {
				self::assertSame( 1, (int) $this->db_var( 'SELECT GET_LOCK(%s, %d)', $lock, 1 ) );
				$this->with_temp_files( 2, $run_worker );
			},
			static fn(): array => array_map( 'delete_option', array( Test_Language_Runtime::OPTION, Option_Value_Repository::OPTION ) )
		);
	}

	public function test_final_verification_uses_authoritative_option_storage_when_cache_is_poisoned(): void {
		global $wpdb;
		update_option( Option_Value_Repository::OPTION, array( 'en' => array( 'blogname' => array( '' => 'English' ) ) ), false );
		$job_id = $this->runtime->controller->change_code( 'en', 'it' );
		$this->run_job( $job_id, 9 );
		$this->db_update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'en' => array( 'blogname' => array( '' => 'Late English' ) ) ) ) ), array( 'option_name' => Option_Value_Repository::OPTION ) );
		wp_cache_set( Option_Value_Repository::OPTION, array(), 'options' );
		$job = $this->runtime->runner->run( $job_id );
		self::assertFalse( $job->is_terminal(), wp_json_encode( $job->to_array() ) );
		self::assertNotNull( $this->languages->mutations->mutation( 'en' ) );
	}

	public function test_taxonomy_assignment_mapping_dual_reads_a_staged_target_membership(): void {
		global $wpdb;
		$source = $this->create_category();
		$target = $this->create_category();
		$this->seed_term_group( 'category', array_combine( array( 'de', 'en' ), array( $source->term_id, $target->term_id ) ) );
		$this->languages->mutations->plan_code_change( 'en', 'it' );
		$this->db_update( $wpdb->prefix . 'pwmlang_term_translations', array( 'language' => 'it' ), array( 'term_taxonomy_id' => $target->term_taxonomy_id ) );
		self::assertSame( array( $target->term_id ), ( new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ) )->map( array( 'category' => array( $source->term_id ) ), 'en' )['category'] );
	}

	public function test_every_translation_map_phase_exposes_only_the_old_public_canonical_code(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$this->seed_post_group( array( 'de' => $post_id ) );
		$this->languages->mutations->plan_code_change( 'de', 'it' );
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		foreach ( array( 'changing', 'finalizing' ) as $state ) {
			if ( 'finalizing' === $state ) {
				$this->languages->mutations->prepare_code_finalization( 'de', 'it' );
			}
			$this->db_update( $wpdb->prefix . 'pwmlang_post_translations', array( 'language' => 'it' ), array( 'post_id' => $post_id ) );
			( new Cache_Versions() )->bump( 'posts' );
			self::assertSame( array( array( 'de' => $post_id ), $post_id, $post_id, null ), array( $translations->get_map( $post_id )->translations(), $translations->get_translation( $post_id, 'de' ), $translations->get_translation( $post_id, 'it' ), $this->languages->catalog->get( 'it' ) ), $state );
		}
	}

	public function test_deletion_cancellation_is_rejected_after_a_side_effect_free_phase_boundary(): void {
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$job    = $this->runtime->runner->run( $job_id );
		self::assertSame( array( 1, 0 ), array( $job->payload()['phase'], $job->processed() ) );
		$this->expectException( DomainException::class );
		$this->runtime->controller->cancel( 'fr', $job_id );
	}

	public function test_delete_reassigns_content_detaches_group_conflicts_and_cleans_state_after_verification(): void {
		global $wpdb;
		$old_post         = self::factory()->post->create();
		$replacement_post = self::factory()->post->create();
		$this->seed_post_group( array_combine( array( 'fr', 'en' ), array( $old_post, $replacement_post ) ) );
		$this->seed_translation_row( 'post', 987654321, 'fr' );
		$this->seed_translation_row( 'term', 987654322, 'fr', 987654322 );
		update_option( Option_Value_Repository::OPTION, array( 'fr' => array( 'blogname' => array( '' => 'Français' ) ) ), false );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'pwmlang_admin_language', 'fr' );

		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		self::assertSame( array( false, true, false ), array( array_key_exists( 'fr', $this->languages->catalog->all( true ) ), $this->languages->availability->is_frozen( 'fr' ), $this->languages->availability->accepts_content_writes( 'fr' ) ) );
		$this->run_job( $job_id );
		self::assertNotNull( get_post( $old_post ), 'Language deletion must never delete content.' );
		self::assertSame( array( 'en', 0, 1, null, 'en', false, 0, 0 ), array( $this->db_col( $wpdb->posts, 'language', 'ID', $old_post ), (int) $this->db_col( $wpdb->prefix . 'pwmlang_post_translations', 'COUNT(*)', 'post_id', $old_post ), (int) $this->db_col( $wpdb->prefix . 'pwmlang_post_translations', 'COUNT(*)', 'post_id', $replacement_post ), $this->languages->catalog->get( 'fr' ), get_user_meta( $user_id, 'pwmlang_admin_language', true ), array_key_exists( 'fr', get_option( Option_Value_Repository::OPTION ) ), (int) $this->db_col( $wpdb->prefix . 'pwmlang_post_translations', 'COUNT(*)', 'post_id', 987654321 ), (int) $this->db_col( $wpdb->prefix . 'pwmlang_term_translations', 'COUNT(*)', 'term_taxonomy_id', 987654322 ) ), wp_json_encode( $this->store->get( $job_id )?->to_array() ) );
	}

	public function test_delete_to_default_detaches_an_occupied_term_slot_without_deleting_the_term(): void {
		global $wpdb;
		$old         = $this->create_category();
		$replacement = $this->create_category();
		$this->seed_term_group( 'category', array_combine( array( 'fr', 'de' ), array( $old->term_id, $replacement->term_id ) ) );
		$this->run_job( $this->runtime->controller->delete_language( 'fr', 'de' ) );
		self::assertInstanceOf( WP_Term::class, get_term( $old->term_id, 'category' ) );
		self::assertSame( array( 'de', 0, 'de' ), array( $this->db_col( $wpdb->terms, 'language', 'term_id', $old->term_id ), (int) $this->db_col( $wpdb->prefix . 'pwmlang_term_translations', 'COUNT(*)', 'term_taxonomy_id', $old->term_taxonomy_id ), $this->languages->catalog->default()?->code ) );
	}

	public function test_deletion_removes_a_term_membership_whose_taxonomy_identity_is_invalid_even_after_its_code_changed(): void {
		global $wpdb;
		$term      = $this->create_category();
		$unrelated = $this->create_category();
		$this->set_term_language( $term->term_id, 'category', 'fr' );
		$row_id = $this->seed_translation_row( 'term', $term->term_id, 'fr', $unrelated->term_taxonomy_id );
		$this->run_job( $this->runtime->controller->delete_language( 'fr', 'en' ) );
		self::assertSame( 0, (int) $this->db_col( $wpdb->prefix . 'pwmlang_term_translations', 'COUNT(*)', 'id', $row_id ) );
		self::assertInstanceOf( WP_Term::class, get_term( $term->term_id, 'category' ) );
		self::assertInstanceOf( WP_Term::class, get_term( $unrelated->term_id, 'category' ) );
	}

	/** @dataProvider route_collision_cases */
	public function test_deletion_suffixes_route_collisions_without_deleting_objects( string $kind, string $suffix, array $specs ): void {
		$fixtures = array();
		foreach ( $specs as list( $key, $post_type, $grouped ) ) {
			$slug   = $key . $suffix;
			$source = $this->create_slug_object( $kind, 'fr', $slug, $post_type );
			$target = $this->create_slug_object( $kind, 'en', $slug, $post_type );
			if ( $grouped ) {
				$pair = array_combine( array( 'fr', 'en' ), array( $source, $target ) );
				'post' === $kind ? $this->seed_post_group( $pair ) : $this->seed_term_group( 'category', $pair );
			}
			$fixtures[] = array( $key, $source, $target, $slug );
		}
		$this->run_job( $this->runtime->controller->delete_language( 'fr', 'en' ) );
		foreach ( $fixtures as list( $key, $source, $target, $slug ) ) {
			self::assertInstanceOf( 'post' === $kind ? WP_Post::class : WP_Term::class, 'post' === $kind ? get_post( $source ) : get_term( $source, 'category' ), $key );
			self::assertInstanceOf( 'post' === $kind ? WP_Post::class : WP_Term::class, 'post' === $kind ? get_post( $target ) : get_term( $target, 'category' ), $key );
			self::assertSame( array( $slug, $slug . '-2' ), array( $this->read_object_slug( $kind, $target ), $this->read_object_slug( $kind, $source ) ), $key );
		}
	}

	public static function route_collision_cases(): array {
		return array(
			array( 'post', '-route', array( array( 'grouped', 'post', true ), array( 'ungrouped', 'post', false ), array( 'attachment', 'attachment', true ) ) ),
			array( 'term', '-term', array( array( 'grouped', 'post', true ), array( 'ungrouped', 'post', false ) ) ),
		);
	}

	/** @dataProvider post_and_term_kinds */
	public function test_deletion_allocates_high_collision_suffix_with_bounded_query_count( string $kind ): void {
		$base      = 'post' === $kind ? 'crowded-post' : 'crowded-term';
		$source_id = $this->create_slug_object( $kind, 'fr', $base );
		for ( $suffix = 1; 25 >= $suffix; ++$suffix ) {
			$this->create_slug_object( $kind, 'en', 1 === $suffix ? $base : $base . '-' . $suffix );
		}
		$measured = $this->run_delete_collision_step( $kind );
		self::assertLessThan( 40, $measured['count'], 'Suffix allocation must not issue one query per occupied suffix.' );
		self::assertSame( $base . '-26', $this->read_object_slug( $kind, $source_id ) );
	}

	/** @dataProvider truncated_suffix_cases */
	public function test_deletion_recognizes_truncated_two_hundred_character_suffix_family( string $kind, bool $ansi_quotes ): void {
		global $wpdb;
		$slug      = str_repeat( 'post' === $kind ? 'p' : 't', 200 );
		$source_id = $this->create_slug_object( $kind, 'fr', $slug );
		foreach ( array( 1, 2, 9, 10 ) as $suffix ) {
			$this->create_slug_object( $kind, 'en', 1 === $suffix ? $slug : wp_truncate_slug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix );
		}
		$original_sql_mode = $ansi_quotes ? (string) $this->db_var( 'SELECT @@SESSION.sql_mode' ) : null;
		if ( null !== $original_sql_mode ) {
			$this->db_exec( $wpdb->prepare( 'SET SESSION sql_mode = %s', implode( ',', array_unique( array_merge( array_filter( explode( ',', $original_sql_mode ) ), array( 'ANSI_QUOTES' ) ) ) ) ) );
		}
		try {
			self::assertLessThan( 40, $this->run_delete_collision_step( $kind )['count'] );
			self::assertSame( wp_truncate_slug( $slug, 197 ) . '-11', $this->read_object_slug( $kind, $source_id ) );
		} finally {
			if ( null !== $original_sql_mode ) {
				$this->db_exec( $wpdb->prepare( 'SET SESSION sql_mode = %s', $original_sql_mode ) );
			}
		}
	}

	public static function post_and_term_kinds(): array {
		return array( array( 'post' ), array( 'term' ) );
	}

	public static function truncated_suffix_cases(): array {
		return array( array( 'post', false ), array( 'term', false ), array( 'post', true ), array( 'term', true ) );
	}

	public function test_frontend_collections_keep_old_canonical_context_while_rows_use_the_staged_alias(): void {
		global $wpdb;
		$modes     = Test_Service_Factory::modes();
		$activator = Test_Service_Factory::linked_activator( $this->languages, $this->store, modes: $modes );
		$runner    = new Job_Runner( $this->store, $wpdb );
		$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		$this->run_job( $activator->activate_post_type( 'post' ), null, $runner );
		$this->run_job( $activator->activate_taxonomy( 'category', true ), null, $runner );

		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$term       = $this->create_category();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->runtime->controller->change_code( 'de', 'it' );
		$this->expose_uncommitted_settings_to_test_services();
		$this->set_post_language( $post_id, 'it' );
		$this->set_term_language( $term->term_id, 'category', 'it' );
		$this->db_update( $wpdb->comments, array( 'language' => 'it' ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );
		wp_cache_set_comments_last_changed();

		$guard          = new Query_Guard();
		$resolver       = new Context_Resolver( fn( string $code ): bool => null !== $this->languages->catalog->get( $code ), fn(): string => $this->languages->catalog->default()?->code ?? '', $guard );
		$query_context  = new Language_Query_Context( $this->languages->catalog, $this->languages->availability, $resolver, new Scoped_Context( $resolver->resolve() ) );
		$post_filter    = new Post_Query_Filter( $modes, $query_context, $guard, $wpdb, $activator->coordination_repository(), new Hierarchical_Page_Resolver( $modes, $query_context, $wpdb ) );
		$term_filter    = new Term_Query_Filter( $modes, $query_context, $guard, $wpdb, $activator->coordination_repository(), new Authoritative_Relationship_Query_Authorization() );
		$comment_filter = new Comment_Query_Filter( $query_context, $guard, $wpdb, $modes );
		foreach ( array( $post_filter, $term_filter, $comment_filter ) as $filter ) {
			$filter->register_hooks();
		}
		try {
			$post_query     = new WP_Query( array_combine( array( 'post_type', 'post__in', 'post_status', 'language', 'posts_per_page' ), array( 'post', array( $post_id ), 'publish', 'de', -1 ) ) );
			$post_query_sql = $wpdb->last_query;
			$terms          = get_terms( array_combine( array( 'taxonomy', 'hide_empty', 'language' ), array( 'category', false, 'de' ) ) );
			$comments       = ( new WP_Comment_Query() )->query( array_combine( array( 'comment__in', 'language', 'fields' ), array( array( $comment_id ), 'de', 'ids' ) ) );
			self::assertContains( $post_id, wp_list_pluck( $post_query->posts, 'ID' ), $post_query_sql );
			self::assertContains( $term->term_id, wp_list_pluck( $terms, 'term_id' ) );
			self::assertContains( $comment_id, array_map( 'intval', $comments ), $wpdb->last_query );
			self::assertSame( array( true, false ), array( array_key_exists( 'de', $this->languages->catalog->all( true ) ), array_key_exists( 'it', $this->languages->catalog->all( true ) ) ) );
		} finally {
			foreach ( array( array( 'pre_get_posts', $post_filter, 'prepare_query', 1 ), array( 'posts_clauses', $post_filter, 'filter_clauses', 10 ), array( 'pre_get_terms', $term_filter, 'prepare_query', 1 ), array( 'terms_clauses', $term_filter, 'filter_clauses', 10 ), array( 'pre_get_comments', $comment_filter, 'prepare_query', 1 ), array( 'comments_clauses', $comment_filter, 'filter_clauses', 10 ), array( 'comment_feed_where', $comment_filter, 'filter_feed_where', 10 ) ) as list( $hook, $obj, $method, $prio ) ) {
				remove_filter( $hook, array( $obj, $method ), $prio );
			}
		}
	}

	private function create_category(): WP_Term {
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term );
		return $term;
	}

	private function assert_throws( string $class_name, callable $callback ): void {
		try {
			$callback();
			self::fail( 'Expected exception ' . $class_name . ' was not thrown.' );
		} catch ( Throwable $error ) {
			self::assertInstanceOf( $class_name, $error );
		}
	}

	private function pending_remap_meta( string $old_language, string $new_language ): array {
		return array_combine( array( 'operation_id', 'old_language', 'new_language', 'terms_done', 'comments_done' ), array( wp_generate_uuid4(), $old_language, $new_language, false, false ) );
	}

	private function run_delete_collision_step( string $kind ): array {
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		if ( 'term' === $kind ) {
			$this->runtime->runner->run( $job_id );
		}
		return $this->count_queries( fn(): Job => $this->runtime->runner->run( $job_id ) );
	}

	private function create_slug_object( string $kind, string $language, string $slug, string $post_type = 'post' ): int {
		global $wpdb;
		if ( 'post' === $kind ) {
			$post_id = self::factory()->post->create( array_combine( array( 'post_type', 'post_status' ), array( $post_type, 'attachment' === $post_type ? 'inherit' : 'publish' ) ) );
			$this->db_update( $wpdb->posts, array_combine( array( 'language', 'post_name' ), array( $language, $slug ) ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
			return $post_id;
		}
		$term = $this->create_category();
		$this->db_update( $wpdb->terms, array_combine( array( 'language', 'slug' ), array( $language, $slug ) ), array( 'term_id' => $term->term_id ) );
		clean_term_cache( $term->term_id, 'category' );
		return (int) $term->term_id;
	}

	private function read_object_slug( string $kind, int $object_id ): string {
		if ( 'post' === $kind ) {
			return (string) get_post_field( 'post_name', $object_id );
		}
		$term = get_term( $object_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $term );
		return $term->slug;
	}

	private function expose_uncommitted_settings_to_test_services(): void {
		array_map( static fn( string $k ): bool => wp_cache_delete( $k, 'options' ), array( Test_Language_Runtime::OPTION, 'alloptions', 'notoptions' ) );
		wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
		do_action( 'updated_option', Test_Language_Runtime::OPTION, $settings, $settings );
	}

	private function run_job( string $job_id, ?int $until_phase = null, ?Job_Runner $runner = null ): Job {
		$active = $runner ?? $this->runtime->runner;
		$limit  = null === $until_phase ? 200 : 100;
		for ( $attempt = 0; $limit > $attempt; ++$attempt ) {
			$job = $active->run( $job_id );
			if ( $job->is_terminal() || ( null !== $until_phase && $until_phase <= (int) ( $job->payload()['phase'] ?? 0 ) ) ) {
				return $job;
			}
		}
		self::fail( null === $until_phase ? 'The job did not reach a terminal state.' : 'The job did not reach the requested phase.' );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct test fixture and assertion DB helpers.
	private function seed_translation_row( string $kind, int $object_id, string $language, ?int $tt_id = null ): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$cols = 'post' === $kind ? array( 'group_id', 'post_id', 'language', 'created_at' ) : array( 'group_id', 'term_taxonomy_id', 'term_id', 'taxonomy', 'language', 'created_at' );
		$vals = 'post' === $kind ? array( wp_generate_uuid4(), $object_id, $language, $now ) : array( wp_generate_uuid4(), $tt_id ?? $object_id, $object_id, 'category', $language, $now );
		$wpdb->insert( $wpdb->prefix . ( 'post' === $kind ? 'pwmlang_post_translations' : 'pwmlang_term_translations' ), array_combine( $cols, $vals ) );
		return (int) $wpdb->insert_id;
	}

	private function db_col( string $table, string $column, string $id_col, int $id ): ?string {
		return $this->db_var( "SELECT {$column} FROM %i WHERE {$id_col} = %d", $table, $id );
	}

	private function db_var( string $sql, mixed ...$args ): ?string {
		global $wpdb;
		return $wpdb->get_var( array() === $args ? $sql : $wpdb->prepare( $sql, ...$args ) );
	}

	private function db_exec( string $sql ): void {
		global $wpdb;
		$wpdb->query( $sql );
	}

	private function db_update( string $table, array $data, array $where ): void {
		global $wpdb;
		$wpdb->update( $table, $data, $where );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
