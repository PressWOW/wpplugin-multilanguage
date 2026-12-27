<?php
/**
 * Attachment translation integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Attachment_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/**
 * Covers immediate uploads and idempotent cursor backfills.
 */
final class Attachment_Translation_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Content_Mode_Registry $types;

	private Post_Translations $translations;

	private Post_Language_Lifecycle $lifecycle;

	private Attachment_Metadata_Synchronizer $metadata;

	private Attachment_Translator $translator;

	private Attachment_Deletion_Protector $deletion;

	private Job_Store $jobs;

	/**
	 * @var array<int, string>
	 */
	private array $files = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		remove_all_actions( 'add_attachment' );
		remove_all_actions( 'attachment_updated' );
		remove_all_actions( 'wp_after_insert_post' );
		remove_all_actions( 'added_post_meta' );
		remove_all_actions( 'updated_post_meta' );
		remove_all_actions( 'deleted_post_meta' );
		remove_all_filters( 'pre_delete_attachment' );
		remove_all_actions( 'delete_attachment' );
		remove_all_actions( 'deleted_post' );
		remove_all_filters( 'wp_delete_file' );
		remove_all_filters( 'pre_wp_unique_post_slug' );
		remove_all_filters( 'wp_update_attachment_metadata' );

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
		$this->languages->set_default( 'de' );
		$this->enable_attachments();
		$this->jobs         = Job_Store_Test_Factory::create();
		$this->types        = Test_Service_Factory::modes();
		$this->translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->lifecycle    = new Post_Language_Lifecycle( $this->types, $this->languages->catalog, $this->languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$fields             = new Attachment_Field_Registry(
			null,
			null,
			fn( mixed $value, int $_source, int $_target, string $language ): int => $this->translations->get_translation( (int) $value, $language ) ?? 0
		);
		$this->metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $this->translations, $fields );
		$this->deletion     = Attachment_Deletion_Test_Factory::create( $wpdb );
		$this->deletion->register_hooks();
		update_option(
			Attachment_Reference_Index::VERSION_OPTION,
			Attachment_Reference_Index::VERSION,
			false
		);
		$this->translator = Explicit_Dependency_Test_Factory::attachment_translator(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			$this->translations,
			$this->lifecycle,
			$this->metadata,
			$wpdb
		);
		$this->lifecycle->register_hooks();
		$this->translations->register_hooks();
		$this->metadata->register_hooks();
		$this->translator->register_hooks();
	}

	public function tear_down(): void {
		remove_all_filters( 'pwmlang_should_translate_attachment' );
		remove_action( 'add_attachment', array( $this->lifecycle, 'assign_attachment_after_insert' ), 10 );
		remove_action( 'add_attachment', array( $this->translator, 'attachment_added' ), 20 );
		remove_all_filters( 'pre_wp_unique_post_slug' );
		remove_action( 'added_post_meta', array( $this->metadata, 'meta_changed' ), 20 );
		remove_action( 'updated_post_meta', array( $this->metadata, 'meta_changed' ), 20 );
		remove_action( 'deleted_post_meta', array( $this->metadata, 'meta_deleted' ), 20 );
		remove_action( 'wp_after_insert_post', array( $this->metadata, 'post_saved' ), 40 );
		remove_action( 'attachment_updated', array( $this->metadata, 'attachment_saved' ), 40 );
		remove_action( 'delete_attachment', array( $this->metadata, 'deletion_started' ), 0 );
		remove_action( 'deleted_post', array( $this->metadata, 'deletion_finished' ), 0 );
		remove_action( 'wp_after_insert_post', array( $this->lifecycle, 'assign_after_insert' ), 10 );
		remove_action( 'deleted_post', array( $this->translations, 'delete_post' ), 10 );
		$this->deletion->release_all();
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	public function test_no_file_attachment_receives_default_language_before_translation_fan_out(): void {
		$observed = '';
		$observer = function ( int $attachment_id ) use ( &$observed ): void {
			$observed = $this->language( $attachment_id );
		};
		add_action( 'add_attachment', $observer, 15 );
		try {
			$attachment_id = $this->factory_attachment();
		} finally {
			remove_action( 'add_attachment', $observer, 15 );
		}

		self::assertSame( 'de', $observed );
		self::assertSame( 'de', $this->language( $attachment_id ) );
		self::assertSame( '', (string) get_attached_file( $attachment_id, true ) );
		self::assertSame( array(), $this->translations->get_map( $attachment_id )->translations() );
	}

	public function test_no_file_attachment_uses_filtered_request_language_and_duplicate_delivery_is_idempotent(): void {
		$request_language = static fn(): string => 'en';
		add_filter( 'pwmlang_new_post_language', $request_language );
		try {
			$attachment_id = $this->factory_attachment();
		} finally {
			remove_filter( 'pwmlang_new_post_language', $request_language );
		}

		self::assertSame( 'en', $this->language( $attachment_id ) );
		do_action( 'add_attachment', $attachment_id );
		self::assertSame( 'en', $this->language( $attachment_id ) );
		self::assertSame( array(), $this->translations->get_map( $attachment_id )->translations() );
	}

	public function test_explicit_attachment_language_is_visible_during_add_attachment(): void {
		$observed = '';
		$observer = function ( int $scoped_id ) use ( &$observed ): void {
			$observed = $this->language( $scoped_id );
		};
		add_action( 'add_attachment', $observer, 15 );
		try {
			$scoped_id = $this->lifecycle->with_language( 'fr', fn(): int => $this->factory_attachment() );
		} finally {
			remove_action( 'add_attachment', $observer, 15 );
		}

		self::assertSame( 'fr', $observed );
		self::assertSame( 'fr', $this->language( $scoped_id ) );
		self::assertSame( array(), $this->translations->get_map( $scoped_id )->translations() );
	}

	public function test_nested_attachment_update_does_not_hide_explicit_insert_language(): void {
		$updated_attachment_id = $this->factory_attachment();
		$observed              = '';
		$update                = static function () use ( $updated_attachment_id ): void {
			wp_update_post(
				array(
					'ID'         => $updated_attachment_id,
					'post_title' => 'Updated before language assignment',
				)
			);
		};
		$observer              = function ( int $attachment_id ) use ( &$observed ): void {
			$observed = $this->language( $attachment_id );
		};
		add_action( 'add_attachment', $update, 5 );
		add_action( 'add_attachment', $observer, 15 );
		try {
			$attachment_id = $this->lifecycle->with_language( 'fr', fn(): int => $this->factory_attachment() );
		} finally {
			remove_action( 'add_attachment', $update, 5 );
			remove_action( 'add_attachment', $observer, 15 );
		}

		self::assertSame( 'fr', $observed );
		self::assertSame( 'fr', $this->language( $attachment_id ) );
		self::assertSame( 'Updated before language assignment', get_post_field( 'post_title', $updated_attachment_id ) );
	}

	public function test_no_file_attachment_stays_unassigned_outside_linked_mode(): void {
		$this->types->set_post_mode( 'attachment', Content_Mode::INTEGRATED );
		$integrated = $this->factory_attachment();

		$this->types->set_post_mode( 'attachment', null );
		$off = $this->factory_attachment();

		self::assertSame( '', $this->language( $integrated ) );
		self::assertSame( '', $this->language( $off ) );
		self::assertSame( array(), $this->translations->get_map( $integrated )->translations() );
		self::assertSame( array(), $this->translations->get_map( $off )->translations() );
	}

	public function test_attachment_language_assignment_obeys_caller_transaction_commit_and_rollback(): void {
		global $wpdb;

		$attachment_id = 0;
		$committed     = false;
		try {
			$this->types->set_post_mode( 'attachment', Content_Mode::INTEGRATED );
			$attachment_id = $this->factory_attachment();
			self::assertSame( '', $this->language( $attachment_id ) );

			$this->types->set_post_mode( 'attachment', Content_Mode::LINKED );
			$wpdb->query( 'SAVEPOINT pwmlang_attachment_language' );
			do_action( 'add_attachment', $attachment_id );
			self::assertSame( 'de', $this->language( $attachment_id ) );
			$wpdb->query( 'ROLLBACK TO SAVEPOINT pwmlang_attachment_language' );
			clean_post_cache( $attachment_id );
			self::assertSame( '', $this->language( $attachment_id ) );

			do_action( 'add_attachment', $attachment_id );
			$wpdb->query( 'COMMIT' );
			$committed = true;
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			clean_post_cache( $attachment_id );
			self::assertSame( 'de', $this->language( $attachment_id ) );
			self::assertSame( array(), $this->translations->get_map( $attachment_id )->translations() );
		} finally {
			if ( $committed ) {
				if ( 0 < $attachment_id ) {
					wp_delete_post( $attachment_id, true );
				}
				$wpdb->query( 'START TRANSACTION' );
			}
		}
	}

	public function test_media_list_creation_uses_attachment_translation_workflow(): void {
		$skip = static fn(): bool => false;
		add_filter( 'pwmlang_should_translate_attachment', $skip );
		try {
			$source = $this->upload( 'media-list-source.jpg', 'Media list source' );
		} finally {
			remove_filter( 'pwmlang_should_translate_attachment', $skip );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$list   = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->types, null, null, $this->translator );
		$action = Explicit_Dependency_Test_Factory::post_creation_action( $this->types, null, $this->translator );
		$list->prefetch( array( get_post( $source ) ) );
		ob_start();
		$list->render_column( 'pwmlang_en', $source );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'pwmlang_create_post_translation', $html );
		self::assertStringContainsString( '_wpnonce=', $html );
		$target = $action->create( $source, 'en' );

		self::assertIsInt( $target );
		self::assertNotSame( $source, $target );
		self::assertSame( 'attachment', get_post_type( $target ) );
		self::assertSame( (string) get_attached_file( $source, true ), (string) get_attached_file( $target, true ) );
	}

	public function test_upload_creates_every_active_record_with_same_file_and_slug_but_independent_description(): void {
		$source = $this->upload( 'shared-upload.txt', 'Current title' );
		$map    = $this->translations->get_map( $source )->translations();

		self::assertSame( array( 'de', 'en', 'fr' ), array_keys( $map ) );
		self::assertCount( 1, array_unique( array_map( 'get_attached_file', $map ) ) );
		self::assertCount( 1, array_unique( array_map( static fn( int $id ): string => get_post_field( 'post_name', $id ), $map ) ) );

		$english = $map['en'];
		wp_update_post(
			array(
				'ID'         => $english,
				'post_title' => 'Independent English title',
			)
		);
		self::assertSame( 'Current title', get_post_field( 'post_title', $map['de'] ) );
		self::assertSame( 'Independent English title', get_post_field( 'post_title', $english ) );
	}

	public function test_group_members_can_adopt_the_same_later_slug_without_weakening_same_language_uniqueness(): void {
		$source  = $this->upload( 'later-slug.txt', 'Later slug' );
		$members = $this->translations->get_map( $source )->translations();

		foreach ( $members as $member_id ) {
			wp_update_post(
				array(
					'ID'        => $member_id,
					'post_name' => 'shared-later-slug',
				)
			);
		}
		self::assertSame(
			array( 'shared-later-slug' ),
			array_values(
				array_unique(
					array_map(
						static fn( int $member_id ): string => (string) get_post_field( 'post_name', $member_id ),
						$members
					)
				)
			)
		);

		$skip = static fn(): bool => false;
		add_filter( 'pwmlang_should_translate_attachment', $skip );
		try {
			$competitor = $this->upload( 'same-language-slug.txt', 'Same-language competitor' );
			wp_update_post(
				array(
					'ID'        => $competitor,
					'post_name' => 'shared-later-slug',
				)
			);
		} finally {
			remove_filter( 'pwmlang_should_translate_attachment', $skip );
		}

		self::assertNotSame( 'shared-later-slug', get_post_field( 'post_name', $competitor ) );
	}

	public function test_file_metadata_updates_propagate_without_generating_a_second_file(): void {
		$source   = $this->upload( 'metadata.txt', 'Metadata' );
		$members  = $this->translations->get_map( $source )->translations();
		$metadata = array(
			'file'   => get_post_meta( $source, '_wp_attached_file', true ),
			'width'  => 640,
			'height' => 480,
			'sizes'  => array(
				'small' => array(
					'file'   => 'metadata-small.txt',
					'width'  => 100,
					'height' => 100,
				),
			),
		);
		wp_update_attachment_metadata( $source, $metadata );

		foreach ( $members as $member_id ) {
			self::assertSame( $metadata, wp_get_attachment_metadata( $member_id ) );
			self::assertSame( get_attached_file( $source ), get_attached_file( $member_id ) );
		}
	}

	public function test_registered_linked_meta_mapper_runs_for_each_target_language(): void {
		$mapper_calls = array();
		$registration = static function ( array $fields ) use ( &$mapper_calls ): array {
			$fields['external_code'] = array(
				'key'      => 'external_code',
				'label'    => 'External code',
				'storage'  => 'post_meta',
				'meta_key' => '_external_code',
				'copy'     => true,
				'link'     => true,
				'default'  => 'link',
				'mapper'   => static function ( mixed $value, int $_source, int $target, string $language ) use ( &$mapper_calls ): string {
					$mapper_calls[] = array( $target, $language );

					return (string) $value . '-' . $language;
				},
			);

			return $fields;
		};
		add_filter( 'pwmlang_attachment_fields', $registration );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections']['attachment']['attachment']['link'][] = 'external_code';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		try {
			$source       = $this->upload( 'mapped-meta.txt', 'Mapped metadata' );
			$members      = $this->translations->get_map( $source )->translations();
			$mapper_calls = array();
			update_post_meta( $members['de'], '_external_code', 'value' );

			self::assertSame( 'value-en', get_post_meta( $members['en'], '_external_code', true ) );
			self::assertSame( 'value-fr', get_post_meta( $members['fr'], '_external_code', true ) );
			self::assertSame(
				array(
					array( $members['en'], 'en' ),
					array( $members['fr'], 'fr' ),
				),
				$mapper_calls
			);
		} finally {
			remove_filter( 'pwmlang_attachment_fields', $registration );
		}
	}

	public function test_deleted_meta_from_a_non_attachment_never_enters_attachment_revision_or_sync(): void {
		$post_id = self::factory()->post->create();

		$this->metadata->meta_deleted( 1, $post_id, '_wp_attachment_image_alt', 'not attachment data' );

		self::assertSame( '', get_post_meta( $post_id, '_pwmlang_attachment_revision', true ) );
	}

	public function test_parent_maps_to_corresponding_translation_when_available(): void {
		global $wpdb;
		$de_parent = self::factory()->post->create();
		$en_parent = self::factory()->post->create();
		$fr_parent = self::factory()->post->create();
		foreach ( array(
			'de' => $de_parent,
			'en' => $en_parent,
			'fr' => $fr_parent,
		) as $language => $id ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$wpdb->posts,
					$language,
					$id
				)
			);
		}
		$this->translations->attach( $de_parent, 'de' );
		$this->translations->attach( $en_parent, 'en', $de_parent );
		$this->translations->attach( $fr_parent, 'fr', $de_parent );

		$source  = $this->upload( 'parent.txt', 'Parented', $de_parent );
		$members = $this->translations->get_map( $source )->translations();
		self::assertSame( $de_parent, (int) get_post_field( 'post_parent', $members['de'] ) );
		self::assertSame( $en_parent, (int) get_post_field( 'post_parent', $members['en'] ) );
		self::assertSame( $fr_parent, (int) get_post_field( 'post_parent', $members['fr'] ) );
	}

	public function test_default_parent_stays_synchronized_after_creation(): void {
		global $wpdb;
		$de_parent = self::factory()->post->create();
		$en_parent = self::factory()->post->create();
		foreach ( array(
			'de' => $de_parent,
			'en' => $en_parent,
		) as $language => $id ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$wpdb->posts,
					$language,
					$id
				)
			);
		}
		$this->translations->attach( $de_parent, 'de' );
		$this->translations->attach( $en_parent, 'en', $de_parent );

		$members = $this->translations->get_map( $this->upload( 'independent-parent.txt', 'Parented', $de_parent ) )->translations();
		self::assertSame( $en_parent, (int) get_post_field( 'post_parent', $members['en'] ) );

		wp_update_post(
			array(
				'ID'          => $members['en'],
				'post_parent' => 0,
			)
		);

		self::assertSame( 0, (int) get_post_field( 'post_parent', $members['de'] ) );
		self::assertSame( 0, (int) get_post_field( 'post_parent', $members['en'] ) );
	}

	public function test_missing_parent_translation_maps_to_zero(): void {
		global $wpdb;
		$parent = self::factory()->post->create();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET language = %s WHERE ID = %d',
				$wpdb->posts,
				'de',
				$parent
			)
		);
		$this->translations->attach( $parent, 'de' );

		$members = $this->translations->get_map( $this->upload( 'missing-parent.txt', 'Parented', $parent ) )->translations();

		self::assertSame( $parent, (int) get_post_field( 'post_parent', $members['de'] ) );
		self::assertSame( 0, (int) get_post_field( 'post_parent', $members['en'] ) );
		self::assertSame( 0, (int) get_post_field( 'post_parent', $members['fr'] ) );
	}

	public function test_linked_activation_reserves_active_language_attachment_work(): void {
		$this->types->set_post_mode( 'attachment', null );
		delete_option( Job_Store::OPTION );
		$activator = Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->types );
		$activator->activate_post_type( 'attachment' );
		$languages = array();
		foreach ( $this->jobs->all() as $job ) {
			if ( 'new-language-attachment' === $job->type() ) {
				$languages[] = $job->payload()['language'];
			}
		}
		sort( $languages );

		self::assertSame( array( 'de', 'en', 'fr' ), $languages );
	}

	public function test_uploads_during_a_pending_backfill_still_create_all_members_immediately(): void {
		$handler = Explicit_Dependency_Test_Factory::attachment_backfill(
			$this->types,
			$this->languages->catalog,
			$this->translator,
			$this->jobs
		);
		$handler->enqueue();
		self::assertInstanceOf( Job::class, $this->jobs->next_pending() );

		$source = $this->upload( 'during-backfill.txt', 'During backfill' );

		self::assertCount( 3, $this->translations->get_map( $source )->translations() );
	}

	public function test_real_job_runner_completes_and_resumes_enable_new_and_reactivated_language_queues(): void {
		$this->types->set_post_mode( 'attachment', null );
		$first   = $this->upload( 'runner-first.txt', 'Runner first' );
		$second  = $this->upload( 'runner-second.txt', 'Runner second' );
		$handler = Explicit_Dependency_Test_Factory::attachment_backfill(
			$this->types,
			$this->languages->catalog,
			$this->translator,
			$this->jobs
		);
		$runner  = new Job_Runner( $this->jobs, Test_Service_Factory::database() );
		$runner->register_handler( 'attachment-backfill', $handler );
		$runner->register_handler( 'new-language-attachment', $handler );
		$activator = Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->types );
		$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $activator->backfill_coordinator() ) );
		$scheduler = new New_Language_Attachment_Scheduler( $this->types, $this->languages->catalog, $this->languages->availability, $this->jobs, $runner );
		$scheduler->register_hooks();
		$batch = static fn(): int => 1;
		add_filter( 'pwmlang_batch_size', $batch );
		try {
			$activator->activate_post_type( 'attachment' );
			$partial = $runner->run_next();
			self::assertInstanceOf( Job::class, $partial );
			self::assertSame( 'pending', $partial->status() );
			$this->run_all_attachment_jobs( $runner );
			self::assertCount( 3, $this->translations->get_map( $first )->translations() );
			self::assertCount( 3, $this->translations->get_map( $second )->translations() );

			$this->languages->activate( 'fr', false );
			$reactivated_source = $this->upload( 'runner-reactivated.txt', 'Runner reactivated' );
			$this->languages->activate( 'fr', true );
			$this->run_all_attachment_jobs( $runner );
			self::assertIsInt( $this->translations->get_translation( $reactivated_source, 'fr' ) );

			$this->languages->add(
				array(
					'code'        => 'it',
					'locale'      => 'it_IT',
					'name'        => 'Italian',
					'native_name' => 'Italiano',
					'direction'   => 'ltr',
					'position'    => 4,
					'active'      => true,
					'flag'        => 'it',
				)
			);
			$this->run_all_attachment_jobs( $runner );
			self::assertIsInt( $this->translations->get_translation( $first, 'it' ) );
			self::assertNull( $this->jobs->next_pending() );
		} finally {
			remove_filter( 'pwmlang_batch_size', $batch );
			remove_action( 'updated_option', array( $scheduler, 'option_updated' ), 10 );
			remove_action( 'added_option', array( $scheduler, 'option_added' ), 10 );
		}
	}

	public function test_new_language_scheduler_rejects_work_outside_linked_attachment_mode(): void {
		$this->types->set_post_mode( 'attachment', null );
		$scheduler = new New_Language_Attachment_Scheduler(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			$this->jobs,
			new Job_Runner( $this->jobs, Test_Service_Factory::database() )
		);

		$this->expectException( DomainException::class );
		$scheduler->schedule( 'en' );
	}

	public function test_opt_out_is_inert(): void {
		$calls  = array();
		$filter = static function ( bool $translate, int $attachment_id, array $post_data ) use ( &$calls ): bool {
			$calls[] = array( $translate, $attachment_id, $post_data );

			return false;
		};
		add_filter( 'pwmlang_should_translate_attachment', $filter, 10, 3 );
		$source = $this->upload( 'optout.txt', 'Internal' );

		self::assertTrue( $this->translations->get_map( $source )->is_empty() );
		$handler = Explicit_Dependency_Test_Factory::attachment_backfill(
			$this->types,
			$this->languages->catalog,
			$this->translator,
			$this->jobs
		);
		$job     = Job::create( 'attachment-backfill', array( 'language' => '*' ), 'attachment-optout-contract' )->start();
		$handler->process( $job, 500 );

		self::assertGreaterThanOrEqual( 2, count( $calls ) );
		foreach ( $calls as $call ) {
			self::assertTrue( $call[0] );
			self::assertSame( $source, $call[1] );
			self::assertSame( $source, (int) $call[2]['ID'] );
			self::assertSame( 'attachment', $call[2]['post_type'] );
		}
		remove_filter( 'pwmlang_should_translate_attachment', $filter, 10 );
	}

	public function test_disabled_attachment_type_creates_only_the_uploaded_record(): void {
		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array();
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$source = $this->upload( 'disabled.txt', 'Disabled' );

		self::assertTrue( $this->translations->get_map( $source )->is_empty() );
	}

	public function test_backfill_uses_latest_values_resumes_and_is_idempotent(): void {
		add_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		$source = $this->upload( 'backfill.txt', 'Old title' );
		remove_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		wp_update_post(
			array(
				'ID'         => $source,
				'post_title' => 'Latest title',
			)
		);

		$handler = Explicit_Dependency_Test_Factory::attachment_backfill(
			$this->types,
			$this->languages->catalog,
			$this->translator,
			$this->jobs
		);
		$job     = Job::create( 'attachment-backfill', array( 'language' => '*' ), 'attachment-backfill-test' )->start();
		$first   = $handler->process( $job, 1 );
		while ( ! $first->is_terminal() ) {
			$first = $handler->process( $first->start(), 1 );
		}
		$members = $this->translations->get_map( $source )->translations();
		self::assertCount( 3, $members );
		foreach ( $members as $member_id ) {
			self::assertSame( 'Latest title', get_post_field( 'post_title', $member_id ) );
		}

		$count = $this->attachment_count();
		$again = Job::create( 'attachment-backfill', array( 'language' => '*' ), 'attachment-backfill-again' )->start();
		do {
			$again = $handler->process( $again, 2 );
			if ( ! $again->is_terminal() ) {
				$again = $again->start();
			}
		} while ( ! $again->is_terminal() );
		self::assertSame( $count, $this->attachment_count() );
	}

	public function test_delayed_language_member_copies_the_latest_edited_group_member(): void {
		$this->languages->activate( 'fr', false );
		$source  = $this->upload( 'delayed-language.txt', 'Initial title' );
		$members = $this->translations->get_map( $source )->translations();
		self::assertSame( array( 'de', 'en' ), array_keys( $members ) );
		wp_update_post(
			array(
				'ID'         => $members['en'],
				'post_title' => 'Latest member title',
			)
		);

		$this->languages->activate( 'fr', true );
		$this->translator->ensure_translations( $source, array( 'fr' ) );
		$fr = $this->translations->get_translation( $source, 'fr' );
		self::assertIsInt( $fr );
		self::assertSame( 'Latest member title', get_post_field( 'post_title', $fr ) );
	}

	public function test_delayed_member_uses_meta_only_edit_as_the_latest_source(): void {
		$this->languages->activate( 'fr', false );
		$source  = $this->upload( 'meta-revision.txt', 'Same title' );
		$members = $this->translations->get_map( $source )->translations();
		update_post_meta( $members['en'], '_wp_attachment_image_alt', 'Latest English alternative text' );

		$this->languages->activate( 'fr', true );
		$this->translator->ensure_translations( $source, array( 'fr' ) );
		$fr = $this->translations->get_translation( $source, 'fr' );

		self::assertIsInt( $fr );
		self::assertSame( 'Latest English alternative text', get_post_meta( $fr, '_wp_attachment_image_alt', true ) );
	}

	public function test_full_backfill_preserves_inactive_group_language_and_clones_latest_active_member(): void {
		global $wpdb;
		$source  = $this->upload( 'inactive-group.txt', 'Initial title' );
		$members = $this->translations->get_map( $source )->translations();
		$this->languages->activate( 'fr', false );
		wp_update_post(
			array(
				'ID'         => $members['en'],
				'post_title' => 'Latest active title',
			)
		);
		wp_update_post(
			array(
				'ID'         => $members['fr'],
				'post_title' => 'Newer inactive title',
			)
		);
		$this->languages->add(
			array(
				'code'        => 'it',
				'locale'      => 'it_IT',
				'name'        => 'Italian',
				'native_name' => 'Italiano',
				'direction'   => 'ltr',
				'position'    => 4,
				'active'      => true,
				'flag'        => 'it',
			)
		);

		$this->translator->ensure_translations( $members['fr'] );
		$map = $this->translations->get_map( $members['fr'] )->translations();
		$it  = $map['it'] ?? null;

		self::assertSame( 'fr', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $members['fr'] ) ) );
		self::assertSame( $members['de'], $map['de'] );
		self::assertIsInt( $it );
		self::assertSame( 'Latest active title', get_post_field( 'post_title', $it ) );
	}

	public function test_attachment_sync_emits_generic_frozen_contract_after_commit(): void {
		global $wpdb;
		$source  = $this->upload( 'generic-sync.txt', 'Generic sync' );
		$members = $this->translations->get_map( $source )->translations();
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		$events          = array();
		$custom          = array();
		$listener        = static function ( string $kind, int $source_id, array $targets, array $keys, string $operation_id ) use ( &$events ): void {
			$events[] = array( $kind, $source_id, $targets, $keys, $operation_id );
		};
		$custom_listener = static function ( int $source_id, array $targets, array $keys ) use ( &$custom ): void {
			$custom[] = array( $source_id, $targets, $keys );
		};
		add_action( 'pwmlang_object_synchronized', $listener, 10, 5 );
		add_action( 'pwmlang_attachment_synchronized', $custom_listener, 10, 3 );
		try {
			wp_update_attachment_metadata( $source, array( 'file' => basename( (string) get_attached_file( $source ) ) ) );
			self::assertSame( array(), $events );
			self::assertSame( array(), $custom );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

			self::assertCount( 1, $events );
			self::assertCount( 1, $custom );
			self::assertSame( 'attachment', $events[0][0] );
			self::assertSame( $source, $events[0][1] );
			self::assertEqualsCanonicalizing( array_values( array_diff( $members, array( $source ) ) ), $events[0][2] );
			self::assertSame( array( 'metadata' ), $events[0][3] );
			self::assertNotSame( '', $events[0][4] );
			self::assertSame( array( $source, $events[0][2], array( 'metadata' ) ), $custom[0] );
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
			remove_action( 'pwmlang_attachment_synchronized', $custom_listener, 10 );
			foreach ( $members as $member_id ) {
				wp_delete_attachment( $member_id, true );
			}
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_rejected_source_metadata_write_never_mutates_siblings_or_emits_events(): void {
		global $wpdb;
		$source   = $this->upload( 'rejected-metadata.txt', 'Rejected metadata' );
		$members  = $this->translations->get_map( $source )->translations();
		$initial  = array(
			'file'  => basename( (string) get_attached_file( $source ) ),
			'width' => 10,
		);
		$sentinel = array(
			'file'  => 'sibling-sentinel.txt',
			'width' => 77,
		);
		wp_update_attachment_metadata( $source, $initial );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$target = $members['en'];
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => maybe_serialize( $sentinel ) ),
			array(
				'post_id'  => $target,
				'meta_key' => '_wp_attachment_metadata',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		wp_cache_delete( $target, 'post_meta' );

		$events   = array();
		$listener = static function () use ( &$events ): void {
			$events[] = current_action();
		};
		$reject   = static function ( mixed $check, int $object_id, string $meta_key ) use ( $source ): mixed {
			return $source === $object_id && '_wp_attachment_metadata' === $meta_key ? false : $check;
		};
		add_action( 'pwmlang_attachment_synchronized', $listener, 10, 3 );
		add_action( 'pwmlang_object_synchronized', $listener, 10, 5 );
		add_filter( 'update_post_metadata', $reject, 10, 3 );
		try {
			self::assertFalse(
				wp_update_attachment_metadata(
					$source,
					array(
						'file'  => basename( (string) get_attached_file( $source ) ),
						'width' => 999,
					)
				)
			);
			self::assertSame( $initial, wp_get_attachment_metadata( $source ) );
			self::assertSame( $sentinel, wp_get_attachment_metadata( $target ) );
			self::assertSame( array(), $events );
		} finally {
			remove_filter( 'update_post_metadata', $reject, 10 );
			remove_action( 'pwmlang_attachment_synchronized', $listener, 10 );
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
			foreach ( $members as $member_id ) {
				wp_delete_attachment( $member_id, true );
			}
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_deleting_one_group_member_keeps_sibling_file_and_mandatory_metadata(): void {
		$source   = $this->upload( 'group-delete.txt', 'Grouped' );
		$members  = $this->translations->get_map( $source )->translations();
		$metadata = array(
			'file'   => get_post_meta( $source, '_wp_attached_file', true ),
			'width'  => 20,
			'height' => 10,
			'sizes'  => array(),
		);
		wp_update_attachment_metadata( $source, $metadata );
		$file = get_attached_file( $members['en'] );

		self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $members['de'], true ) );
		self::assertFileExists( $file );
		self::assertSame( $metadata, wp_get_attachment_metadata( $members['en'] ) );
		self::assertNotSame( '', get_post_meta( $members['en'], '_wp_attached_file', true ) );
	}

	public function test_incomplete_backfill_fails_and_succeeds_after_retry(): void {
		$source  = wp_insert_attachment(
			array(
				'post_title'     => 'Incomplete',
				'post_status'    => 'inherit',
				'post_mime_type' => 'text/plain',
			)
		);
		$handler = Explicit_Dependency_Test_Factory::attachment_backfill(
			$this->types,
			$this->languages->catalog,
			$this->translator,
			$this->jobs
		);
		$job     = Job::create( 'attachment-backfill', array( 'language' => '*' ), 'attachment-backfill-retry' )->start();
		do {
			$job = $handler->process( $job, 500 );
			if ( ! $job->is_terminal() ) {
				$job = $job->start();
			}
		} while ( ! $job->is_terminal() );
		self::assertSame( 'failed', $job->status() );
		self::assertContains( $source, $job->failed_ids() );

		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], 'retry.txt' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture setup.
		file_put_contents( $file, 'retry attachment fixture' );
		$this->files[] = $file;
		update_attached_file( $source, $file );
		$job = $job->retry()->start();
		do {
			$job = $handler->process( $job, 500 );
			if ( ! $job->is_terminal() ) {
				$job = $job->start();
			}
		} while ( ! $job->is_terminal() );

		self::assertSame( 'complete', $job->status() );
		self::assertCount( 3, $this->translations->get_map( $source )->translations() );
	}

	public function test_media_library_all_and_selected_language_queries_return_expected_members(): void {
		$members = $this->translations->get_map( $this->upload( 'media-context.txt', 'Media context' ) )->translations();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'upload.php' );
		$all = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'language'       => 'all',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		$de  = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'language'       => 'de',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);

		foreach ( $members as $member ) {
			self::assertContains( $member, $all->posts );
		}
		self::assertContains( $members['de'], $de->posts );
		self::assertNotContains( $members['en'], $de->posts );
		self::assertNotContains( $members['fr'], $de->posts );
	}

	private function factory_attachment(): int {
		return self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	private function language( int $post_id ): string {
		global $wpdb;

		$language = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
		);

		return is_string( $language ) ? $language : '';
	}

	private function upload( string $name, string $title, int $parent_id = 0 ): int {
		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture setup.
		file_put_contents( $file, 'shared attachment fixture' );
		$this->files[] = $file;
		$id            = $this->lifecycle->with_language(
			'de',
			static fn(): int => wp_insert_attachment(
				array(
					'post_title'     => $title,
					'post_status'    => 'inherit',
					'post_mime_type' => 'text/plain',
					'post_parent'    => $parent_id,
				),
				$file,
				$parent_id
			)
		);
		update_attached_file( $id, $file );

		return $id;
	}

	private function enable_attachments(): void {
		$settings                                  = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']               = array( 'attachment' => 'linked' );
		$settings['taxonomy_modes']                = array();
		$settings['internal_gutenberg_post_types'] = array();
		$settings['field_selections']['attachment']['attachment'] = array(
			'copy' => array( 'title', 'caption', 'description', 'alt_text', 'parent' ),
			'link' => array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' ),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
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
