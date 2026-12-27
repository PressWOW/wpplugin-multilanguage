<?php
/**
 * Shared attachment edit integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Edit_Coordinator;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Translations\Post_Translations;

// phpcs:disable WordPress.Security.NonceVerification -- Tests construct and verify core AJAX payloads explicitly.

/**
 * Proves one physical edit with group-wide final metadata.
 */
final class Attachment_Edit_Integration_Test extends WP_UnitTestCase {

	private Post_Translations $translations;

	private Attachment_Metadata_Synchronizer $metadata;

	private Attachment_Edit_Coordinator $edits;

	private Attachment_Reference_Index $paths;

	private string $file = '';

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		remove_all_actions( 'attachment_updated' );
		remove_all_actions( 'wp_after_insert_post' );
		remove_all_actions( 'added_post_meta' );
		remove_all_actions( 'updated_post_meta' );
		remove_all_actions( 'deleted_post_meta' );
		remove_all_filters( 'wp_update_attachment_metadata' );
		remove_all_filters( 'wp_save_image_editor_file' );
		remove_all_filters( 'update_attached_file' );
		remove_all_filters( 'intermediate_image_sizes_advanced' );
		remove_all_filters( 'wp_get_attachment_metadata' );
		remove_all_actions( 'wp_ajax_image-editor' );
		remove_all_actions( 'wp_ajax_media-create-image-subsizes' );

