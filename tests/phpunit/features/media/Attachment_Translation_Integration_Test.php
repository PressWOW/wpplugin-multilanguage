<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Attachment_Translation_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $types;
	private Post_Translations $translations;
	private Post_Language_Lifecycle $lifecycle;
	private Attachment_Metadata_Synchronizer $metadata;
	private Attachment_Translator $translator;
	private Attachment_Deletion_Protector $deletion;
	private Job_Store $jobs;
	/** @var array<int, string> */
	private array $files = array();

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		array_map( 'remove_all_filters', array( 'add_attachment', 'attachment_updated', 'wp_after_insert_post', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'delete_attachment', 'deleted_post', 'pre_delete_attachment', 'wp_delete_file', 'pre_wp_unique_post_slug', 'wp_update_attachment_metadata' ) );
		$this->seed_languages( array( self::language( 'de', 'de_CH', 'DE', 'DE', position: 0 ), self::language( 'en', 'en_CH', 'EN', 'EN', position: 1 ), self::language( 'fr', 'fr_CH', 'FR', 'FR', position: 2 ) ), 'de', array( 'attachment' => 'linked' ) );
		$this->languages    = Test_Service_Factory::languages();
		$this->jobs         = Job_Store_Test_Factory::create();
		$this->types        = Test_Service_Factory::modes();
		$this->translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->lifecycle    = new Post_Language_Lifecycle( $this->types, $this->languages->catalog, $this->languages->availability, $wpdb, new Language_Mutation_Barrier( $wpdb ) );
		$plan               = new Sync_Plan( Explicit_Dependency_Test_Factory::fields( post_id_mapper: fn( mixed $v, int $_s, int $_t, string $lang ): int => $this->translations->get_translation( (int) $v, $lang ) ?? 0 ), $this->languages->settings );
		$this->metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $this->translations, $plan, $wpdb );
		$this->deletion     = Attachment_Deletion_Test_Factory::create( $wpdb );
		$this->deletion->register_hooks();
		update_option( Attachment_Reference_Index::VERSION_OPTION, Attachment_Reference_Index::VERSION, false );
		$this->translator = Explicit_Dependency_Test_Factory::attachment_translator( $this->types, $this->languages->catalog, $this->languages->availability, $this->translations, $this->lifecycle, $this->metadata, $wpdb );
		array_map( static fn( object $service ) => $service->register_hooks(), array( $this->lifecycle, $this->translations, $this->metadata, $this->translator ) );
	}

	public function tear_down(): void {
		array_map( 'remove_all_filters', array( 'pwmlang_should_translate_attachment', 'pre_wp_unique_post_slug', 'add_attachment', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'wp_after_insert_post', 'delete_attachment', 'deleted_post' ) );
		$this->deletion->release_all();
		array_map( static fn( string $f ) => is_file( $f ) ? wp_delete_file( $f ) : null, $this->files );
		parent::tear_down();
	}

	/** @dataProvider provide_no_file_language_cases */
	public function test_no_file_attachment_language_assignment( ?string $mode, string $strategy, string $expected, bool $check_observed, bool $check_empty_file, bool $repeat_action ): void {
		$this->types->set_post_mode( 'attachment', null === $mode ? null : Content_Mode::from( $mode ) );
		$observed = '';
		$create   = fn(): int => match ( $strategy ) {
			'filter_en' => $this->with_filter( 'pwmlang_new_post_language', static fn(): string => 'en', fn(): int => $this->factory_attachment() ),
			'scoped_fr' => $this->lifecycle->with_language( 'fr', fn(): int => $this->factory_attachment() ),
			default     => $this->factory_attachment(),
		};
		if ( $check_observed ) {
			$id = $this->with_filter(
				'add_attachment',
				function ( int $attachment_id ) use ( &$observed ): void {
					$observed = $this->post_language( $attachment_id );
				},
				$create,
				15
			);
			self::assertSame( $expected, $observed );
		} else {
			$id = $create();
		}
		self::assertSame( $expected, $this->post_language( $id ) );
		if ( $check_empty_file ) {
			self::assertSame( '', (string) get_attached_file( $id, true ) );
		}
		if ( $repeat_action ) {
			do_action( 'add_attachment', $id );
			self::assertSame( $expected, $this->post_language( $id ) );
		}
		self::assertSame( array(), $this->translations->get_map( $id )->translations() );
	}

	/** @return array<string, array{0: ?string, 1: string, 2: string, 3: bool, 4: bool, 5: bool}> */
	public static function provide_no_file_language_cases(): array {
		return array(
			'default_before_fan_out'       => array( 'linked', 'default', 'de', true, true, false ),
			'filtered_language_idempotent' => array( 'linked', 'filter_en', 'en', false, false, true ),
			'explicit_scoped_language'     => array( 'linked', 'scoped_fr', 'fr', true, false, false ),
			'integrated_mode_unassigned'   => array( 'integrated', 'default', '', false, false, false ),
			'disabled_mode_unassigned'     => array( null, 'default', '', false, false, false ),
		);
	}

	public function test_nested_attachment_update_does_not_hide_explicit_insert_language(): void {
		$updated_id = $this->factory_attachment();
		$observed   = '';
		$id         = $this->with_filter(
			'add_attachment',
			fn() => $this->update_post_field( $updated_id, 'post_title', 'Updated before language assignment' ),
			function () use ( &$observed ): int {
				return $this->with_filter(
					'add_attachment',
					function ( int $attachment_id ) use ( &$observed ): void {
						$observed = $this->post_language( $attachment_id );
					},
					fn(): int => $this->lifecycle->with_language( 'fr', fn(): int => $this->factory_attachment() ),
					15
				);
			},
			5
		);
		self::assertSame( array( 'fr', 'fr', 'Updated before language assignment' ), array( $observed, $this->post_language( $id ), get_post_field( 'post_title', $updated_id ) ) );
	}

	public function test_attachment_language_assignment_obeys_caller_transaction_commit_and_rollback(): void {
		global $wpdb;

		$attachment_id = 0;
		$committed     = false;
		try {
			$this->types->set_post_mode( 'attachment', Content_Mode::INTEGRATED );
			$attachment_id = $this->factory_attachment();
			self::assertSame( '', $this->post_language( $attachment_id ) );
			$this->types->set_post_mode( 'attachment', Content_Mode::LINKED );
			$wpdb->query( 'SAVEPOINT pwmlang_attachment_language' );
			do_action( 'add_attachment', $attachment_id );
			self::assertSame( 'de', $this->post_language( $attachment_id ) );
			$wpdb->query( 'ROLLBACK TO SAVEPOINT pwmlang_attachment_language' );
			clean_post_cache( $attachment_id );
			self::assertSame( '', $this->post_language( $attachment_id ) );
			do_action( 'add_attachment', $attachment_id );
			$wpdb->query( 'COMMIT' );
			$committed = true;
			After_Commit_Publications::flush_deferred( $wpdb );
			clean_post_cache( $attachment_id );
			self::assertSame( array( 'de', array() ), array( $this->post_language( $attachment_id ), $this->translations->get_map( $attachment_id )->translations() ) );
		} finally {
			if ( $committed ) {
				0 < $attachment_id ? wp_delete_post( $attachment_id, true ) : null;
				$wpdb->query( 'START TRANSACTION' );
			}
		}
	}

	public function test_media_list_creation_uses_attachment_translation_workflow(): void {
		$source = $this->upload_without_translation( 'media-list-source.jpg', 'Media list source' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$list = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->types, null, null, $this->translator );
		$list->prefetch( array( get_post( $source ) ) );
		ob_start();
		$list->render_column( 'pwmlang_en', $source );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'pwmlang_create_post_translation', $html );
		self::assertStringContainsString( '_wpnonce=', $html );
		$target = Explicit_Dependency_Test_Factory::post_creation_action( $this->types, null, $this->translator )->create( $source, 'en' );
		self::assertIsInt( $target );
		self::assertNotSame( $source, $target );
		self::assertSame( array( 'attachment', (string) get_attached_file( $source, true ) ), array( get_post_type( $target ), (string) get_attached_file( $target, true ) ) );
	}

	public function test_upload_creates_every_active_record_with_same_file_and_slug_but_independent_description(): void {
		$map = $this->translations->get_map( $this->upload( 'shared-upload.txt', 'Current title' ) )->translations();
		self::assertSame( array( 'de', 'en', 'fr' ), array_keys( $map ) );
		self::assertCount( 1, array_unique( array_map( 'get_attached_file', $map ) ) );
		self::assertCount( 1, array_unique( array_map( static fn( int $id ): string => get_post_field( 'post_name', $id ), $map ) ) );
		$this->update_post_field( $map['en'], 'post_title', 'Independent English title' );
		self::assertSame( array( 'Current title', 'Independent English title' ), array( get_post_field( 'post_title', $map['de'] ), get_post_field( 'post_title', $map['en'] ) ) );
	}

	public function test_group_members_can_adopt_the_same_later_slug_without_weakening_same_language_uniqueness(): void {
		$members = $this->translations->get_map( $this->upload( 'later-slug.txt', 'Later slug' ) )->translations();
		array_map( fn( int $id ) => $this->update_post_field( $id, 'post_name', 'shared-later-slug' ), $members );
		self::assertSame( array( 'shared-later-slug' ), array_values( array_unique( array_map( static fn( int $id ): string => (string) get_post_field( 'post_name', $id ), $members ) ) ) );
		$competitor = $this->upload_without_translation( 'same-language-slug.txt', 'Same-language competitor' );
		$this->update_post_field( $competitor, 'post_name', 'shared-later-slug' );
		self::assertNotSame( 'shared-later-slug', get_post_field( 'post_name', $competitor ) );
	}

	public function test_file_metadata_updates_propagate_without_generating_a_second_file(): void {
		$source   = $this->upload( 'metadata.txt', 'Metadata' );
		$metadata = $this->meta_array( (string) get_post_meta( $source, '_wp_attached_file', true ), 640, 480, array( 'small' => array_combine( array( 'file', 'width', 'height' ), array( 'metadata-small.txt', 100, 100 ) ) ) );
		wp_update_attachment_metadata( $source, $metadata );
		foreach ( $this->translations->get_map( $source )->translations() as $member_id ) {
			self::assertSame( array( $metadata, get_attached_file( $source ) ), array( wp_get_attachment_metadata( $member_id ), get_attached_file( $member_id ) ) );
		}
	}

	public function test_registered_linked_meta_mapper_runs_for_each_target_language(): void {
		$mapper_calls = array();
		$settings     = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections']['attachment']['attachment']['link'][] = 'external_code';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$mapper = static function ( mixed $value, int $_source, int $target, string $language ) use ( &$mapper_calls ): string {
			$mapper_calls[] = array( $target, $language );
			return (string) $value . '-' . $language;
		};
		$this->with_filter(
			'pwmlang_attachment_fields',
			static fn( array $fields ): array => $fields + array( 'external_code' => array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link', 'default', 'mapper' ), array( 'external_code', 'External code', 'post_meta', '_external_code', true, true, 'link', $mapper ) ) ),
			function () use ( &$mapper_calls ): void {
				$members      = $this->translations->get_map( $this->upload( 'mapped-meta.txt', 'Mapped metadata' ) )->translations();
				$mapper_calls = array();
				update_post_meta( $members['de'], '_external_code', 'value' );
				self::assertSame( array( 'value-en', 'value-fr' ), array( get_post_meta( $members['en'], '_external_code', true ), get_post_meta( $members['fr'], '_external_code', true ) ) );
				self::assertSame( array( array( $members['en'], 'en' ), array( $members['fr'], 'fr' ) ), $mapper_calls );
			}
		);
	}

	public function test_deleted_meta_from_a_non_attachment_never_enters_attachment_revision_or_sync(): void {
		$post_id = self::factory()->post->create();
		$this->metadata->meta_deleted( 1, $post_id, '_wp_attachment_image_alt', 'not attachment data' );
		self::assertSame( '', get_post_meta( $post_id, '_pwmlang_attachment_revision', true ) );
	}

	/**
	 * @dataProvider provide_parent_mapping_cases
	 * @param array<int, string> $parent_languages
	 */
	public function test_parent_mapping_and_post_creation_sync( array $parent_languages, string $filename, bool $clear_en_parent ): void {
		$parents = $this->linked_parent_group( $parent_languages );
		$members = $this->translations->get_map( $this->upload( $filename, 'Parented', $parents['de'] ) )->translations();
		foreach ( array( 'de', 'en', 'fr' ) as $code ) {
			self::assertSame( $parents[ $code ] ?? 0, (int) get_post_field( 'post_parent', $members[ $code ] ) );
		}
		if ( $clear_en_parent ) {
			$this->update_post_field( $members['en'], 'post_parent', 0 );
			self::assertSame( array( 0, 0 ), array( (int) get_post_field( 'post_parent', $members['de'] ), (int) get_post_field( 'post_parent', $members['en'] ) ) );
		}
	}

	/** @return array<string, array{0: array<int, string>, 1: string, 2: bool}> */
	public static function provide_parent_mapping_cases(): array {
		return array(
			'all_translations_present' => array( array( 'de', 'en', 'fr' ), 'parent.txt', false ),
			'missing_translations'     => array( array( 'de' ), 'missing-parent.txt', false ),
			'stays_synced_after_clear' => array( array( 'de', 'en' ), 'independent-parent.txt', true ),
		);
	}

	public function test_linked_activation_reserves_active_language_attachment_work(): void {
		$this->types->set_post_mode( 'attachment', null );
		delete_option( Job_Store::OPTION );
		Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->types )->activate_post_type( 'attachment' );
		$languages = array_map( static fn( Job $job ): string => $job->payload()['language'], array_filter( $this->jobs->all(), static fn( Job $job ): bool => 'new-language-attachment' === $job->type() ) );
		sort( $languages );
		self::assertSame( array( 'de', 'en', 'fr' ), $languages );
	}

	public function test_uploads_during_a_pending_backfill_still_create_all_members_immediately(): void {
		$this->jobs->save( Job::create( 'attachment-backfill', array( 'language' => '*' ), 'attachment-backfill-pending' ) );
		self::assertInstanceOf( Job::class, $this->jobs->next_pending() );
		self::assertCount( 3, $this->translations->get_map( $this->upload( 'during-backfill.txt', 'During backfill' ) )->translations() );
	}

	public function test_real_job_runner_completes_and_resumes_enable_new_and_reactivated_language_queues(): void {
		$this->types->set_post_mode( 'attachment', null );
		list( $first, $second ) = array( $this->upload( 'runner-first.txt', 'Runner first' ), $this->upload( 'runner-second.txt', 'Runner second' ) );
		$handler                = Explicit_Dependency_Test_Factory::attachment_backfill( $this->types, $this->languages->catalog, $this->translator );
		$runner                 = new Job_Runner( $this->jobs, Test_Service_Factory::database() );
		$activator              = Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->types );
		$runner->register_handler( 'attachment-backfill', $handler );
		$runner->register_handler( 'new-language-attachment', $handler );
		$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		$scheduler = new New_Language_Attachment_Scheduler( $this->types, $this->languages->catalog, $this->languages->availability, $this->jobs, $runner );
		$scheduler->register_hooks();
		try {
			$this->with_filter(
				'pwmlang_batch_size',
				static fn(): int => 1,
				function () use ( $activator, $runner, $first, $second ): void {
					$activator->activate_post_type( 'attachment' );
					$partial = $runner->run_next();
					self::assertInstanceOf( Job::class, $partial );
					self::assertSame( 'pending', $partial->status() );
					$this->run_all_attachment_jobs( $runner );
					self::assertCount( 3, $this->translations->get_map( $first )->translations() );
					self::assertCount( 3, $this->translations->get_map( $second )->translations() );
					$this->languages->commands->activate( 'fr', false );
					$reactivated = $this->upload( 'runner-reactivated.txt', 'Runner reactivated' );
					$this->languages->commands->activate( 'fr', true );
					$this->run_all_attachment_jobs( $runner );
					self::assertIsInt( $this->translations->get_translation( $reactivated, 'fr' ) );
					$this->languages->commands->add( self::language( 'it', 'it_IT', 'Italian', 'Italiano', position: 4, flag: 'it' ) );
					$this->run_all_attachment_jobs( $runner );
					self::assertIsInt( $this->translations->get_translation( $first, 'it' ) );
					self::assertNull( $this->jobs->next_pending() );
				}
			);
		} finally {
			remove_action( 'updated_option', array( $scheduler, 'option_updated' ), 10 );
			remove_action( 'added_option', array( $scheduler, 'option_added' ), 10 );
		}
	}

	public function test_new_language_scheduler_rejects_work_outside_linked_attachment_mode(): void {
		$this->types->set_post_mode( 'attachment', null );
		$scheduler = new New_Language_Attachment_Scheduler( $this->types, $this->languages->catalog, $this->languages->availability, $this->jobs, new Job_Runner( $this->jobs, Test_Service_Factory::database() ) );
		$this->expectException( DomainException::class );
		$scheduler->schedule( 'en' );
	}

	public function test_opt_out_is_inert(): void {
		$calls  = array();
		$source = $this->with_filter(
			'pwmlang_should_translate_attachment',
			static function ( bool $translate, int $attachment_id, array $post_data ) use ( &$calls ): bool {
				$calls[] = array( $translate, $attachment_id, $post_data );
				return false;
			},
			function (): int {
				$id = $this->upload( 'optout.txt', 'Internal' );
				self::assertTrue( $this->translations->get_map( $id )->is_empty() );
				$this->run_backfill( 'attachment-optout-contract' );
				return $id;
			},
			10,
			3
		);
		self::assertGreaterThanOrEqual( 2, count( $calls ) );
		foreach ( $calls as $call ) {
			self::assertSame( array( true, $source, $source, 'attachment' ), array( $call[0], $call[1], (int) $call[2]['ID'], $call[2]['post_type'] ) );
		}
	}

	public function test_disabled_attachment_type_creates_only_the_uploaded_record(): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array();
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		self::assertTrue( $this->translations->get_map( $this->upload( 'disabled.txt', 'Disabled' ) )->is_empty() );
	}

	public function test_backfill_uses_latest_values_resumes_and_is_idempotent(): void {
		$source = $this->upload_without_translation( 'backfill.txt', 'Old title' );
		$this->update_post_field( $source, 'post_title', 'Latest title' );
		$this->run_backfill( 'attachment-backfill-test', 1 );
		$members = $this->translations->get_map( $source )->translations();
		self::assertCount( 3, $members );
		foreach ( $members as $member_id ) {
			self::assertSame( 'Latest title', get_post_field( 'post_title', $member_id ) );
		}
		$count = $this->attachment_count();
		$this->run_backfill( 'attachment-backfill-again', 2 );
		self::assertSame( $count, $this->attachment_count() );
	}

	/** @dataProvider provide_delayed_member_cases */
	public function test_delayed_language_member_copies_latest_edited_group_member( string $edit_kind ): void {
		$this->languages->commands->activate( 'fr', false );
		$source  = $this->upload( 'delayed-' . $edit_kind . '.txt', 'Initial title' );
		$members = $this->translations->get_map( $source )->translations();
		self::assertSame( array( 'de', 'en' ), array_keys( $members ) );
		if ( 'title' === $edit_kind ) {
			$this->update_post_field( $members['en'], 'post_title', 'Latest member title' );
		} else {
			update_post_meta( $members['en'], '_wp_attachment_image_alt', 'Latest English alternative text' );
		}
		$this->languages->commands->activate( 'fr', true );
		$this->translator->ensure_translations( $source, array( 'fr' ) );
		$fr = $this->translations->get_translation( $source, 'fr' );
		self::assertIsInt( $fr );
		self::assertSame( 'title' === $edit_kind ? 'Latest member title' : 'Latest English alternative text', 'title' === $edit_kind ? get_post_field( 'post_title', $fr ) : get_post_meta( $fr, '_wp_attachment_image_alt', true ) );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_delayed_member_cases(): array {
		return array(
			'post_title_edit'    => array( 'title' ),
			'meta_only_alt_edit' => array( 'meta_alt' ),
		);
	}

	public function test_full_backfill_preserves_inactive_group_language_and_clones_latest_active_member(): void {
		$members = $this->translations->get_map( $this->upload( 'inactive-group.txt', 'Initial title' ) )->translations();
		$this->languages->commands->activate( 'fr', false );
		$this->update_post_field( $members['en'], 'post_title', 'Latest active title' );
		$this->update_post_field( $members['fr'], 'post_title', 'Newer inactive title' );
		$this->languages->commands->add( self::language( 'it', 'it_IT', 'Italian', 'Italiano', position: 4, flag: 'it' ) );
		$this->translator->ensure_translations( $members['fr'] );
		$map = $this->translations->get_map( $members['fr'] )->translations();
		$it  = $map['it'] ?? null;
		self::assertIsInt( $it );
		self::assertSame( array( 'fr', $members['de'], 'Latest active title' ), array( $this->post_language( $members['fr'] ), $map['de'], get_post_field( 'post_title', $it ) ) );
	}

	public function test_attachment_sync_emits_generic_frozen_contract_after_commit(): void {
		global $wpdb;

		$source  = $this->upload( 'generic-sync.txt', 'Generic sync' );
		$members = $this->translations->get_map( $source )->translations();
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		$events   = array();
		$listener = static function ( mixed ...$args ) use ( &$events ): void {
			$events[] = array_combine( array( 'hook', 'args' ), array( current_action(), $args ) );
		};
		add_action( 'pwmlang_object_synchronized', $listener, 10, 5 );
		add_action( 'pwmlang_attachment_synchronized', $listener, 10, 3 );
		try {
			wp_update_attachment_metadata( $source, array( 'file' => basename( (string) get_attached_file( $source ) ) ) );
			self::assertSame( array(), $events );
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			$generic = array_values( array_filter( $events, static fn( array $e ): bool => 'pwmlang_object_synchronized' === $e['hook'] ) );
			$custom  = array_values( array_filter( $events, static fn( array $e ): bool => 'pwmlang_attachment_synchronized' === $e['hook'] ) );
			self::assertSame( array( 1, 1 ), array( count( $generic ), count( $custom ) ) );
			self::assertSame( array( 'attachment', $source, array( 'metadata' ) ), array( $generic[0]['args'][0], $generic[0]['args'][1], $generic[0]['args'][3] ) );
			self::assertEqualsCanonicalizing( array_values( array_diff( $members, array( $source ) ) ), $generic[0]['args'][2] );
			self::assertNotSame( '', $generic[0]['args'][4] );
			self::assertSame( array( $source, $generic[0]['args'][2], array( 'metadata' ) ), $custom[0]['args'] );
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
			remove_action( 'pwmlang_attachment_synchronized', $listener, 10 );
			array_map( static fn( int $id ): mixed => wp_delete_attachment( $id, true ), $members );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_rejected_source_metadata_write_never_mutates_siblings_or_emits_events(): void {
		global $wpdb;

		$source   = $this->upload( 'rejected-metadata.txt', 'Rejected metadata' );
		$members  = $this->translations->get_map( $source )->translations();
		$initial  = array_combine( array( 'file', 'width' ), array( basename( (string) get_attached_file( $source ) ), 10 ) );
		$sentinel = array_combine( array( 'file', 'width' ), array( 'sibling-sentinel.txt', 77 ) );
		wp_update_attachment_metadata( $source, $initial );
		$this->without_test_transaction(
			function () use ( $wpdb, $source, $members, $initial, $sentinel ): void {
				$target = $members['en'];
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $sentinel ) ), array_combine( array( 'post_id', 'meta_key' ), array( $target, '_wp_attachment_metadata' ) ), array( '%s' ), array( '%d', '%s' ) );
				wp_cache_delete( $target, 'post_meta' );
				$events = $this->with_filter(
					'update_post_metadata',
					static fn( mixed $check, int $id, string $key ): mixed => $source === $id && '_wp_attachment_metadata' === $key ? false : $check,
					fn(): array => $this->record_actions( array( 'pwmlang_attachment_synchronized', 'pwmlang_object_synchronized' ), static fn() => self::assertFalse( wp_update_attachment_metadata( $source, array_combine( array( 'file', 'width' ), array( basename( (string) get_attached_file( $source ) ), 999 ) ) ) ) ),
					10,
					3
				);
				self::assertSame( array( $initial, $sentinel, array() ), array( wp_get_attachment_metadata( $source ), wp_get_attachment_metadata( $target ), $events ) );
			},
			static fn() => array_map( static fn( int $id ): mixed => wp_delete_attachment( $id, true ), $members )
		);
	}

	public function test_deleting_one_group_member_keeps_sibling_file_and_mandatory_metadata(): void {
		$source   = $this->upload( 'group-delete.txt', 'Grouped' );
		$members  = $this->translations->get_map( $source )->translations();
		$metadata = $this->meta_array( (string) get_post_meta( $source, '_wp_attached_file', true ), 20, 10 );
		wp_update_attachment_metadata( $source, $metadata );
		$file = get_attached_file( $members['en'] );
		self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $members['de'], true ) );
		self::assertFileExists( $file );
		self::assertSame( $metadata, wp_get_attachment_metadata( $members['en'] ) );
		self::assertNotSame( '', get_post_meta( $members['en'], '_wp_attached_file', true ) );
	}

	public function test_incomplete_backfill_fails_and_succeeds_after_retry(): void {
		$source = wp_insert_attachment( array_combine( array( 'post_title', 'post_status', 'post_mime_type' ), array( 'Incomplete', 'inherit', 'text/plain' ) ) );
		$job    = $this->run_backfill( 'attachment-backfill-retry' );
		self::assertSame( 'failed', $job->status() );
		self::assertContains( $source, $job->failed_ids() );
		update_attached_file( $source, $this->write_fixture_file( 'retry.txt', 'retry attachment fixture' ) );
		$job = $this->run_backfill( $job->retry() );
		self::assertSame( 'complete', $job->status(), (string) wp_json_encode( $job->to_array() ) );
		self::assertCount( 3, $this->translations->get_map( $source )->translations() );
	}

	public function test_media_library_all_and_selected_language_queries_return_expected_members(): void {
		$members = $this->translations->get_map( $this->upload( 'media-context.txt', 'Media context' ) )->translations();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'upload.php' );
		$base = array_combine( array( 'post_type', 'post_status', 'fields', 'posts_per_page' ), array( 'attachment', 'inherit', 'ids', -1 ) );
		$all  = ( new WP_Query( $base + array( 'language' => 'all' ) ) )->posts;
		$de   = ( new WP_Query( $base + array( 'language' => 'de' ) ) )->posts;
		foreach ( $members as $member ) {
			self::assertContains( $member, $all );
		}
		self::assertContains( $members['de'], $de );
		self::assertNotContains( $members['en'], $de );
		self::assertNotContains( $members['fr'], $de );
	}

	private function factory_attachment(): int {
		return self::factory()->post->create( array_combine( array( 'post_type', 'post_status', 'post_mime_type' ), array( 'attachment', 'inherit', 'image/jpeg' ) ) );
	}

	private function update_post_field( int $id, string $field, mixed $value ): void {
		wp_update_post( array_combine( array( 'ID', $field ), array( $id, $value ) ) );
	}

	/** @return array<string, mixed> */
	private function meta_array( string $file, int $width, int $height, array $sizes = array() ): array {
		return array_combine( array( 'file', 'width', 'height', 'sizes' ), array( $file, $width, $height, $sizes ) );
	}

	private function post_language( int $post_id ): string {
		global $wpdb;

		$language = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		return is_string( $language ) ? $language : '';
	}

	/** @return array<string, int> */
	private function linked_parent_group( array $languages ): array {
		$parents = array();
		$anchor  = null;
		foreach ( $languages as $code ) {
			$id = self::factory()->post->create();
			$this->set_post_language( $id, $code );
			$this->translations->attach( $id, $code, $anchor );
			$anchor         ??= $id;
			$parents[ $code ] = $id;
		}
		return $parents;
	}

	private function run_backfill( Job|string $job_or_key, int $batch_size = 500 ): Job {
		$handler = Explicit_Dependency_Test_Factory::attachment_backfill( $this->types, $this->languages->catalog, $this->translator );
		$current = ( $job_or_key instanceof Job ? $job_or_key : Job::create( 'attachment-backfill', array( 'language' => '*' ), $job_or_key ) )->start();
		do {
			$current = $handler->process( $current, $batch_size );
			$current = $current->is_terminal() ? $current : $current->start();
		} while ( ! $current->is_terminal() );
		return $current;
	}

	private function write_fixture_file( string $name, string $contents = 'shared attachment fixture' ): string {
		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture setup.
		file_put_contents( $file, $contents );
		$this->files[] = $file;
		return $file;
	}

	private function upload( string $name, string $title, int $parent_id = 0 ): int {
		$file = $this->write_fixture_file( $name );
		$id   = $this->lifecycle->with_language( 'de', static fn(): int => wp_insert_attachment( array_combine( array( 'post_title', 'post_status', 'post_mime_type', 'post_parent' ), array( $title, 'inherit', 'text/plain', $parent_id ) ), $file, $parent_id ) );
		update_attached_file( $id, $file );
		return $id;
	}

	private function upload_without_translation( string $name, string $title ): int {
		return $this->with_filter( 'pwmlang_should_translate_attachment', '__return_false', fn(): int => $this->upload( $name, $title ) );
	}

	private function attachment_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
	}

	private function run_all_attachment_jobs( Job_Runner $runner ): void {
		$attempt = 0;
		while ( 100 > $attempt && null !== $this->jobs->next_pending() ) {
			$runner->run_next();
			++$attempt;
		}
		self::assertNull( $this->jobs->next_pending(), 'The queued attachment job did not reach a terminal state.' );
	}
}
