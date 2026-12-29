<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;

final class Job_Runner_Integration_Test extends Integration_Test_Case {

	public function test_adding_or_reactivating_a_language_clones_missing_attachment_records_idempotently(): void {
		global $wpdb;
		list( $languages, $store ) = $this->boot_runtime( array( 'de' ) );
		$modes                     = Test_Service_Factory::modes();
		$activator                 = Test_Service_Factory::linked_activator( $languages, $store, modes: $modes );
		$type_runner               = new Job_Runner( $store, $wpdb );
		$type_runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		$this->run_to_terminal( $type_runner, $activator->activate_post_type( 'attachment' ) );

		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$translator   = Explicit_Dependency_Test_Factory::attachment_translator( $modes, $languages->catalog, $languages->availability, $translations, new Post_Language_Lifecycle( $modes, $languages->catalog, $languages->availability, $wpdb, new Language_Mutation_Barrier( $wpdb ) ), Explicit_Dependency_Test_Factory::attachment_metadata( $translations ), $wpdb );
		$upload       = wp_upload_bits( 'language-job.txt', null, 'shared file' );
		$attachment   = wp_insert_attachment( array_combine( array( 'post_title', 'post_status', 'post_mime_type' ), array( 'Shared', 'inherit', 'text/plain' ) ), $upload['file'] );
		update_attached_file( $attachment, $upload['file'] );
		$translator->ensure_translations( $attachment );

		$runtime = Job_Runtime_Factory::create( $languages, $store, $modes, $translator );
		$runtime->controller->register_hooks();
		$runtime->scheduler->register_hooks();
		try {
			$languages->commands->add( self::language( 'en', position: 2 ) );
			$job_id = $this->find_active_attachment_job( $store, 'en' )?->id();
			self::assertNotNull( $job_id, 'The real settings update hook must reserve the attachment job.' );
			self::assertSame( $job_id, $runtime->scheduler->schedule( 'en' ) );
			$this->run_to_terminal( $runtime->runner, $job_id );
			$runtime->runner->run( $job_id );

			$languages->commands->activate( 'en', false );
			$languages->commands->activate( 'en', true );
			self::assertNotNull( $this->find_active_attachment_job( $store, 'en' ), 'Reactivation must schedule the same canonical job type.' );
			$jobs   = get_option( Job_Store::OPTION, array() );
			$active = array_filter( is_array( $jobs ) ? $jobs : array(), static fn( mixed $s ): bool => is_array( $s ) && 'new-language-attachment' === ( $s['type'] ?? '' ) && 'en' === ( $s['payload']['language'] ?? '' ) && in_array( $s['status'] ?? '', array( 'pending', 'running' ), true ) );
			self::assertCount( 1, $active, 'One settings transition must reserve exactly one active job.' );
		} finally {
			remove_action( 'added_option', array( $runtime->scheduler, 'option_added' ), 10 );
			remove_action( 'updated_option', array( $runtime->scheduler, 'option_updated' ), 10 );
		}

		$map = $translations->get_map( $attachment )->translations();
		self::assertSame( array( array( 'de', 'en' ), get_attached_file( $map['de'], true ) ), array( array_keys( $map ), get_attached_file( $map['en'], true ) ) );

		$languages->mutations->plan_code_change( 'de', 'it' );
		$this->set_post_language( $map['de'], 'it' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates staged mid-migration translation row.
		$wpdb->update( $wpdb->prefix . 'pwmlang_post_translations', array( 'language' => 'it' ), array( 'post_id' => $map['de'] ) );
		( new Cache_Versions() )->bump( 'posts' );
		self::assertSame( array( 'de', 'en' ), array_keys( $translator->ensure_translations( $map['de'] ) ), 'Media lookup must keep the staged target under the old canonical identity.' );
	}

	public function test_stale_job_leases_are_recoverable(): void {
		list( $languages, , $runtime ) = $this->boot_runtime( array( 'de', 'en' ) );
		$job_id                        = $runtime->controller->change_code( 'en', 'fr' );
		add_option( Job_Runner::lock_name( $job_id ), array_combine( array( 'owner', 'acquired_at' ), array( 'dead-owner', time() - Job_Runner::LOCK_TTL - 10 ) ), '', false );
		self::assertNotSame( 'running', $runtime->runner->run( $job_id )->status() );
		$this->run_to_terminal( $runtime->runner, $job_id );
		self::assertSame( 'fr', $languages->catalog->get( 'fr' )?->code );
	}

	public function test_registry_reservation_is_recovered_if_the_controller_dies_before_job_persistence(): void {
		list( $languages, $store, $runtime ) = $this->boot_runtime( array( 'de' ) );
		$languages->mutations->plan_code_change( 'de', 'it', 'recover-staged-code-change' );
		self::assertNull( $store->get( 'recover-staged-code-change' ) );
		$runtime->controller->recover_staged_operations();
		self::assertSame( 'language-code-change', $store->get( 'recover-staged-code-change' )?->type() );
	}

	/** @dataProvider full_store_operations */
	public function test_full_job_store_rolls_back_new_registry_reservations_for_code_change_and_deletion( string $operation ): void {
		list( $languages, $store, $runtime ) = $this->boot_runtime( array( 'de', 'en' ) );
		$this->fill_store( $store, 'full-store-' . $operation . '-' );
		try {
			if ( 'change' === $operation ) {
				$runtime->controller->change_code( 'en', 'fr' );
			} else {
				$runtime->controller->delete_language( 'en', 'de' );
			}
			self::fail( 'A full store must reject new work.' );
		} catch ( RuntimeException ) {
			self::assertSame( array( null, true ), array( $languages->mutations->mutation( 'en' ), $languages->catalog->get( 'en' )?->active ?? false ), $operation );
		}
	}

	public static function full_store_operations(): array {
		return array( array( 'change' ), array( 'delete' ) );
	}

	public function test_bootstrap_recovery_is_nonfatal_when_the_job_store_is_full(): void {
		list( $languages, $store, $runtime ) = $this->boot_runtime( array( 'de' ) );
		$this->fill_store( $store, 'recovery-full-store-' );
		$languages->mutations->plan_code_change( 'de', 'it', 'recovery-full-store-language-job' );
		$runtime->controller->register_hooks();
		self::assertNotNull( $languages->mutations->mutation( 'de' ) );
		self::assertNull( $store->get( 'recovery-full-store-language-job' ) );
	}

	public function test_attachment_job_reservation_is_atomic_and_idempotent(): void {
		list( $languages, $store ) = $this->boot_runtime( array( 'de' ) );
		$modes                     = Test_Service_Factory::modes();
		Test_Service_Factory::linked_activator( $languages, $store, modes: $modes )->activate_post_type( 'attachment' );
		$runtime = Job_Runtime_Factory::create( $languages, $store, $modes );
		self::assertSame( $runtime->scheduler->schedule( 'de' ), $runtime->scheduler->schedule( 'de' ) );
	}

	public function test_payload_migration_never_mutates_a_job_owned_by_another_process(): void {
		$store = Job_Store_Test_Factory::create();
		$job   = Job::create( 'synthetic', array( 'language' => 'de' ), 'leased-payload-job' );
		$store->save( $job );
		$lease = Option_Lease::acquire( Job_Runner::lock_name( $job->id() ), Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $lease );
		try {
			$store->replace_language_references( 'de', 'it', 'owner-job' );
			self::assertSame( 'de', $store->get( $job->id() )?->payload()['language'] );
		} finally {
			$lease->release();
		}
		$store->replace_language_references( 'de', 'it', 'owner-job' );
		self::assertSame( 'it', $store->get( $job->id() )?->payload()['language'] );
	}

	private function find_active_attachment_job( Job_Store $store, string $lang ): ?Job {
		foreach ( $store->all() as $job ) {
			if ( ! $job->is_terminal() && 'new-language-attachment' === $job->type() && ( $job->payload()['language'] ?? null ) === $lang ) {
				return $job;
			}
		}
		return null;
	}

	private function boot_runtime( array $codes ): array {
		$this->seed_languages( $codes, default: $codes[0] );
		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		return array( $languages, $store, Job_Runtime_Factory::create( $languages, $store ) );
	}

	private function fill_store( Job_Store $store, string $prefix ): void {
		for ( $index = 0; Job_Store::JOB_LIMIT > $index; ++$index ) {
			$store->save( Job::create( 'synthetic', array(), $prefix . $index ) );
		}
	}

	private function run_to_terminal( Job_Runner $runner, string $job_id ): Job {
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			$job = $runner->run( $job_id );
			if ( $job->is_terminal() ) {
				return $job;
			}
		}
		self::fail( 'The job did not reach a terminal state.' );
	}
}
