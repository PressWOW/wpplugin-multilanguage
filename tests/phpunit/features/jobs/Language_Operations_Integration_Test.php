<?php
/**
 * Staged language-operation integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use PressWOW\MultiLanguage\Query\Post_Query_Filter;
use PressWOW\MultiLanguage\Query\Term_Query_Filter;
use PressWOW\MultiLanguage\Routing\Exact_Request_Path;
use PressWOW\MultiLanguage\Routing\Hierarchical_Page_Resolver;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;

/**
 * Verifies resumable code changes and deletion without deleting content.
 */
final class Language_Operations_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Job_Store $store;

	private Job_Test_Runtime $runtime;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Option_Value_Repository::OPTION );
		wp_cache_flush();

		$this->languages  = Test_Service_Factory::languages();
		$this->store      = Job_Store_Test_Factory::create();
		$this->runtime = Job_Runtime_Factory::create( $this->languages, $this->store );
		$this->add_language( 'de', true );
		$this->add_language( 'en' );
		$this->add_language( 'fr' );
	}

	public function test_code_change_is_resumable_and_keeps_old_code_canonical_until_atomic_finalization(): void {
		global $wpdb;

		$post_id    = self::factory()->post->create();
		$term       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$group      = wp_generate_uuid4();
		$term_group = wp_generate_uuid4();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $wpdb->posts, 'de', $post_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE term_id = %d', $wpdb->terms, 'de', $term->term_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE comment_ID = %d', $wpdb->comments, 'de', $comment_id ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $post_id,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_term_translations',
			array(
				'group_id'         => $term_group,
				'term_taxonomy_id' => $term->term_taxonomy_id,
				'term_id'          => $term->term_id,
				'taxonomy'         => 'category',
				'language'         => 'de',
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		update_option( Option_Value_Repository::OPTION, array( 'de' => array( 'blogname' => array( '' => 'Deutsch' ) ) ), false );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'pwmlang_admin_language', 'de' );
		$this->store->save( \PressWOW\MultiLanguage\Jobs\Job::create( 'synthetic', array( 'language' => 'de' ), 'synthetic-language-job' ) );

		$job_id = $this->runtime->controller->change_code( 'de', 'it' );
		self::assertTrue( $this->languages->is_frozen( 'de' ) );
		self::assertTrue( $this->languages->is_frozen( 'it' ) );
		self::assertSame( 'de', $this->languages->default()?->code );
		self::assertArrayHasKey( 'de', $this->languages->all( true ) );
		self::assertArrayNotHasKey( 'it', $this->languages->all( true ) );
		self::assertNull( $this->languages->get( 'it' ), 'Public registry reads keep the target hidden.' );
		self::assertNotNull( $this->languages->get_for_internal_read( 'it' ), 'Internal reads accept the reserved alias.' );
		self::assertTrue( $this->languages->accepts_content_writes( 'de' ), 'Old canonical writes continue during migration.' );
		self::assertFalse( $this->languages->accepts_content_writes( 'it' ), 'The reserved alias is read-only until finalization.' );

		$runner = $this->runtime->runner;
		add_filter( 'pwmlang_batch_size', static fn(): int => 1 );
		$first = $runner->run( $job_id );
		remove_all_filters( 'pwmlang_batch_size' );
		self::assertSame( 'pending', $first->status() );
		self::assertSame( 'de', $this->languages->default()?->code );
		$partial = $first;
		while ( 5 > (int) ( $partial->payload()['phase'] ?? 0 ) ) {
			$partial = $runner->run( $job_id );
		}
		$translations = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts(),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions()
		);
		self::assertSame( $post_id, $translations->get_translation( $post_id, 'it' ) );

		do {
			// Reconstruct every service to simulate process death between phases.
			$this->expose_uncommitted_settings_to_test_services();
			$this->languages  = Test_Service_Factory::languages();
			$this->store      = Job_Store_Test_Factory::create();
			$this->runtime = Job_Runtime_Factory::create( $this->languages, $this->store );
			$job              = $this->runtime->runner->run( $job_id );
		} while ( ! $job->is_terminal() );

		self::assertSame( 'complete', $job->status() );
		self::assertSame( 'it', $this->languages->default()?->code );
		self::assertNull( $this->languages->get( 'de' ) );
		self::assertSame( 'it', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
		self::assertSame( 'it', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $term->term_id ) ) );
		self::assertSame( 'it', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id ) ) );
		self::assertSame( 'it', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $post_id ) ) );
		self::assertSame( 'it', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE term_taxonomy_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $term->term_taxonomy_id ) ) );
		self::assertSame( 'it', get_user_meta( $user_id, 'pwmlang_admin_language', true ) );
		self::assertArrayHasKey( 'it', get_option( Option_Value_Repository::OPTION ) );
		self::assertArrayNotHasKey( 'de', get_option( Option_Value_Repository::OPTION ) );
		self::assertSame( 'it', $this->store->get( 'synthetic-language-job' )?->payload()['language'] );
	}

	public function test_code_change_can_be_cancelled_by_repeat_safe_inverse_batches(): void {
		global $wpdb;

		$posts = self::factory()->post->create_many( 3 );
		foreach ( $posts as $post_id ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $wpdb->posts, 'de', $post_id ) );
		}
		$job_id = $this->runtime->controller->change_code( 'de', 'it' );
		add_filter( 'pwmlang_batch_size', static fn(): int => 1 );
		$this->runtime->runner->run( $job_id );
		remove_all_filters( 'pwmlang_batch_size' );

		$this->runtime->controller->cancel( 'de', $job_id );
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $this->runtime->runner->run( $job_id )->is_terminal() ) {
				break;
			}
		}

		self::assertNull( $this->languages->mutation( 'de' ) );
		foreach ( $posts as $post_id ) {
			self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) );
		}
		self::assertSame( 'de', $this->languages->default()?->code );
		self::assertNull( $this->languages->get( 'it' ) );
	}

	public function test_cancellation_cannot_race_a_runner_and_rereads_progress_after_the_job_lease(): void {
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$lease  = Option_Lease::acquire( Job_Runner::lock_name( $job_id ), Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $lease );

		try {
			try {
				$this->runtime->controller->cancel( 'fr', $job_id );
				self::fail( 'Cancellation must not change direction while the runner owns the job.' );
			} catch ( DomainException ) {
				self::assertSame( 'deleting', $this->languages->mutation( 'fr' )['state'] ?? null );
			}

			$current = $this->store->get( $job_id );
			self::assertNotNull( $current );
			$this->store->save(
				$current->start()->advance_with_payload(
					array_merge( $current->payload(), array( 'phase' => 1 ) ),
					1,
					1,
					array(),
					false,
					1
				)
			);
		} finally {
			$lease?->release();
		}

		$this->expectException( DomainException::class );
		$this->runtime->controller->cancel( 'fr', $job_id );
	}

	public function test_code_change_migrates_and_inverse_cancellation_restores_pending_remapping_codes(): void {
		$post_id = self::factory()->post->create();
		$pending = array(
			'operation_id'  => wp_generate_uuid4(),
			'old_language'  => 'de',
			'new_language'  => 'en',
			'terms_done'    => false,
			'comments_done' => false,
		);
		update_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, $pending );
		$job_id = $this->runtime->controller->change_code( 'de', 'it' );
		$job    = $this->run_until_payload_phase( $job_id, 6 );
		$migrated = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( 'it', $migrated['old_language'] ?? null );
		self::assertSame( 'en', $migrated['new_language'] ?? null );

		$this->runtime->controller->cancel( 'de', $job_id );
		$this->run_to_terminal( $job_id );
		$restored = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( 'de', $restored['old_language'] ?? null, wp_json_encode( $job->to_array() ) );
		self::assertSame( 'en', $restored['new_language'] ?? null );
	}

	public function test_deletion_migrates_pending_remapping_codes_before_finalization(): void {
		$post_id = self::factory()->post->create();
		update_post_meta(
			$post_id,
			Pending_Remapping_Migrator::META_KEY,
			array(
				'operation_id'  => wp_generate_uuid4(),
				'old_language'  => 'fr',
				'new_language'  => 'de',
				'terms_done'    => false,
				'comments_done' => false,
			)
		);

		$job = $this->run_to_terminal( $this->runtime->controller->delete_language( 'fr', 'en' ) );
		$pending = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );

		self::assertSame( 'complete', $job->status(), wp_json_encode( $job->to_array() ) );
		self::assertSame( 'en', $pending['old_language'] ?? null );
		self::assertSame( 'de', $pending['new_language'] ?? null );
	}

	public function test_code_change_retries_a_pending_remap_owned_by_another_runner_before_finalization(): void {
		$post_id = self::factory()->post->create();
		update_post_meta(
			$post_id,
			Pending_Remapping_Migrator::META_KEY,
			array(
				'operation_id'  => wp_generate_uuid4(),
				'old_language'  => 'de',
				'new_language'  => 'en',
				'terms_done'    => false,
				'comments_done' => false,
			)
		);
		$lease = Option_Lease::acquire(
			Pending_Remapping_Runner::lease_name( $post_id ),
			Pending_Remapping_Runner::LEASE_TTL,
			Test_Service_Factory::database()
		);
		self::assertNotNull( $lease );
		$job_id = $this->runtime->controller->change_code( 'de', 'it' );

		try {
			for ( $attempt = 0; 20 > $attempt; ++$attempt ) {
				$job = $this->runtime->runner->run( $job_id );
			}
			self::assertFalse( $job->is_terminal(), wp_json_encode( $job->to_array() ) );
			self::assertNotNull( $this->languages->mutation( 'de' ) );
		} finally {
			$lease?->release();
		}

		$job     = $this->run_to_terminal( $job_id );
		$pending = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( 'complete', $job->status(), wp_json_encode( $job->to_array() ) );
		self::assertSame( 'it', $pending['old_language'] ?? null );
	}

	public function test_deletion_retries_a_pending_remap_owned_by_another_runner_before_finalization(): void {
		$post_id = self::factory()->post->create();
		update_post_meta(
			$post_id,
			Pending_Remapping_Migrator::META_KEY,
			array(
				'operation_id'  => wp_generate_uuid4(),
				'old_language'  => 'fr',
				'new_language'  => 'de',
				'terms_done'    => false,
				'comments_done' => false,
			)
		);
		$lease = Option_Lease::acquire(
			Pending_Remapping_Runner::lease_name( $post_id ),
			Pending_Remapping_Runner::LEASE_TTL,
			Test_Service_Factory::database()
		);
		self::assertNotNull( $lease );
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );

		try {
			for ( $attempt = 0; 20 > $attempt; ++$attempt ) {
				$job = $this->runtime->runner->run( $job_id );
			}
			self::assertFalse( $job->is_terminal(), wp_json_encode( $job->to_array() ) );
			self::assertSame( 0, $job->failed() );
			self::assertNotNull( $this->languages->mutation( 'fr' ) );
		} finally {
			$lease?->release();
		}

		$job     = $this->run_to_terminal( $job_id );
		$pending = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertSame( 'complete', $job->status(), wp_json_encode( $job->to_array() ) );
		self::assertSame( 'en', $pending['old_language'] ?? null );
	}

	public function test_final_verification_freezes_canonical_writes_but_keeps_both_storage_codes_readable(): void {
		$this->languages->plan_code_change( 'en', 'it' );
		self::assertTrue( $this->languages->accepts_content_writes( 'en' ) );

		$this->languages->prepare_code_finalization( 'en', 'it' );

		self::assertFalse( $this->languages->accepts_content_writes( 'en' ) );
		self::assertSame( array( 'en', 'it' ), $this->languages->storage_codes( 'en' ) );
		self::assertSame( 'it', $this->languages->get_for_internal_read( 'it' )?->code );
		self::assertArrayHasKey( 'en', $this->languages->all( true ) );
		self::assertArrayNotHasKey( 'it', $this->languages->all( true ) );
	}

	public function test_option_writer_rechecks_canonical_availability_inside_the_shared_barrier(): void {
		$values = Explicit_Dependency_Test_Factory::option_values( null, null, null, null, $this->languages->availability );
		$this->languages->plan_code_change( 'en', 'it' );
		try {
			$values->write( 'it', 'blogname', '', 'Reserved alias' );
			self::fail( 'A reserved target alias must never gain write permission by canonicalization.' );
		} catch ( RuntimeException ) {
			self::assertTrue( $values->write( 'en', 'blogname', '', 'English' ) );
		}
		$this->languages->prepare_code_finalization( 'en', 'it' );

		$this->expectException( RuntimeException::class );
		$values->write( 'en', 'blogname', '', 'Late write' );
	}

	public function test_two_connection_stale_writer_waits_for_finalization_then_rejects(): void {
		global $wpdb;

		$this->languages->plan_code_change( 'en', 'it' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		$lock = 'pwmlang_language_mutation_barrier';
		self::assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 1 ) ) );
		$directory = sys_get_temp_dir() . '/pwmlang-barrier-' . wp_generate_uuid4();
		self::assertTrue( mkdir( $directory ) );
		$trigger = $directory . '/trigger';
		$result  = $directory . '/result';
		$pipes   = array();
		$process = proc_open(
			array(
				...pwmlang_php_worker_prefix(),
				dirname( __DIR__, 3 ) . '/helpers/stale-option-writer-worker.php',
				ABSPATH,
				dirname( __DIR__, 4 ),
				'en',
				$wpdb->prefix,
				$trigger,
				$result,
			),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		try {
			touch( $trigger );
			usleep( 100000 );
			self::assertFileDoesNotExist( $result );
			$this->languages->prepare_code_finalization( 'en', 'it' );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			self::assertSame( 0, proc_close( $process ), $stdout . $stderr );
			$process = null;
			self::assertSame( RuntimeException::class, file_get_contents( $result ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $trigger, $result ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( $directory );
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Option_Value_Repository::OPTION );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			wp_cache_flush();
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_final_verification_uses_authoritative_option_storage_when_cache_is_poisoned(): void {
		global $wpdb;

		update_option( Option_Value_Repository::OPTION, array( 'en' => array( 'blogname' => array( '' => 'English' ) ) ), false );
		$job_id = $this->runtime->controller->change_code( 'en', 'it' );
		$job    = $this->run_until_payload_phase( $job_id, 9 );
		$values = array( 'en' => array( 'blogname' => array( '' => 'Late English' ) ) );
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $values ) ),
			array( 'option_name' => Option_Value_Repository::OPTION )
		);
		wp_cache_set( Option_Value_Repository::OPTION, array(), 'options' );

		$job = $this->runtime->runner->run( $job_id );

		self::assertFalse( $job->is_terminal(), wp_json_encode( $job->to_array() ) );
		self::assertNotNull( $this->languages->mutation( 'en' ) );
	}

	public function test_taxonomy_assignment_mapping_dual_reads_a_staged_target_membership(): void {
		global $wpdb;

		$source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$group  = wp_generate_uuid4();
		foreach ( array( $source->term_taxonomy_id => 'de', $target->term_taxonomy_id => 'en' ) as $tt_id => $code ) {
			$term_id = $tt_id === $source->term_taxonomy_id ? $source->term_id : $target->term_id;
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id'         => $group,
					'term_taxonomy_id' => $tt_id,
					'term_id'          => $term_id,
					'taxonomy'         => 'category',
					'language'         => $code,
					'created_at'       => current_time( 'mysql', true ),
				)
			);
		}
		$this->languages->plan_code_change( 'en', 'it' );
		$wpdb->update(
			$wpdb->prefix . 'pwmlang_term_translations',
			array( 'language' => 'it' ),
			array( 'term_taxonomy_id' => $target->term_taxonomy_id )
		);
		$mapped = ( new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ) )->map(
			array( 'category' => array( $source->term_id ) ),
			'en'
		);

		self::assertSame( array( $target->term_id ), $mapped['category'] );
	}

	public function test_every_translation_map_phase_exposes_only_the_old_public_canonical_code(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$group   = wp_generate_uuid4();
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => $group,
				'post_id'    => $post_id,
				'language'   => 'de',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$this->languages->plan_code_change( 'de', 'it' );
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );

		foreach ( array( 'changing', 'finalizing' ) as $state ) {
			if ( 'finalizing' === $state ) {
				$this->languages->prepare_code_finalization( 'de', 'it' );
			}
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE post_id = %d',
					$wpdb->prefix . 'pwmlang_post_translations',
					'it',
					$post_id
				)
			);
			( new Cache_Versions() )->bump( 'posts' );
			$map = $translations->get_map( $post_id )->translations();
			self::assertSame( array( 'de' => $post_id ), $map, $state );
			self::assertSame( $post_id, $translations->get_translation( $post_id, 'de' ), $state );
			self::assertSame( $post_id, $translations->get_translation( $post_id, 'it' ), $state );
			self::assertNull( $this->languages->get( 'it' ), $state );
		}
	}

	public function test_deletion_cancellation_is_rejected_after_a_side_effect_free_phase_boundary(): void {
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$job    = $this->runtime->runner->run( $job_id );

		self::assertSame( 1, $job->payload()['phase'] );
		self::assertSame( 0, $job->processed() );
		$this->expectException( DomainException::class );
		$this->runtime->controller->cancel( 'fr', $job_id );
	}

	public function test_delete_reassigns_content_detaches_group_conflicts_and_cleans_state_after_verification(): void {
		global $wpdb;

		$old_post         = self::factory()->post->create();
		$replacement_post = self::factory()->post->create();
		$group            = wp_generate_uuid4();
		$orphan_post      = 987654321;
		$orphan_term      = 987654322;
		foreach ( array(
			$old_post         => 'fr',
			$replacement_post => 'en',
		) as $post_id => $code ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $wpdb->posts, $code, $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group,
					'post_id'    => $post_id,
					'language'   => $code,
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => wp_generate_uuid4(),
				'post_id'    => $orphan_post,
				'language'   => 'fr',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_term_translations',
			array(
				'group_id'         => wp_generate_uuid4(),
				'term_taxonomy_id' => $orphan_term,
				'term_id'          => $orphan_term,
				'taxonomy'         => 'category',
				'language'         => 'fr',
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		update_option( Option_Value_Repository::OPTION, array( 'fr' => array( 'blogname' => array( '' => 'Français' ) ) ), false );
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, 'pwmlang_admin_language', 'fr' );

		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		self::assertArrayNotHasKey( 'fr', $this->languages->all( true ) );
		self::assertTrue( $this->languages->is_frozen( 'fr' ) );
		self::assertFalse( $this->languages->accepts_content_writes( 'fr' ) );

		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $this->runtime->runner->run( $job_id )->is_terminal() ) {
				break;
			}
		}

		self::assertNotNull( get_post( $old_post ), 'Language deletion must never delete content.' );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $old_post ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $old_post ) ) );
		self::assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $replacement_post ) ) );
		self::assertNull( $this->languages->get( 'fr' ), wp_json_encode( $this->store->get( $job_id )?->to_array() ) );
		self::assertSame( 'en', get_user_meta( $user_id, 'pwmlang_admin_language', true ) );
		self::assertArrayNotHasKey( 'fr', get_option( Option_Value_Repository::OPTION ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $orphan_post ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_taxonomy_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $orphan_term ) ) );
	}

	public function test_delete_to_default_detaches_an_occupied_term_slot_without_deleting_the_term(): void {
		global $wpdb;

		$old         = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$replacement = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$group       = wp_generate_uuid4();
		foreach ( array( array( $old, 'fr' ), array( $replacement, 'de' ) ) as list( $term, $code ) ) {
			$wpdb->update( $wpdb->terms, array( 'language' => $code ), array( 'term_id' => $term->term_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id'         => $group,
					'term_taxonomy_id' => $term->term_taxonomy_id,
					'term_id'          => $term->term_id,
					'taxonomy'         => 'category',
					'language'         => $code,
					'created_at'       => current_time( 'mysql', true ),
				)
			);
		}

		$job_id = $this->runtime->controller->delete_language( 'fr', 'de' );
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $this->runtime->runner->run( $job_id )->is_terminal() ) {
				break;
			}
		}

		self::assertInstanceOf( WP_Term::class, get_term( $old->term_id, 'category' ) );
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $old->term_id ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_taxonomy_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $old->term_taxonomy_id ) ) );
		self::assertSame( 'de', $this->languages->default()?->code );
	}

	public function test_deletion_removes_a_term_membership_whose_taxonomy_identity_is_invalid_even_after_its_code_changed(): void {
		global $wpdb;

		$term      = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$unrelated = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $term->term_id ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_term_translations',
			array(
				'group_id'         => wp_generate_uuid4(),
				'term_taxonomy_id' => $unrelated->term_taxonomy_id,
				'term_id'          => $term->term_id,
				'taxonomy'         => 'category',
				'language'         => 'fr',
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		$row_id = (int) $wpdb->insert_id;

		$this->run_to_terminal( $this->runtime->controller->delete_language( 'fr', 'en' ) );

		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d', $wpdb->prefix . 'pwmlang_term_translations', $row_id ) ) );
		self::assertInstanceOf( WP_Term::class, get_term( $term->term_id, 'category' ) );
		self::assertInstanceOf( WP_Term::class, get_term( $unrelated->term_id, 'category' ) );
	}

	public function test_deletion_suffixes_grouped_ungrouped_and_attachment_route_collisions_without_deleting_posts(): void {
		global $wpdb;

		$fixtures = array();
		foreach (
			array(
				'grouped'    => array( 'post_type' => 'post', 'grouped' => true ),
				'ungrouped'  => array( 'post_type' => 'post', 'grouped' => false ),
				'attachment' => array( 'post_type' => 'attachment', 'grouped' => true ),
			) as $key => $configuration
		) {
			$source = self::factory()->post->create(
				array(
					'post_type'   => $configuration['post_type'],
					'post_status' => 'attachment' === $configuration['post_type'] ? 'inherit' : 'publish',
					'post_name'   => $key . '-route',
				)
			);
			$target = self::factory()->post->create(
				array(
					'post_type'   => $configuration['post_type'],
					'post_status' => 'attachment' === $configuration['post_type'] ? 'inherit' : 'publish',
					'post_name'   => $key . '-route',
				)
			);
			$wpdb->update( $wpdb->posts, array( 'language' => 'fr', 'post_name' => $key . '-route' ), array( 'ID' => $source ) );
			$wpdb->update( $wpdb->posts, array( 'language' => 'en', 'post_name' => $key . '-route' ), array( 'ID' => $target ) );
			if ( $configuration['grouped'] ) {
				$group = wp_generate_uuid4();
				foreach ( array( $source => 'fr', $target => 'en' ) as $post_id => $code ) {
					$wpdb->insert(
						$wpdb->prefix . 'pwmlang_post_translations',
						array(
							'group_id'   => $group,
							'post_id'    => $post_id,
							'language'   => $code,
							'created_at' => current_time( 'mysql', true ),
						)
					);
				}
			}
			$fixtures[ $key ] = array( $source, $target );
		}

		$this->run_to_terminal( $this->runtime->controller->delete_language( 'fr', 'en' ) );

		foreach ( $fixtures as $key => list( $source, $target ) ) {
			self::assertNotNull( get_post( $source ), $key );
			self::assertNotNull( get_post( $target ), $key );
			self::assertSame( $key . '-route', get_post_field( 'post_name', $target ), $key );
			self::assertSame( $key . '-route-2', get_post_field( 'post_name', $source ), $key );
		}
	}

	public function test_deletion_suffixes_grouped_and_ungrouped_term_route_collisions_without_deleting_terms(): void {
		global $wpdb;

		$fixtures = array();
		foreach ( array( 'grouped' => true, 'ungrouped' => false ) as $key => $grouped ) {
			$source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category', 'slug' => $key . '-term' ) );
			$target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category', 'slug' => $key . '-target' ) );
			$wpdb->update( $wpdb->terms, array( 'language' => 'fr', 'slug' => $key . '-term' ), array( 'term_id' => $source->term_id ) );
			$wpdb->update( $wpdb->terms, array( 'language' => 'en', 'slug' => $key . '-term' ), array( 'term_id' => $target->term_id ) );
			if ( $grouped ) {
				$group = wp_generate_uuid4();
				foreach ( array( array( $source, 'fr' ), array( $target, 'en' ) ) as list( $term, $code ) ) {
					$wpdb->insert(
						$wpdb->prefix . 'pwmlang_term_translations',
						array(
							'group_id'         => $group,
							'term_taxonomy_id' => $term->term_taxonomy_id,
							'term_id'          => $term->term_id,
							'taxonomy'         => 'category',
							'language'         => $code,
							'created_at'       => current_time( 'mysql', true ),
						)
					);
				}
			}
			$fixtures[ $key ] = array( $source, $target );
		}

		$this->run_to_terminal( $this->runtime->controller->delete_language( 'fr', 'en' ) );

		foreach ( $fixtures as $key => list( $source, $target ) ) {
			self::assertInstanceOf( WP_Term::class, get_term( $source->term_id, 'category' ), $key );
			self::assertInstanceOf( WP_Term::class, get_term( $target->term_id, 'category' ), $key );
			self::assertSame( $key . '-term', get_term( $target->term_id, 'category' )->slug, $key );
			self::assertSame( $key . '-term-2', get_term( $source->term_id, 'category' )->slug, $key );
		}
	}

	public function test_post_deletion_allocates_a_high_collision_suffix_with_a_bounded_query_count(): void {
		global $wpdb;

		$source = self::factory()->post->create( array( 'post_name' => 'crowded-post' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr', 'post_name' => 'crowded-post' ), array( 'ID' => $source ) );
		for ( $suffix = 1; 60 >= $suffix; ++$suffix ) {
			$target = self::factory()->post->create();
			$slug   = 1 === $suffix ? 'crowded-post' : 'crowded-post-' . $suffix;
			$wpdb->update( $wpdb->posts, array( 'language' => 'en', 'post_name' => $slug ), array( 'ID' => $target ) );
		}
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );

		$before = $wpdb->num_queries;
		$this->runtime->runner->run( $job_id );
		$queries = $wpdb->num_queries - $before;

		self::assertLessThan( 40, $queries, 'Suffix allocation must not issue one query per occupied suffix.' );
		self::assertSame( 'crowded-post-61', get_post_field( 'post_name', $source ) );
	}

	public function test_term_deletion_allocates_a_high_collision_suffix_with_a_bounded_query_count(): void {
		global $wpdb;

		$source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category', 'slug' => 'crowded-term' ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr', 'slug' => 'crowded-term' ), array( 'term_id' => $source->term_id ) );
		for ( $suffix = 1; 60 >= $suffix; ++$suffix ) {
			$target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$slug   = 1 === $suffix ? 'crowded-term' : 'crowded-term-' . $suffix;
			$wpdb->update( $wpdb->terms, array( 'language' => 'en', 'slug' => $slug ), array( 'term_id' => $target->term_id ) );
		}
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$this->runtime->runner->run( $job_id );

		$before = $wpdb->num_queries;
		$this->runtime->runner->run( $job_id );
		$queries = $wpdb->num_queries - $before;

		self::assertLessThan( 40, $queries, 'Suffix allocation must not issue one query per occupied suffix.' );
		self::assertSame( 'crowded-term-61', get_term( $source->term_id, 'category' )->slug );
	}

	public function test_post_deletion_recognizes_a_truncated_two_hundred_character_suffix_family_in_one_query(): void {
		global $wpdb;

		$slug   = str_repeat( 'p', 200 );
		$source = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr', 'post_name' => $slug ), array( 'ID' => $source ) );
		foreach ( array( 1, 2, 9, 10 ) as $suffix ) {
			$target    = self::factory()->post->create();
			$candidate = 1 === $suffix
				? $slug
				: wp_truncate_slug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			$wpdb->update( $wpdb->posts, array( 'language' => 'en', 'post_name' => $candidate ), array( 'ID' => $target ) );
		}
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );

		$before = $wpdb->num_queries;
		$this->runtime->runner->run( $job_id );
		$queries = $wpdb->num_queries - $before;

		self::assertLessThan( 40, $queries );
		self::assertSame(
			wp_truncate_slug( $slug, 197 ) . '-11',
			get_post_field( 'post_name', $source )
		);
	}

	public function test_term_deletion_recognizes_a_truncated_two_hundred_character_suffix_family_in_one_query(): void {
		global $wpdb;

		$slug   = str_repeat( 't', 200 );
		$source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr', 'slug' => $slug ), array( 'term_id' => $source->term_id ) );
		foreach ( array( 1, 2, 9, 10 ) as $suffix ) {
			$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$candidate = 1 === $suffix
				? $slug
				: wp_truncate_slug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			$wpdb->update( $wpdb->terms, array( 'language' => 'en', 'slug' => $candidate ), array( 'term_id' => $target->term_id ) );
		}
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
		$this->runtime->runner->run( $job_id );

		$before = $wpdb->num_queries;
		$this->runtime->runner->run( $job_id );
		$queries = $wpdb->num_queries - $before;

		self::assertLessThan( 40, $queries );
		self::assertSame(
			wp_truncate_slug( $slug, 197 ) . '-11',
			get_term( $source->term_id, 'category' )->slug
		);
	}

	public function test_truncated_post_and_term_suffix_allocation_supports_ansi_quotes_sql_mode(): void {
		global $wpdb;

		$post_slug   = str_repeat( 'a', 200 );
		$post_source = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr', 'post_name' => $post_slug ), array( 'ID' => $post_source ) );
		$term_slug   = str_repeat( 'b', 200 );
		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr', 'slug' => $term_slug ), array( 'term_id' => $term_source->term_id ) );

		foreach ( array( 1, 2, 9, 10 ) as $suffix ) {
			$post_target    = self::factory()->post->create();
			$post_candidate = 1 === $suffix
				? $post_slug
				: wp_truncate_slug( $post_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			$wpdb->update( $wpdb->posts, array( 'language' => 'en', 'post_name' => $post_candidate ), array( 'ID' => $post_target ) );

			$term_target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$term_candidate = 1 === $suffix
				? $term_slug
				: wp_truncate_slug( $term_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			$wpdb->update( $wpdb->terms, array( 'language' => 'en', 'slug' => $term_candidate ), array( 'term_id' => $term_target->term_id ) );
		}

		$original_sql_mode = (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$sql_modes         = array_filter( explode( ',', $original_sql_mode ) );
		if ( ! in_array( 'ANSI_QUOTES', $sql_modes, true ) ) {
			$sql_modes[] = 'ANSI_QUOTES';
		}
		$set_sql_mode = $wpdb->prepare( 'SET SESSION sql_mode = %s', implode( ',', $sql_modes ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$wpdb->query( $set_sql_mode );

		try {
			$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );
			for ( $attempt = 0; 20 > $attempt; ++$attempt ) {
				if ( $this->runtime->runner->run( $job_id )->is_terminal() ) {
					break;
				}
			}

			self::assertSame( wp_truncate_slug( $post_slug, 197 ) . '-11', get_post_field( 'post_name', $post_source ) );
			self::assertSame( wp_truncate_slug( $term_slug, 197 ) . '-11', get_term( $term_source->term_id, 'category' )->slug );
		} finally {
			$restore_sql_mode = $wpdb->prepare( 'SET SESSION sql_mode = %s', $original_sql_mode );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$wpdb->query( $restore_sql_mode );
		}
	}

	public function test_deletion_retries_leased_queued_payload_cleanup_instead_of_quarantining_final_verification(): void {
		$queued = \PressWOW\MultiLanguage\Jobs\Job::create( 'synthetic', array( 'language' => 'fr' ), 'leased-delete-reference' );
		$this->store->save( $queued );
		$lease = Option_Lease::acquire( Job_Runner::lock_name( $queued->id() ), Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $lease );
		$job_id = $this->runtime->controller->delete_language( 'fr', 'en' );

		try {
			for ( $attempt = 0; 20 > $attempt; ++$attempt ) {
				$job = $this->runtime->runner->run( $job_id );
			}
			self::assertFalse( $job->is_terminal(), wp_json_encode( $job->to_array() ) );
			self::assertSame( 0, $job->failed() );
		} finally {
			$lease?->release();
		}

		$job = $this->run_to_terminal( $job_id );
		self::assertSame( 'complete', $job->status(), wp_json_encode( $job->to_array() ) );
		self::assertSame( 'en', $this->store->get( $queued->id() )?->payload()['language'] );
	}

	public function test_frontend_collections_keep_old_canonical_context_while_rows_use_the_staged_alias(): void {
		global $wpdb;

		$modes     = Test_Service_Factory::modes();
		$activator = Test_Service_Factory::linked_activator( $this->languages, $this->store, modes: $modes );
		$post_job  = $activator->activate_post_type( 'post' );
		$term_job  = $activator->activate_taxonomy( 'category', true );
		$runner   = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		foreach ( array( $post_job, $term_job ) as $job_id ) {
			for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
				if ( $runner->run( $job_id )->is_terminal() ) {
					break;
				}
			}
		}

		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$term       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->runtime->controller->change_code( 'de', 'it' );
		$this->expose_uncommitted_settings_to_test_services();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $wpdb->posts, 'it', $post_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE term_id = %d', $wpdb->terms, 'it', $term->term_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE comment_ID = %d', $wpdb->comments, 'it', $comment_id ) );
		clean_post_cache( $post_id );
		clean_term_cache( $term->term_id, 'category' );
		clean_comment_cache( $comment_id );
		wp_cache_set_comments_last_changed();

		$guard         = new Query_Guard();
		$resolver      = new Context_Resolver(
			fn( string $code ): bool => null !== $this->languages->get( $code ),
			fn(): string => $this->languages->default()?->code ?? '',
			$guard
		);
		$query_context = new Language_Query_Context(
			$this->languages->catalog,
			$this->languages->availability,
			$resolver,
			new Scoped_Context( $resolver->resolve() )
		);
		( new Post_Query_Filter(
			$modes,
			$query_context,
			$guard,
			$wpdb,
			$activator->coordination_repository(),
			new Hierarchical_Page_Resolver( $modes, $query_context, $wpdb ),
			null,
			new Exact_Request_Path()
		) )->register_hooks();
		( new Term_Query_Filter( $modes, $query_context, $guard, $wpdb, $activator->coordination_repository(), new \PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization() ) )->register_hooks();
		( new Comment_Query_Filter(
			$query_context,
			$guard,
			$wpdb,
			$modes
		) )->register_hooks();

		$post_query = new WP_Query(
			array(
				'post_type'      => 'post',
				'post__in'       => array( $post_id ),
				'post_status'    => 'publish',
				'language'       => 'de',
				'posts_per_page' => -1,
			)
		);
		$post_query_sql = $wpdb->last_query;
		$terms      = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'language'   => 'de',
			)
		);
		$comments   = ( new WP_Comment_Query() )->query(
			array(
				'comment__in' => array( $comment_id ),
				'language'    => 'de',
				'fields'      => 'ids',
			)
		);

		self::assertContains( $post_id, wp_list_pluck( $post_query->posts, 'ID' ), $post_query_sql );
		self::assertContains( $term->term_id, wp_list_pluck( $terms, 'term_id' ) );
		self::assertContains( $comment_id, array_map( 'intval', $comments ), $wpdb->last_query );
		self::assertArrayHasKey( 'de', $this->languages->all( true ) );
		self::assertArrayNotHasKey( 'it', $this->languages->all( true ) );
	}

	private function add_language( string $code, bool $select_default = false ): void {
		$this->languages->add(
			array(
				'code'        => $code,
				'locale'      => $code . '_' . strtoupper( $code ),
				'name'        => strtoupper( $code ),
				'native_name' => strtoupper( $code ),
				'direction'   => 'ltr',
				'position'    => count( $this->languages->all() ),
				'active'      => true,
				'flag'        => '',
			)
		);
		if ( $select_default ) {
			$this->languages->set_default( $code );
		}
	}

	private function expose_uncommitted_settings_to_test_services(): void {
		// WP_UnitTestCase owns an outer transaction that a real request would have committed.
		wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		do_action( 'updated_option', Test_Language_Runtime::OPTION, $settings, $settings );
	}

	private function run_until_payload_phase( string $job_id, int $phase ): \PressWOW\MultiLanguage\Jobs\Job {
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			$job = $this->runtime->runner->run( $job_id );
			if ( $phase <= (int) ( $job->payload()['phase'] ?? 0 ) || $job->is_terminal() ) {
				return $job;
			}
		}

		self::fail( 'The job did not reach the requested phase.' );
	}

	private function run_to_terminal( string $job_id ): \PressWOW\MultiLanguage\Jobs\Job {
		for ( $attempt = 0; 200 > $attempt; ++$attempt ) {
			$job = $this->runtime->runner->run( $job_id );
			if ( $job->is_terminal() ) {
				return $job;
			}
		}

		self::fail( 'The job did not reach a terminal state.' );
	}
}