		$languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en' ) as $position => $code ) {
			$languages->add(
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
		$languages->set_default( 'de' );
		$settings                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array( 'attachment' => 'linked' );
		$settings['field_selections']['attachment']['attachment'] = array(
			'copy' => array( 'title', 'caption', 'description', 'alt_text', 'parent' ),
			'link' => array( 'title', 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' ),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$this->translations = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$languages->catalog,
			$languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$fields             = new Attachment_Field_Registry( null, $settings );
		$this->metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $this->translations, $fields );
		$this->paths        = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$this->edits        = Explicit_Dependency_Test_Factory::attachment_edit(
			$this->translations,
			$this->metadata,
			array( $this->paths, 'normalize' ),
			$wpdb
		);
		$this->metadata->register_hooks();
		$this->edits->register_hooks();
	}

	public function tear_down(): void {
		remove_action( 'added_post_meta', array( $this->metadata, 'meta_changed' ), 20 );
		remove_action( 'updated_post_meta', array( $this->metadata, 'meta_changed' ), 20 );
		remove_action( 'deleted_post_meta', array( $this->metadata, 'meta_deleted' ), 20 );
		remove_action( 'wp_after_insert_post', array( $this->metadata, 'post_saved' ), 40 );
		remove_action( 'attachment_updated', array( $this->metadata, 'attachment_saved' ), 40 );
		remove_action( 'delete_attachment', array( $this->metadata, 'deletion_started' ), 0 );
		remove_action( 'deleted_post', array( $this->metadata, 'deletion_finished' ), 0 );
		remove_filter( 'wp_save_image_editor_file', array( $this->edits, 'before_editor_save' ), PHP_INT_MIN );
		remove_filter( 'update_attached_file', array( $this->edits, 'before_file_update' ), PHP_INT_MIN );
		remove_action( 'wp_ajax_image-editor', array( $this->edits, 'guard_image_editor_request' ), 0 );
		remove_action( 'wp_ajax_media-create-image-subsizes', array( $this->edits, 'guard_subsize_request' ), 0 );
		$this->edits->release_core_locks();
		if ( '' !== $this->file && is_file( $this->file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			unlink( $this->file );
		}
		parent::tear_down();
	}

	public function test_physical_edit_elects_one_member_once_and_propagates_final_metadata(): void {
		global $wpdb;
		$members  = $this->group();
		$calls    = array();
		$metadata = array(
			'file'   => get_post_meta( $members['de'], '_wp_attached_file', true ),
			'width'  => 1200,
			'height' => 800,
			'sizes'  => array(),
		);

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$metadata_events = array();
		$listener        = static function ( mixed ...$arguments ) use ( &$metadata_events ): void {
			$keys = 'pwmlang_object_synchronized' === current_action() ? $arguments[3] : $arguments[2];
			if ( array( 'metadata' ) === $keys ) {
				$metadata_events[] = current_action();
			}
		};
		add_action( 'pwmlang_attachment_synchronized', $listener, 10, 3 );
		add_action( 'pwmlang_object_synchronized', $listener, 10, 5 );
		try {
			$result = $this->edits->coordinate(
				$members['en'],
				static function ( int $editor ) use ( &$calls, $metadata ): array {
					$calls[] = $editor;

					return $metadata;
				}
			);

			self::assertSame( $metadata, $result );
			self::assertSame( array( min( $members ) ), $calls );
			self::assertSame( array(), $metadata_events );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array( 'pwmlang_attachment_synchronized', 'pwmlang_object_synchronized' ),
				$metadata_events
			);
			foreach ( $members as $member_id ) {
				self::assertSame( $metadata, wp_get_attachment_metadata( $member_id ) );
				self::assertSame( $this->file, get_attached_file( $member_id ) );
			}
		} finally {
			remove_action( 'pwmlang_attachment_synchronized', $listener, 10 );
			remove_action( 'pwmlang_object_synchronized', $listener, 10 );
			foreach ( $members as $member_id ) {
				wp_delete_attachment( $member_id, true );
			}
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_configured_descriptive_link_is_bidirectional_while_file_count_stays_one(): void {
		$members = $this->group();
		wp_update_post(
			array(
				'ID'         => $members['en'],
				'post_title' => 'Linked title',
			)
		);

		self::assertSame( 'Linked title', get_post_field( 'post_title', $members['de'] ) );
		self::assertSame( $this->file, get_attached_file( $members['de'] ) );
		self::assertSame( $this->file, get_attached_file( $members['en'] ) );
	}

	public function test_every_independent_and_linked_attachment_field_obeys_its_selection(): void {
		global $wpdb;
		$members = $this->group();
		add_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		try {
			$parent_de = wp_insert_attachment(
				array(
					'post_title'  => 'German parent',
					'post_status' => 'inherit',
				)
			);
			$parent_en = wp_insert_attachment(
				array(
					'post_title'  => 'English parent',
					'post_status' => 'inherit',
				)
			);
		} finally {
			remove_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		}
		foreach ( array(
			'de' => $parent_de,
			'en' => $parent_en,
		) as $language => $id ) {
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$wpdb->posts,
					$language,
					$id
				)
			);
			clean_post_cache( $id );
		}
		$this->translations->attach( $parent_de, 'de' );
		$this->translations->attach( $parent_en, 'en', $parent_de );
		wp_update_post(
			array(
				'ID'             => $members['en'],
				'post_title'     => 'Shared title',
				'post_excerpt'   => 'Independent caption',
				'post_content'   => 'Independent description',
				'post_mime_type' => 'image/webp',
				'post_parent'    => $parent_en,
			)
		);
		update_post_meta( $members['en'], '_wp_attachment_image_alt', 'Independent alternative text' );
		update_post_meta( $members['en'], '_wp_original_image', 'original.png' );
		update_post_meta(
			$members['en'],
			'_wp_attachment_backup_sizes',
			array(
				'full-orig' => array(
					'file'   => 'backup.png',
					'width'  => 32,
					'height' => 32,
				),
			)
		);

		self::assertSame( 'Shared title', get_post_field( 'post_title', $members['de'] ) );
		self::assertSame( 'image/webp', get_post_field( 'post_mime_type', $members['de'] ) );
		self::assertSame( $parent_en, (int) get_post_field( 'post_parent', $members['en'] ) );
		self::assertSame( $parent_de, (int) get_post_field( 'post_parent', $members['de'] ) );
		self::assertSame( '', get_post_field( 'post_excerpt', $members['de'] ) );
		self::assertSame( '', get_post_field( 'post_content', $members['de'] ) );
		self::assertSame( '', get_post_meta( $members['de'], '_wp_attachment_image_alt', true ) );
		self::assertSame( 'original.png', get_post_meta( $members['de'], '_wp_original_image', true ) );
		self::assertSame(
			get_post_meta( $members['en'], '_wp_attachment_backup_sizes', true ),
			get_post_meta( $members['de'], '_wp_attachment_backup_sizes', true )
		);
	}

	public function test_core_regeneration_editor_restore_and_replace_boundaries_use_the_shared_path_lock(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$members                = $this->group();
		$_POST['attachment_id'] = (string) $members['de'];
		$_POST['_ajax_nonce']   = wp_create_nonce( 'media-form' );
		$_REQUEST               = $_POST;
		self::assertTrue( $this->edits->prepare_subsize_request() );
		$metadata = wp_generate_attachment_metadata( $members['de'], $this->file );
		$_POST    = array();
		$_REQUEST = array();
		self::assertIsArray( $metadata );
		wp_update_attachment_metadata( $members['de'], $metadata );
		foreach ( $members as $member ) {
			self::assertSame( $metadata, wp_get_attachment_metadata( $member ) );
		}
		$this->assert_path_is_locked( $this->file );
		$this->edits->release_core_locks();

		self::assertNull(
			apply_filters(
				'wp_save_image_editor_file',
				null,
				$this->file,
				new stdClass(),
				'image/png',
				$members['en']
			)
		);
		$this->assert_path_is_locked( $this->file );
		$this->edits->release_core_locks();

		$_POST['action']      = 'image-editor';
		$_POST['do']          = 'restore';
		$_POST['postid']      = (string) $members['de'];
		$_POST['_ajax_nonce'] = wp_create_nonce( 'image_editor-' . $members['de'] );
		$_REQUEST             = $_POST;
		self::assertTrue( $this->edits->prepare_image_editor_request() );
		wp_get_attachment_metadata( $members['de'] );
		$_POST    = array();
		$_REQUEST = array();
		$this->assert_path_is_locked( $this->file );
		$this->edits->release_core_locks();

		$uploads     = wp_upload_dir();
		$replacement = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], 'physical-replacement.png' );
		$this->write_png( $replacement );
		$filtered = apply_filters( 'update_attached_file', $replacement, $members['de'] );
		self::assertSame( $replacement, $filtered );
		$this->assert_path_is_locked( $this->file );
		$this->assert_path_is_locked( $replacement );
		$this->edits->release_core_locks();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
		unlink( $replacement );
	}

	public function test_unverified_restore_parameters_never_acquire_a_path_lock(): void {
		$members         = $this->group();
		$_POST['action'] = 'image-editor';
		$_POST['do']     = 'restore';
		$_POST['postid'] = (string) $members['de'];
		$_REQUEST        = $_POST;

		self::assertFalse( $this->edits->prepare_image_editor_request() );
		$this->assert_path_is_available( $this->file );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_array_shaped_editor_parameters_fail_without_locking_or_mutating(): void {
		$members = $this->group();
		$before  = wp_get_attachment_metadata( $members['de'] );

		$requests = array(
			array(
				'postid'      => (string) $members['de'],
				'do'          => array( 'restore' ),
				'_ajax_nonce' => wp_create_nonce( 'image_editor-' . $members['de'] ),
			),
			array(
				'postid'      => (string) $members['de'],
				'do'          => 'restore',
				'_ajax_nonce' => array( wp_create_nonce( 'image_editor-' . $members['de'] ) ),
			),
		);
		try {
			foreach ( $requests as $request ) {
				$_POST    = $request;
				$_REQUEST = $request;
				self::assertFalse( $this->edits->prepare_image_editor_request() );
				$this->assert_path_is_available( $this->file );
			}

			$_POST = array(
				'attachment_id' => (string) $members['de'],
				'_ajax_nonce'   => array( wp_create_nonce( 'media-form' ) ),
			);
			$_REQUEST = $_POST;
			self::assertFalse( $this->edits->prepare_subsize_request() );
			$this->assert_path_is_available( $this->file );

			$_POST = array(
				'attachment_id' => array( (string) $members['de'] ),
				'_ajax_nonce'   => wp_create_nonce( 'media-form' ),
			);
			$_REQUEST = $_POST;
			self::assertFalse( $this->edits->prepare_subsize_request() );
			$this->assert_path_is_available( $this->file );
			self::assertSame( $before, wp_get_attachment_metadata( $members['de'] ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	public function test_verified_editor_request_is_frozen_when_another_owner_holds_the_path(): void {
		global $wpdb;
		$members    = $this->group();
		$before     = wp_get_attachment_metadata( $members['de'] );
		$normalized = $this->paths->normalize( $this->file );
		self::assertIsString( $normalized );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
		try {
			$_POST['action']      = 'image-editor';
			$_POST['do']          = 'save';
			$_POST['postid']      = (string) $members['en'];
			$_POST['_ajax_nonce'] = wp_create_nonce( 'image_editor-' . $members['en'] );
			$_REQUEST             = $_POST;
			$result               = $this->edits->prepare_image_editor_request();

			self::assertWPError( $result );
			self::assertSame( $before, wp_get_attachment_metadata( $members['de'] ) );
			self::assertSame( $this->file, get_attached_file( $members['de'] ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$locker->close();
		}
	}

	public function test_frozen_subsize_and_replacement_actions_preserve_existing_state(): void {
		global $wpdb;
		$members    = $this->group();
		$before     = wp_get_attachment_metadata( $members['de'] );
		$normalized = $this->paths->normalize( $this->file );
		self::assertIsString( $normalized );
		$lock        = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$replacement = dirname( $this->file ) . '/blocked-replacement.png';
		$locker      = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
		try {
			$_POST['attachment_id'] = (string) $members['de'];
			$_POST['_ajax_nonce']    = wp_create_nonce( 'media-form' );
			$_REQUEST                = $_POST;

			self::assertWPError( $this->edits->prepare_subsize_request() );
			self::assertSame( $this->file, $this->edits->before_file_update( $replacement, $members['de'] ) );
			self::assertSame( $before, wp_get_attachment_metadata( $members['de'] ) );
			self::assertSame( $this->file, get_attached_file( $members['de'] ) );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$locker->close();
		}
	}

	public function test_busy_subsize_filter_preserves_the_requested_sizes(): void {
		$members = $this->group();
		$sizes   = array(
			'thumbnail' => array(
				'width'  => 150,
				'height' => 150,
				'crop'   => true,
			),
		);

		self::assertSame(
			$sizes,
			apply_filters( 'intermediate_image_sizes_advanced', $sizes, array(), $members['de'] )
		);
	}

	public function test_real_rotate_crop_restore_and_replace_keep_every_member_on_one_effective_file(): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$members  = $this->group();
		$metadata = wp_generate_attachment_metadata( $members['de'], $this->file );
		wp_update_attachment_metadata( $members['de'], $metadata );

		$rotated = $this->run_image_edit( $members['de'], array( array( 'r' => 90 ) ) );
		self::assertFalse( isset( $rotated->error ) );
		$rotated_file = get_attached_file( $members['de'] );
		self::assertNotSame( $this->file, $rotated_file );
		$this->assert_group_file_and_metadata_match( $members );

		$cropped = $this->run_image_edit(
			$members['en'],
			array(
				array(
					'c' => array(
						'x' => 0,
						'y' => 0,
						'w' => 16,
						'h' => 16,
						'r' => 1,
					),
				),
			)
		);
		self::assertFalse( isset( $cropped->error ) );
		$cropped_file = get_attached_file( $members['de'] );
		self::assertSame( 16, (int) wp_get_attachment_metadata( $members['de'] )['width'] );
		$this->assert_group_file_and_metadata_match( $members );

		$this->prepare_editor_request( $members['de'], 'restore' );
		$restored = wp_restore_image( $members['de'] );
		self::assertFalse( isset( $restored->error ) );
		$this->assert_group_file_and_metadata_match( $members );
		$this->edits->release_core_locks();

		$uploads     = wp_upload_dir();
		$replacement = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], 'real-replacement.png' );
		$this->write_png( $replacement );
		self::assertNotFalse( update_attached_file( $members['fr'] ?? $members['en'], $replacement ) );
		wp_update_attachment_metadata(
			$members['en'],
			wp_generate_attachment_metadata( $members['en'], $replacement )
		);
		$this->assert_group_file_and_metadata_match( $members );
		self::assertSame( $replacement, get_attached_file( $members['de'] ) );
		$this->edits->release_core_locks();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
		unlink( $replacement );
		foreach ( array_unique( array( $rotated_file, $cropped_file ) ) as $edited_file ) {
			if ( $this->file !== $edited_file && is_file( $edited_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $edited_file );
			}
		}
	}

	/**
	 * @return array<string, int>
	 */
	private function group(): array {
		global $wpdb;
		$uploads    = wp_upload_dir();
		$this->file = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], 'physical-edit.png' );
		$this->write_png( $this->file );
		add_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		try {
			$de = wp_insert_attachment(
				array(
					'post_title'     => 'German',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image/png',
				),
				$this->file
			);
			$en = wp_insert_attachment(
				array(
					'post_title'     => 'English',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image/png',
				),
				$this->file
			);
		} finally {
			remove_filter( 'pwmlang_should_translate_attachment', '__return_false' );
		}
		foreach ( array(
			'de' => $de,
			'en' => $en,
		) as $language => $id ) {
			update_attached_file( $id, $this->file );
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$wpdb->posts,
					$language,
					$id
				)
			);
		}
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );

		return array(
			'de' => $de,
			'en' => $en,
		);
	}

	private function assert_path_is_locked( string $file ): void {
		global $wpdb;
		$normalized = $this->paths->normalize( $file );
		self::assertIsString( $normalized );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertSame( 0, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
		} finally {
			$locker->close();
		}
	}

	private function assert_path_is_available( string $file ): void {
		global $wpdb;
		$normalized = $this->paths->normalize( $file );
		self::assertIsString( $normalized );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		} finally {
			$locker->close();
		}
	}

	private function write_png( string $file ): void {
		$image = imagecreatetruecolor( 32, 32 );
		self::assertNotFalse( $image );
		imagefilledrectangle( $image, 0, 0, 31, 31, imagecolorallocate( $image, 20, 80, 160 ) );
		imagepng( $image, $file );
	}

	/**
	 * @param array<int, array<string, mixed>> $history Image editor operations.
	 */
	private function run_image_edit( int $attachment_id, array $history ): object {
		$this->prepare_editor_request( $attachment_id, 'save' );
		$_REQUEST['history'] = wp_json_encode( $history );
		$_REQUEST['target']  = 'all';
		$result              = wp_save_image( $attachment_id );
		$_POST               = array();
		$_REQUEST            = array();
		$this->edits->release_core_locks();

		return $result;
	}

	private function prepare_editor_request( int $attachment_id, string $operation ): void {
		$_POST['action']      = 'image-editor';
		$_POST['do']          = $operation;
		$_POST['postid']      = (string) $attachment_id;
		$_POST['_ajax_nonce'] = wp_create_nonce( 'image_editor-' . $attachment_id );
		$_REQUEST             = $_POST;
		self::assertTrue( $this->edits->prepare_image_editor_request() );
	}

	/**
	 * @param array<string, int> $members Attachment group.
	 */
	private function assert_group_file_and_metadata_match( array $members ): void {
		$files    = array_map( 'get_attached_file', $members );
		$metadata = array_map( 'wp_get_attachment_metadata', $members );
		self::assertCount( 1, array_unique( $files ) );
		self::assertCount( 1, array_unique( array_map( 'serialize', $metadata ) ) );
	}
}

// phpcs:enable WordPress.Security.NonceVerification
