<?php
/**
 * Language-operation runner integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/**
 * Verifies operation recovery and new-language media backfill.
 */
final class Job_Runner_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		wp_cache_flush();
	}

	public function test_adding_or_reactivating_a_language_clones_missing_attachment_records_idempotently(): void {
		global $wpdb;

		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		$this->add_language( $languages, 'de', true );
		$modes       = Test_Service_Factory::modes();
		$activator   = Test_Service_Factory::linked_activator( $languages, $store, modes: $modes );
		$type_job    = $activator->activate_post_type( 'attachment' );
		$type_runner = new Job_Runner( $store, Test_Service_Factory::database() );
		$type_runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $type_runner->run( $type_job )->is_terminal() ) {
				break;
			}
		}
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$lifecycle    = new Post_Language_Lifecycle( $modes, $languages->catalog, $languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $translations, new Attachment_Field_Registry() );
		$translator   = Explicit_Dependency_Test_Factory::attachment_translator( $modes, $languages->catalog, $languages->availability, $translations, $lifecycle, $metadata, $wpdb );
		$upload       = wp_upload_bits( 'language-job.txt', null, 'shared file' );
		$attachment   = wp_insert_attachment(
			array(
				'post_title'     => 'Shared',
				'post_status'    => 'inherit',
				'post_mime_type' => 'text/plain',
			),
			$upload['file']
		);
		update_attached_file( $attachment, $upload['file'] );
		$translator->ensure_translations( $attachment );

		$runtime = Job_Runtime_Factory::create( $languages, $store, $modes, $translator );
		$runtime->controller->register_hooks();
		$runtime->scheduler->register_hooks();
		$this->add_language( $languages, 'en' );
		$job_id = $store->find_active( 'new-language-attachment', 'language', 'en' )?->id();
		self::assertNotNull( $job_id, 'The real settings update hook must reserve the attachment job.' );
		self::assertSame( $job_id, $runtime->controller->backfill_new_language_attachments( 'en' ) );
		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $runtime->runner->run( $job_id )->is_terminal() ) {
				break;
			}
		}
		$runtime->runner->run( $job_id );
		$languages->activate( 'en', false );
		$languages->activate( 'en', true );
		$reactivation = $store->find_active( 'new-language-attachment', 'language', 'en' );
		self::assertNotNull( $reactivation, 'Reactivation must schedule the same canonical job type.' );
		$jobs  = get_option( Job_Store::OPTION, array() );
		$count = 0;
		foreach ( is_array( $jobs ) ? $jobs : array() as $state ) {
			if (
				is_array( $state )
				&& 'new-language-attachment' === ( $state['type'] ?? '' )
				&& 'en' === ( $state['payload']['language'] ?? '' )
				&& in_array( $state['status'] ?? '', array( 'pending', 'running' ), true )
			) {
				++$count;
			}
		}
		self::assertSame( 1, $count, 'One settings transition must reserve exactly one active job.' );
		remove_action( 'added_option', array( $runtime->scheduler, 'option_added' ), 10 );
		remove_action( 'updated_option', array( $runtime->scheduler, 'option_updated' ), 10 );

		$map = $translations->get_map( $attachment )->translations();
		self::assertArrayHasKey( 'de', $map );
		self::assertArrayHasKey( 'en', $map );
		self::assertSame(
			get_attached_file( $map['de'], true ),
			get_attached_file( $map['en'], true )
		);
		$languages->plan_code_change( 'de', 'it' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'it' ), array( 'ID' => $map['de'] ) );
		$wpdb->update(
			$wpdb->prefix . 'pwmlang_post_translations',
			array( 'language' => 'it' ),
			array( 'post_id' => $map['de'] )
		);
		( new Cache_Versions() )->bump( 'posts' );
		self::assertSame(
			array( 'de', 'en' ),
			array_keys( $translator->ensure_translations( $map['de'] ) ),
			'Media lookup must keep the staged target under the old canonical identity.'
		);
	}

	public function test_admin_and_cron_attempts_share_the_same_job_lease_and_stale_leases_are_recoverable(): void {
		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		$this->add_language( $languages, 'de', true );
		$this->add_language( $languages, 'en' );
		$runtime = Job_Runtime_Factory::create( $languages, $store );
		$job_id     = $runtime->controller->change_code( 'en', 'fr' );

		add_option(
			\PressWOW\MultiLanguage\Jobs\Job_Runner::lock_name( $job_id ),
			array(
				'token'   => 'dead-owner',
				'expires' => time() - 10,
			),
			'',
			false
		);
		$result = $runtime->runner->run( $job_id );
		self::assertNotSame( 'running', $result->status() );

		for ( $attempt = 0; 100 > $attempt; ++$attempt ) {
			if ( $runtime->runner->run( $job_id )->is_terminal() ) {
				break;
			}
		}
		self::assertSame( 'fr', $languages->get( 'fr' )?->code );
	}

	public function test_phase_cursor_state_survives_rehydration_and_explicit_retry_restarts_the_state_machine(): void {
		$running = Job::create(
			'language-code-change',
			array(
				'old_code'     => 'de',
				'new_code'     => 'it',
				'phase'        => 2,
				'phase_cursor' => 40,
			),
			'phase-state-test'
		)->start();
		$failed  = $running->advance_with_payload(
			array_merge(
				$running->payload(),
				array( 'phase_cursor' => 41 )
			),
			1,
			0,
			array( 41 ),
			true,
			1
		);
		$stored  = Job::from_array( $failed->to_array() );

		self::assertSame( 2, $stored->payload()['phase'] );
		self::assertSame( 41, $stored->payload()['phase_cursor'] );
		self::assertSame( 'failed', $stored->status() );

		$retry = $stored->retry();
		self::assertSame( 'pending', $retry->status() );
		self::assertSame( 0, $retry->cursor() );
		self::assertSame( 0, $retry->payload()['phase'] );
		self::assertSame( 0, $retry->payload()['phase_cursor'] );
	}

	public function test_registry_reservation_is_recovered_if_the_controller_dies_before_job_persistence(): void {
		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		$this->add_language( $languages, 'de', true );
		$languages->plan_code_change( 'de', 'it', 'recover-staged-code-change' );

		self::assertNull( $store->get( 'recover-staged-code-change' ) );
		$runtime = Job_Runtime_Factory::create( $languages, $store );
		$runtime->controller->recover_staged_operations();

		self::assertSame( 'language-code-change', $store->get( 'recover-staged-code-change' )?->type() );
	}

	public function test_full_job_store_rolls_back_new_registry_reservations_for_code_change_and_deletion(): void {
		foreach ( array( 'change', 'delete' ) as $operation ) {
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$languages = Test_Service_Factory::languages();
			$store     = Job_Store_Test_Factory::create();
			$this->add_language( $languages, 'de', true );
			$this->add_language( $languages, 'en' );
			for ( $index = 0; Job_Store::JOB_LIMIT > $index; ++$index ) {
				$store->save( Job::create( 'synthetic', array(), 'full-store-' . $operation . '-' . $index ) );
			}
			$runtime = Job_Runtime_Factory::create( $languages, $store );

			try {
				if ( 'change' === $operation ) {
					$runtime->controller->change_code( 'en', 'fr' );
				} else {
					$runtime->controller->delete_language( 'en', 'de' );
				}
				self::fail( 'A full store must reject new work.' );
			} catch ( RuntimeException ) {
				self::assertNull( $languages->mutation( 'en' ), $operation );
				self::assertTrue( $languages->get( 'en' )?->active ?? false, $operation );
			}
		}
	}

	public function test_bootstrap_recovery_is_nonfatal_when_the_job_store_is_full(): void {
		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		$this->add_language( $languages, 'de', true );
		for ( $index = 0; Job_Store::JOB_LIMIT > $index; ++$index ) {
			$store->save( Job::create( 'synthetic', array(), 'recovery-full-store-' . $index ) );
		}
		$languages->plan_code_change( 'de', 'it', 'recovery-full-store-language-job' );
		$runtime = Job_Runtime_Factory::create( $languages, $store );

		$runtime->controller->register_hooks();

		self::assertNotNull( $languages->mutation( 'de' ) );
		self::assertNull( $store->get( 'recovery-full-store-language-job' ) );
	}

	public function test_attachment_job_reservation_is_atomic_and_idempotent(): void {
		$languages = Test_Service_Factory::languages();
		$store     = Job_Store_Test_Factory::create();
		$this->add_language( $languages, 'de', true );
		$modes     = Test_Service_Factory::modes();
		Test_Service_Factory::linked_activator( $languages, $store, modes: $modes )->activate_post_type( 'attachment' );
		$runtime = Job_Runtime_Factory::create( $languages, $store, $modes );

		$first  = $runtime->controller->backfill_new_language_attachments( 'de' );
		$second = $runtime->controller->backfill_new_language_attachments( 'de' );

		self::assertSame( $first, $second );
	}

	public function test_payload_migration_never_mutates_a_job_owned_by_another_process(): void {
		$store = Job_Store_Test_Factory::create();
		$job   = Job::create( 'synthetic', array( 'language' => 'de' ), 'leased-payload-job' );
		$store->save( $job );
		$lease = Option_Lease::acquire( Job_Runner::lock_name( $job->id() ), Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $lease );

		$store->replace_language_references( 'de', 'it', 'owner-job' );
		self::assertSame( 'de', $store->get( $job->id() )?->payload()['language'] );
		$lease?->release();

		$store->replace_language_references( 'de', 'it', 'owner-job' );
		self::assertSame( 'it', $store->get( $job->id() )?->payload()['language'] );
	}

	private function add_language( Test_Language_Runtime $languages, string $code, bool $select_default = false ): void {
		$languages->add(
			array(
				'code'        => $code,
				'locale'      => $code . '_' . strtoupper( $code ),
				'name'        => strtoupper( $code ),
				'native_name' => strtoupper( $code ),
				'direction'   => 'ltr',
				'position'    => count( $languages->all() ),
				'active'      => true,
				'flag'        => '',
			)
		);
		if ( $select_default ) {
			$languages->set_default( $code );
		}
	}
}
