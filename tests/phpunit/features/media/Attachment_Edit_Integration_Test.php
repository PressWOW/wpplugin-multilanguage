<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Edit_Coordinator;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Translations\Post_Translations;

// phpcs:disable WordPress.Security.NonceVerification -- Tests construct and verify core AJAX payloads explicitly.

final class Attachment_Edit_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Post_Translations $translations;
	private Attachment_Metadata_Synchronizer $metadata;
	private Attachment_Edit_Coordinator $edits;
	private Attachment_Reference_Index $paths;
	private string $file = '';

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		foreach ( array( 'attachment_updated', 'wp_after_insert_post', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'wp_ajax_image-editor', 'wp_ajax_media-create-image-subsizes', 'wp_update_attachment_metadata', 'wp_save_image_editor_file', 'update_attached_file', 'intermediate_image_sizes_advanced', 'wp_get_attachment_metadata' ) as $hook ) {
			remove_all_filters( $hook );
		}
		$selection = array_combine(
			array( 'copy', 'link' ),
			array( array( 'title', 'caption', 'description', 'alt_text', 'parent' ), array( 'title', 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' ) )
		);
		$this->seed_languages( array( self::language( 'de', 'de_CH', 'DE', 'DE', position: 0 ), self::language( 'en', 'en_CH', 'EN', 'EN', position: 1 ) ), 'de', array( 'attachment' => 'linked' ), array(), array( 'attachment' => array( 'attachment' => $selection ) ) );

		$languages          = Test_Service_Factory::languages();
		$this->translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $languages->catalog, $languages->availability, new Cache_Versions(), $wpdb );
		$plan               = new Sync_Plan(
			Explicit_Dependency_Test_Factory::fields( post_id_mapper: fn( mixed $value, int $_source, int $_target, string $language ): int => $this->translations->get_translation( (int) $value, $language ) ?? 0 ),
			$languages->settings
		);
		$this->metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $this->translations, $plan, $wpdb );
		$this->paths        = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$this->edits        = Explicit_Dependency_Test_Factory::attachment_edit( $this->translations, $this->metadata, array( $this->paths, 'normalize' ), $wpdb );
		$this->metadata->register_hooks();
		$this->edits->register_hooks();
	}

	public function tear_down(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'wp_after_insert_post', 'delete_attachment', 'deleted_post', 'wp_save_image_editor_file', 'update_attached_file', 'wp_ajax_image-editor', 'wp_ajax_media-create-image-subsizes' ) as $hook ) {
			remove_all_filters( $hook );
		}
		$this->edits->release_core_locks();
		if ( '' !== $this->file && is_file( $this->file ) ) {
			wp_delete_file( $this->file );
		}
		parent::tear_down();
	}

	public function test_physical_edit_elects_one_member_once_and_propagates_final_metadata(): void {
		global $wpdb;

		$members  = $this->group();
		$calls    = array();
		$metadata = array_combine( array( 'file', 'width', 'height', 'sizes' ), array( get_post_meta( $members['de'], '_wp_attached_file', true ), 1200, 800, array() ) );
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$metadata_events = array();
		$listener        = static function ( mixed ...$arguments ) use ( &$metadata_events ): void {
			if ( array( 'metadata' ) === ( 'pwmlang_object_synchronized' === current_action() ? $arguments[3] : $arguments[2] ) ) {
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
			self::assertSame( array( $metadata, array( min( $members ) ), array() ), array( $result, $calls, $metadata_events ) );
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame( array( 'pwmlang_attachment_synchronized', 'pwmlang_object_synchronized' ), $metadata_events );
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

	public function test_configured_descriptive_link_and_field_selections_obey_configuration(): void {
		$members                       = $this->group();
		list( $parent_de, $parent_en ) = $this->with_filter( 'pwmlang_should_translate_attachment', '__return_false', fn(): array => array( $this->insert_attachment( 'German parent' ), $this->insert_attachment( 'English parent' ) ) );
		$this->link_pair( $parent_de, $parent_en );

		wp_update_post( array_combine( array( 'ID', 'post_title', 'post_excerpt', 'post_content', 'post_mime_type', 'post_parent' ), array( $members['en'], 'Shared title', 'Independent caption', 'Independent description', 'image/webp', $parent_en ) ) );
		update_post_meta( $members['en'], '_wp_attachment_image_alt', 'Independent alternative text' );
		update_post_meta( $members['en'], '_wp_original_image', 'original.png' );
		update_post_meta( $members['en'], '_wp_attachment_backup_sizes', array( 'full-orig' => array_combine( array( 'file', 'width', 'height' ), array( 'backup.png', 32, 32 ) ) ) );

		self::assertSame(
			array( $this->file, $this->file, 'Shared title', 'image/webp', $parent_en, $parent_de, '', '' ),
			array( get_attached_file( $members['de'] ), get_attached_file( $members['en'] ), get_post_field( 'post_title', $members['de'] ), get_post_field( 'post_mime_type', $members['de'] ), (int) get_post_field( 'post_parent', $members['en'] ), (int) get_post_field( 'post_parent', $members['de'] ), get_post_field( 'post_excerpt', $members['de'] ), get_post_field( 'post_content', $members['de'] ) )
		);
		self::assertSame(
			array( '', 'original.png', get_post_meta( $members['en'], '_wp_attachment_backup_sizes', true ) ),
			array( get_post_meta( $members['de'], '_wp_attachment_image_alt', true ), get_post_meta( $members['de'], '_wp_original_image', true ), get_post_meta( $members['de'], '_wp_attachment_backup_sizes', true ) )
		);
	}

	public function test_core_regeneration_editor_restore_and_replace_boundaries_use_the_shared_path_lock(): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$members  = $this->group();
		$metadata = $this->with_editor_post(
			$this->subsize_payload( $members['de'] ),
			function () use ( $members ): mixed {
				self::assertTrue( $this->edits->prepare_subsize_request() );
				return wp_generate_attachment_metadata( $members['de'], $this->file );
			}
		);
		self::assertIsArray( $metadata );
		wp_update_attachment_metadata( $members['de'], $metadata );
		foreach ( $members as $member ) {
			self::assertSame( $metadata, wp_get_attachment_metadata( $member ) );
		}
		$this->assert_locked_and_release( $this->file );

		self::assertNull( apply_filters( 'wp_save_image_editor_file', null, $this->file, new stdClass(), 'image/png', $members['en'] ) );
		$this->assert_locked_and_release( $this->file );

		$this->with_editor_post(
			$this->editor_payload( $members['de'], 'restore' ),
			function () use ( $members ): void {
				self::assertTrue( $this->edits->prepare_image_editor_request() );
				wp_get_attachment_metadata( $members['de'] );
			}
		);
		$this->assert_locked_and_release( $this->file );

		$replacement = $this->temp_png( 'physical-replacement.png' );
		try {
			self::assertSame( $replacement, apply_filters( 'update_attached_file', $replacement, $members['de'] ) );
			$this->assert_locked_and_release( $this->file, $replacement );
		} finally {
			wp_delete_file( $replacement );
		}
	}

	/** @dataProvider provide_invalid_editor_requests */
	public function test_invalid_or_array_shaped_editor_parameters_fail_without_locking_or_mutating( string $method, string $id_key, bool $array_id, mixed $operation, string $nonce_mode, bool $with_action ): void {
		$id      = $this->group()['de'];
		$before  = wp_get_attachment_metadata( $id );
		$payload = array( $id_key => $array_id ? array( (string) $id ) : (string) $id );
		if ( $with_action ) {
			$payload['action'] = 'image-editor';
		}
		if ( null !== $operation ) {
			$payload['do'] = $operation;
		}
		if ( 'missing' !== $nonce_mode ) {
			$nonce                  = wp_create_nonce( 'postid' === $id_key ? 'image_editor-' . $id : 'media-form' );
			$payload['_ajax_nonce'] = 'array' === $nonce_mode ? array( $nonce ) : $nonce;
		}

		self::assertFalse( $this->with_editor_post( $payload, fn(): mixed => $this->edits->{$method}() ) );
		$this->path_lock( $this->file, static function (): void {} );
		self::assertSame( $before, wp_get_attachment_metadata( $id ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: mixed, 4: string, 5: bool}> */
	public static function provide_invalid_editor_requests(): array {
		return array(
			'missing_nonce_restore'   => array( 'prepare_image_editor_request', 'postid', false, 'restore', 'missing', true ),
			'array_do_operation'      => array( 'prepare_image_editor_request', 'postid', false, array( 'restore' ), 'valid', false ),
			'array_editor_nonce'      => array( 'prepare_image_editor_request', 'postid', false, 'restore', 'array', false ),
			'array_subsize_nonce'     => array( 'prepare_subsize_request', 'attachment_id', false, null, 'array', false ),
			'array_subsize_object_id' => array( 'prepare_subsize_request', 'attachment_id', true, null, 'valid', false ),
		);
	}

	/** @dataProvider provide_frozen_lock_cases */
	public function test_busy_path_lock_freezes_editor_subsize_and_replacement_requests( string $mode ): void {
		$members = $this->group();
		$before  = wp_get_attachment_metadata( $members['de'] );
		$this->path_lock(
			$this->file,
			function () use ( $members, $before, $mode ): void {
				if ( 'editor_save' === $mode ) {
					$result = $this->with_editor_post( $this->editor_payload( $members['en'], 'save' ), fn(): bool|WP_Error => $this->edits->prepare_image_editor_request() );
				} else {
					$result = $this->with_editor_post( $this->subsize_payload( $members['de'] ), fn(): bool|WP_Error => $this->edits->prepare_subsize_request() );
					self::assertSame( $this->file, $this->edits->before_file_update( dirname( $this->file ) . '/blocked-replacement.png', $members['de'] ) );
				}
				self::assertWPError( $result );
				self::assertSame( 'pwmlang_attachment_frozen', $result->get_error_code() );
				self::assertSame( $before, wp_get_attachment_metadata( $members['de'] ) );
				self::assertSame( $this->file, get_attached_file( $members['de'] ) );
			}
		);
	}

	/** @return array<string, array{0: string}> */
	public static function provide_frozen_lock_cases(): array {
		return array(
			'editor_save'             => array( 'editor_save' ),
			'subsize_and_replacement' => array( 'subsize_and_replacement' ),
		);
	}

	public function test_busy_subsize_filter_preserves_the_requested_sizes(): void {
		$members = $this->group();
		$sizes   = array( 'thumbnail' => array_combine( array( 'width', 'height', 'crop' ), array( 150, 150, true ) ) );
		self::assertSame( $sizes, apply_filters( 'intermediate_image_sizes_advanced', $sizes, array(), $members['de'] ) );
	}

	public function test_real_rotate_crop_restore_and_replace_keep_every_member_on_one_effective_file(): void {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$members = $this->group();
		wp_update_attachment_metadata( $members['de'], wp_generate_attachment_metadata( $members['de'], $this->file ) );

		$rotated = $this->run_image_edit( $members['de'], array( array( 'r' => 90 ) ) );
		self::assertFalse( isset( $rotated->error ) );
		$rotated_file = get_attached_file( $members['de'] );
		self::assertNotSame( $this->file, $rotated_file );
		$this->assert_group_file_and_metadata_match( $members );

		$cropped = $this->run_image_edit( $members['en'], array( array( 'c' => array_combine( array( 'x', 'y', 'w', 'h', 'r' ), array( 0, 0, 16, 16, 1 ) ) ) ) );
		self::assertFalse( isset( $cropped->error ) );
		$cropped_file = get_attached_file( $members['de'] );
		self::assertSame( 16, (int) wp_get_attachment_metadata( $members['de'] )['width'] );
		$this->assert_group_file_and_metadata_match( $members );

		self::assertFalse( isset( $this->run_image_edit( $members['de'] )->error ) );
		$this->assert_group_file_and_metadata_match( $members );

		$replacement = $this->temp_png( 'real-replacement.png' );
		try {
			self::assertNotFalse( update_attached_file( $members['en'], $replacement ) );
			wp_update_attachment_metadata( $members['en'], wp_generate_attachment_metadata( $members['en'], $replacement ) );
			$this->assert_group_file_and_metadata_match( $members );
			self::assertSame( $replacement, get_attached_file( $members['de'] ) );
			$this->edits->release_core_locks();
		} finally {
			wp_delete_file( $replacement );
			foreach ( array_unique( array( $rotated_file, $cropped_file ) ) as $edited_file ) {
				if ( $this->file !== $edited_file && is_file( $edited_file ) ) {
					wp_delete_file( $edited_file );
				}
			}
		}
	}

	/** @return array<string, int> */
	private function group(): array {
		$this->file = $this->temp_png( 'physical-edit.png' );
		$members    = $this->with_filter( 'pwmlang_should_translate_attachment', '__return_false', fn(): array => array_combine( array( 'de', 'en' ), array( $this->insert_attachment( 'German', $this->file, 'image/png' ), $this->insert_attachment( 'English', $this->file, 'image/png' ) ) ) );
		foreach ( $members as $id ) {
			update_attached_file( $id, $this->file );
		}
		$this->link_pair( $members['de'], $members['en'] );
		return $members;
	}

	private function insert_attachment( string $title, string $file = '', string $mime = '' ): int {
		$args = array_combine( array( 'post_title', 'post_status' ), array( $title, 'inherit' ) );
		if ( '' !== $mime ) {
			$args['post_mime_type'] = $mime;
		}
		return '' !== $file ? wp_insert_attachment( $args, $file ) : wp_insert_attachment( $args );
	}

	private function link_pair( int $de_id, int $en_id ): void {
		$this->set_post_language( $de_id, 'de' );
		$this->set_post_language( $en_id, 'en' );
		$this->translations->attach( $de_id, 'de' );
		$this->translations->attach( $en_id, 'en', $de_id );
	}

	private function temp_png( string $name ): string {
		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $name );
		$image   = imagecreatetruecolor( 32, 32 );
		self::assertNotFalse( $image );
		imagefilledrectangle( $image, 0, 0, 31, 31, imagecolorallocate( $image, 20, 80, 160 ) );
		imagepng( $image, $file );
		return $file;
	}

	private function with_editor_post( array $payload, callable $callback ): mixed {
		$_POST    = $payload;
		$_REQUEST = $payload;
		try {
			return $callback();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	private function path_lock( string $file, ?callable $while_held = null, int $expected = 1 ): void {
		global $wpdb;

		$normalized = $this->paths->normalize( $file );
		self::assertIsString( $normalized );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertSame( $expected, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
			if ( 1 === $expected ) {
				try {
					if ( null !== $while_held ) {
						$while_held();
					}
				} finally {
					$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			}
		} finally {
			$locker->close();
		}
	}

	private function assert_locked_and_release( string ...$files ): void {
		foreach ( $files as $file ) {
			$this->path_lock( $file, null, 0 );
		}
		$this->edits->release_core_locks();
	}

	/** @param array<int, array<string, mixed>>|null $history */
	private function run_image_edit( int $attachment_id, ?array $history = null ): object {
		$payload = $this->editor_payload( $attachment_id, null === $history ? 'restore' : 'save' );
		if ( null !== $history ) {
			$payload['history'] = wp_json_encode( $history );
			$payload['target']  = 'all';
		}
		$result = $this->with_editor_post(
			$payload,
			function () use ( $attachment_id, $history ): object {
				self::assertTrue( $this->edits->prepare_image_editor_request() );
				return null === $history ? wp_restore_image( $attachment_id ) : wp_save_image( $attachment_id );
			}
		);
		$this->edits->release_core_locks();
		return $result;
	}

	/** @return array<string, string> */
	private function editor_payload( int $attachment_id, string $operation ): array {
		return array_combine( array( 'action', 'do', 'postid', '_ajax_nonce' ), array( 'image-editor', $operation, (string) $attachment_id, wp_create_nonce( 'image_editor-' . $attachment_id ) ) );
	}

	/** @return array<string, string> */
	private function subsize_payload( int $attachment_id ): array {
		return array_combine( array( 'attachment_id', '_ajax_nonce' ), array( (string) $attachment_id, wp_create_nonce( 'media-form' ) ) );
	}

	/** @param array<string, int> $members */
	private function assert_group_file_and_metadata_match( array $members ): void {
		self::assertCount( 1, array_unique( array_map( 'get_attached_file', $members ) ) );
		self::assertCount( 1, array_unique( array_map( 'serialize', array_map( 'wp_get_attachment_metadata', $members ) ) ) );
	}
}

// phpcs:enable WordPress.Security.NonceVerification
