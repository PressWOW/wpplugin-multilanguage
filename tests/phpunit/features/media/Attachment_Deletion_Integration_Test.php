<?php
/**
 * Attachment file deletion integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;

/**
 * Verifies exact-path shared-file retention independent of healthy groups.
 */
final class Attachment_Deletion_Integration_Test extends WP_UnitTestCase {

	private Attachment_Deletion_Protector $protector;

	private Attachment_Reference_Index $paths;

	/**
	 * @var array<int, string>
	 */
	private array $files = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		remove_all_filters( 'pre_delete_attachment' );
		remove_all_actions( 'delete_attachment' );
		remove_all_actions( 'deleted_post' );
		remove_all_filters( 'wp_delete_file' );
		update_option(
			Attachment_Reference_Index::VERSION_OPTION,
			Attachment_Reference_Index::VERSION,
			false
		);
		$this->paths     = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$this->protector = new Attachment_Deletion_Protector( $wpdb, $this->paths );
		$this->protector->register_hooks();
	}

	public function tear_down(): void {
		remove_filter( 'pre_delete_attachment', array( $this->protector, 'prepare_deletion' ), PHP_INT_MIN );
		remove_action( 'delete_attachment', array( $this->protector, 'capture_deletion' ), 1 );
		remove_filter( 'wp_delete_file', array( $this->protector, 'delete_or_preserve' ), PHP_INT_MIN );
		remove_action( 'deleted_post', array( $this->protector, 'finalize_deletion' ), PHP_INT_MAX );
		$this->protector->release_all();
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	public function test_ungrouped_shared_original_survives_until_final_reference(): void {
		$file   = $this->file( 'shared-delete.txt' );
		$first  = $this->attachment( $file );
		$second = $this->attachment( $file );

		self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $first, true ) );
		self::assertFileExists( $file, 'A detached attachment metadata reference must protect the file.' );
		self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $second, true ) );
		self::assertFileDoesNotExist( $file );
	}

	public function test_preserved_and_deleted_actions_have_exact_paths_and_contain_observers(): void {
		$file      = $this->file( 'lifecycle-delete.txt' );
		$first     = $this->attachment( $file );
		$second    = $this->attachment( $file );
		$events    = array();
		$failures  = array();
		$preserved = static function ( string $path ) use ( &$events ): void {
			$events[] = array( 'preserved', $path );
		};
		$deleted   = static function ( string $path ) use ( &$events ): void {
			$events[] = array( 'deleted', $path );
		};
		$throwing  = static function (): void {
			throw new RuntimeException( 'synthetic file observer failure' );
		};
		$failed    = static function ( string $hook, Throwable $error ) use ( &$failures ): void {
			$failures[] = array( $hook, $error->getMessage() );
		};
		add_action( 'pwmlang_attachment_file_preserved', $preserved, 10, 1 );
		add_action( 'pwmlang_attachment_file_deleted', $deleted, 10, 1 );
		add_action( 'pwmlang_attachment_file_deleted', $throwing, 20, 1 );
		add_action( 'pwmlang_lifecycle_observer_failed', $failed, 10, 2 );
		try {
			wp_delete_attachment( $first, true );
			wp_delete_attachment( $second, true );
			$path = wp_normalize_path( $file );
			self::assertSame( array( array( 'preserved', $path ), array( 'deleted', $path ) ), $events );
			self::assertSame(
				array( array( 'pwmlang_attachment_file_deleted', 'synthetic file observer failure' ) ),
				$failures
			);
		} finally {
			remove_action( 'pwmlang_attachment_file_preserved', $preserved, 10 );
			remove_action( 'pwmlang_attachment_file_deleted', $deleted, 10 );
			remove_action( 'pwmlang_attachment_file_deleted', $throwing, 20 );
			remove_action( 'pwmlang_lifecycle_observer_failed', $failed, 10 );
		}
	}

	public function test_original_derivative_original_image_and_backup_paths_are_all_reference_aware(): void {
		$file       = $this->file( 'matrix.jpg' );
		$derivative = $this->file( 'matrix-100x100.jpg' );
		$original   = $this->file( 'matrix-original.jpg' );
		$backup     = $this->file( 'matrix-backup.jpg' );
		$metadata   = array(
			'file'           => basename( $file ),
			'width'          => 400,
			'height'         => 300,
			'original_image' => basename( $original ),
			'sizes'          => array(
				'thumbnail' => array(
					'file'   => basename( $derivative ),
					'width'  => 100,
					'height' => 100,
				),
			),
		);
		$backups    = array(
			'full-orig' => array(
				'file'   => basename( $backup ),
				'width'  => 400,
				'height' => 300,
			),
		);
		$first      = $this->attachment( $file, $metadata, $backups );
		$second     = $this->attachment( $file, $metadata, $backups );

		wp_delete_attachment( $first, true );
		foreach ( array( $file, $derivative, $original, $backup ) as $path ) {
			self::assertFileExists( $path );
		}

		wp_delete_attachment( $second, true );
		foreach ( array( $file, $derivative, $original, $backup ) as $path ) {
			self::assertFileDoesNotExist( $path );
		}
	}

	public function test_normalization_rejects_traversal_and_paths_outside_uploads(): void {
		$uploads = wp_get_upload_dir();

		self::assertNull( $this->paths->normalize( $uploads['basedir'] . '/../outside.txt' ) );
		self::assertNull( $this->paths->normalize( '/tmp/not-an-upload.txt' ) );
	}

	public function test_path_resolver_keeps_core_occurrences_and_explicit_paths_distinct(): void {
		$file       = $this->file( 'resolver-main.jpg' );
		$derivative = $this->file( 'resolver-size.jpg' );
		$thumb      = $this->file( 'resolver-thumb.jpg' );
		$standalone = $this->file( 'resolver-original.jpg' );
		$attachment = $this->attachment(
			$file,
			array(
				'file'  => basename( $file ),
				'thumb' => basename( $thumb ),
				'sizes' => array(
					'one' => array( 'file' => basename( $derivative ) ),
					'two' => array( 'file' => basename( $derivative ) ),
				),
			)
		);
		update_post_meta( $attachment, '_wp_original_image', basename( $standalone ) );
		$resolver    = $this->paths;
		$occurrences = $resolver->deletion_path_occurrences( $attachment );
		$explicit    = $resolver->explicit_deletion_paths( $attachment, $occurrences );

		self::assertSame( 1, $occurrences[ wp_normalize_path( $file ) ] );
		self::assertSame( 2, $occurrences[ wp_normalize_path( $derivative ) ] );
		self::assertEqualsCanonicalizing(
			array( wp_normalize_path( $thumb ), wp_normalize_path( $standalone ) ),
			$explicit
		);
		self::assertEqualsCanonicalizing(
			array(
				wp_normalize_path( $file ),
				wp_normalize_path( $derivative ),
				wp_normalize_path( $thumb ),
				wp_normalize_path( $standalone ),
			),
			$resolver->paths_for_attachment( $attachment )
		);
	}

	public function test_explicit_collaborators_preserve_facade_index_queries(): void {
		global $wpdb;

		$file       = $this->file( 'injected-reference.jpg' );
		$attachment = $this->attachment( $file );
		$references = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$protector  = new Attachment_Deletion_Protector( $wpdb, $references );
		$normalized = $references->normalize( $file );
		self::assertIsString( $normalized );

		self::assertTrue( $references->index_attachment( $attachment ) );
		self::assertSame( $normalized, $references->normalize( $file ) );
		self::assertSame( array( $normalized ), $references->paths_for_attachment( $attachment ) );
		self::assertTrue( $protector->path_is_referenced( $file ) );

		$references->delete_attachment( $attachment );
		self::assertFalse( $protector->path_is_referenced( $file ) );
	}

	public function test_competing_path_owner_fails_closed_without_unlinking(): void {
		global $wpdb;
		$file       = $this->file( 'concurrent-delete.txt' );
		$attachment = $this->attachment( $file );
		$post       = get_post( $attachment );
		self::assertInstanceOf( WP_Post::class, $post );

		$normalized = $this->paths->normalize( $file );
		self::assertIsString( $normalized );
		$lock   = 'pwmlang_media_delete_' . md5( $wpdb->prefix . '|' . $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 ) ) );
		try {
			self::assertFalse( $this->protector->prepare_deletion( null, $post, true ) );
			self::assertFileExists( $file );
			self::assertNotNull( get_post( $attachment ) );
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$locker->close();
		}
	}

	public function test_partial_multi_path_lock_failure_drains_duplicate_reservations(): void {
		global $wpdb;
		$reserved   = $this->file( 'a-duplicate-reservation.jpg' );
		$main       = $this->file( 'm-partial-main.jpg' );
		$busy       = $this->file( 'z-busy-reservation.jpg' );
		$attachment = $this->attachment(
			$main,
			array(
				'file'  => basename( $main ),
				'sizes' => array(
					'one' => array( 'file' => basename( $reserved ) ),
					'two' => array( 'file' => basename( $reserved ) ),
				),
			),
			array(
				'full-orig' => array( 'file' => basename( $busy ) ),
			)
		);
		$post       = get_post( $attachment );
		self::assertInstanceOf( WP_Post::class, $post );
		$busy_path = $this->paths->normalize( $busy );
		self::assertIsString( $busy_path );
		$busy_lock = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $busy_path );
		$locker    = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $busy_lock, 0 ) ) );
		try {
			self::assertFalse( $this->protector->prepare_deletion( null, $post, true ) );
			$this->assert_path_lock_is_released( $reserved );
			$this->assert_path_lock_is_released( $main );
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $busy_lock ) );
			$locker->close();
		}
	}

	public function test_nested_deletions_release_the_shared_path_only_after_final_callback(): void {
		global $wpdb;
		$file   = $this->file( 'nested-delete.txt' );
		$first  = $this->attachment( $file );
		$second = $this->attachment( $file );
		$post_1 = get_post( $first );
		$post_2 = get_post( $second );
		self::assertInstanceOf( WP_Post::class, $post_1 );
		self::assertInstanceOf( WP_Post::class, $post_2 );
		self::assertNull( $this->protector->prepare_deletion( null, $post_1, true ) );
		self::assertNull( $this->protector->prepare_deletion( null, $post_2, true ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $first ), array( '%d' ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $second ), array( '%d' ) );

		self::assertSame( '', $this->protector->delete_or_preserve( $file ) );
		self::assertFileExists( $file );
		self::assertSame( '', $this->protector->delete_or_preserve( $file ) );
		self::assertFileDoesNotExist( $file );
	}

	public function test_duplicate_normalized_metadata_paths_never_bypass_the_reservation(): void {
		global $wpdb;
		$file       = $this->file( 'duplicate-callback.jpg' );
		$derivative = $this->file( 'duplicate-callback-100x100.jpg' );
		$metadata   = array(
			'file'   => basename( $file ),
			'width'  => 400,
			'height' => 300,
			'sizes'  => array(
				'one' => array(
					'file'   => basename( $derivative ),
					'width'  => 100,
					'height' => 100,
				),
				'two' => array(
					'file'   => basename( $derivative ),
					'width'  => 100,
					'height' => 100,
				),
			),
		);
		$id         = $this->attachment( $file, $metadata );
		$post       = get_post( $id );
		self::assertInstanceOf( WP_Post::class, $post );
		self::assertNull( $this->protector->prepare_deletion( null, $post, true ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $id ), array( '%d' ) );

		self::assertSame( '', $this->protector->delete_or_preserve( $derivative ) );
		self::assertFileExists( $derivative );
		self::assertSame( '', $this->protector->delete_or_preserve( $derivative ) );
		self::assertFileDoesNotExist( $derivative );
	}

	public function test_standalone_original_image_meta_is_explicitly_deleted_after_final_reference(): void {
		$file       = $this->file( 'standalone-main.jpg' );
		$standalone = $this->file( 'standalone-original.jpg' );
		$first      = $this->attachment( $file );
		$second     = $this->attachment( $file );
		update_post_meta( $first, '_wp_original_image', basename( $standalone ) );
		update_post_meta( $second, '_wp_original_image', basename( $standalone ) );

		wp_delete_attachment( $first, true );
		self::assertFileExists( $standalone );
		wp_delete_attachment( $second, true );
		self::assertFileDoesNotExist( $standalone );
	}

	public function test_sequential_shared_deletes_finalize_core_skipped_thumb_and_duplicate_size_callbacks(): void {
		global $wpdb;
		$file       = $this->file( 'callback-accounting-main.jpg' );
		$thumb      = $this->file( 'callback-accounting-thumb.jpg' );
		$derivative = $this->file( 'callback-accounting-size.jpg' );
		$metadata   = array(
			'file'   => basename( $file ),
			'thumb'  => basename( $thumb ),
			'width'  => 400,
			'height' => 300,
			'sizes'  => array(
				'one' => array(
					'file'   => basename( $derivative ),
					'width'  => 10,
					'height' => 10,
				),
				'two' => array(
					'file'   => basename( $derivative ),
					'width'  => 20,
					'height' => 20,
				),
			),
		);
		$first      = $this->attachment( $file, $metadata );
		$second     = $this->attachment( $file, $metadata );

		wp_delete_attachment( $first, true );
		self::assertFileExists( $thumb );
		self::assertFileExists( $derivative );
		$this->assert_path_lock_is_released( $thumb );
		$this->assert_path_lock_is_released( $derivative );

		wp_delete_attachment( $second, true );
		self::assertFileDoesNotExist( $thumb );
		self::assertFileDoesNotExist( $derivative );
		$this->assert_path_lock_is_released( $thumb );
		$this->assert_path_lock_is_released( $derivative );
	}

	public function test_duplicate_callbacks_emit_only_one_truthful_final_event(): void {
		global $wpdb;
		$file       = $this->file( 'event-main.jpg' );
		$derivative = $this->file( 'event-duplicate.jpg' );
		$id         = $this->attachment(
			$file,
			array(
				'file'   => basename( $file ),
				'width'  => 400,
				'height' => 300,
				'sizes'  => array(
					'one' => array(
						'file'   => basename( $derivative ),
						'width'  => 10,
						'height' => 10,
					),
					'two' => array(
						'file'   => basename( $derivative ),
						'width'  => 10,
						'height' => 10,
					),
				),
			)
		);
		$events     = array();
		$preserved  = static function ( string $path ) use ( &$events ): void {
			$events[] = array( 'preserved', $path );
		};
		$deleted    = static function ( string $path ) use ( &$events ): void {
			$events[] = array( 'deleted', $path );
		};
		add_action( 'pwmlang_attachment_file_preserved', $preserved );
		add_action( 'pwmlang_attachment_file_deleted', $deleted );
		try {
			$post = get_post( $id );
			self::assertInstanceOf( WP_Post::class, $post );
			$this->protector->prepare_deletion( null, $post, true );
			$wpdb->delete( $wpdb->posts, array( 'ID' => $id ), array( '%d' ) );
			$this->protector->delete_or_preserve( $derivative );
			self::assertSame( array(), $events );
			$this->protector->delete_or_preserve( $derivative );
			self::assertSame( array( array( 'deleted', wp_normalize_path( $derivative ) ) ), $events );
		} finally {
			remove_action( 'pwmlang_attachment_file_preserved', $preserved );
			remove_action( 'pwmlang_attachment_file_deleted', $deleted );
		}
	}

	public function test_many_derivatives_use_one_bounded_reference_candidate_query(): void {
		global $wpdb;
		$file  = $this->file( 'query-budget-main.jpg' );
		$sizes = array();
		for ( $index = 0; $index < 40; ++$index ) {
			$name = 'query-budget-' . $index . '.jpg';
			$this->file( $name );
			$sizes[ 'size-' . $index ] = array(
				'file'   => $name,
				'width'  => 10 + $index,
				'height' => 10 + $index,
			);
		}
		$attachment = $this->attachment(
			$file,
			array(
				'file'  => basename( $file ),
				'sizes' => $sizes,
			)
		);
		$unrelated  = wp_insert_attachment(
			array(
				'post_title'  => 'unrelated reference corpus',
				'post_status' => 'inherit',
			)
		);
		for ( $index = 0; $index < 200; ++$index ) {
			add_post_meta(
				(int) $unrelated,
				'_wp_attachment_metadata',
				array(
					'file'  => 'unrelated-' . $index . '.jpg',
					'sizes' => array(
						'thumbnail' => array( 'file' => 'unrelated-thumb-' . $index . '.jpg' ),
					),
				)
			);
		}

		$reference_queries = 0;
		$wildcard_queries  = 0;
		$counter           = static function ( string $query ) use ( &$reference_queries, &$wildcard_queries ): string {
			if ( str_contains( $query, 'pwmlang_attachment_file_references' ) && str_contains( $query, 'path_hash IN' ) ) {
				++$reference_queries;
			}
			if ( str_contains( $query, 'meta_value LIKE' ) ) {
				++$wildcard_queries;
			}
			return $query;
		};
		add_filter( 'query', $counter );
		try {
			self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $attachment, true ) );
		} finally {
			remove_filter( 'query', $counter );
		}

		self::assertSame( 1, $reference_queries, 'All candidate paths must share one exact reference snapshot.' );
		self::assertSame( 0, $wildcard_queries, 'Deletion must never scan wildcard metadata under its file locks.' );
	}

	public function test_incomplete_reference_index_fails_closed_until_bounded_backfill_finishes(): void {
		global $wpdb;

		$file       = $this->file( 'reference-backfill.jpg' );
		$attachment = $this->attachment( $file );
		$table      = $wpdb->prefix . 'pwmlang_attachment_file_references';
		$wpdb->delete( $table, array( 'attachment_id' => $attachment ), array( '%d' ) );
		delete_option( Attachment_Reference_Index::VERSION_OPTION );

		self::assertTrue( $this->protector->path_is_referenced( $file ) );

		$store   = Job_Store_Test_Factory::create( $wpdb );
		$index   = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$handler = Explicit_Dependency_Test_Factory::attachment_reference_backfill( $index, $store, $wpdb );
		$job     = Job::create(
			'attachment-reference-backfill',
			array(
				'index_version'    => Attachment_Reference_Index::VERSION,
				'index_generation' => $index->generation(),
			),
			'reference-backfill-test'
		);
		do {
			$job = $handler->process( $job->start(), 500 );
		} while ( ! $job->is_terminal() );

		self::assertSame( 'complete', $job->status() );
		self::assertSame(
			Attachment_Reference_Index::VERSION,
			get_option( Attachment_Reference_Index::VERSION_OPTION )
		);
		self::assertSame(
			1,
			(int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE attachment_id = %d', $table, $attachment )
			)
		);
	}

	public function test_backfill_cannot_publish_completeness_after_concurrent_invalidation(): void {
		global $wpdb;

		$index      = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$generation = $index->generation();
		$index->mark_incomplete();
		$handler = Explicit_Dependency_Test_Factory::attachment_reference_backfill( $index, Job_Store_Test_Factory::create( $wpdb ), $wpdb );
		$job     = Job::create(
			'attachment-reference-backfill',
			array(
				'index_version'    => Attachment_Reference_Index::VERSION,
				'index_generation' => $generation,
			),
			'reference-backfill-stale-generation-test'
		);

		$completed = $handler->process( $job->start(), 500 );

		self::assertTrue( $completed->is_terminal() );
		self::assertNotSame(
			Attachment_Reference_Index::VERSION,
			get_option( Attachment_Reference_Index::VERSION_OPTION )
		);
	}

	public function test_reference_index_initializer_only_versions_an_empty_attachment_set(): void {
		global $wpdb;

		$index       = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$initializer = new Attachment_Reference_Index_Initializer( $wpdb, $index );
		delete_option( Attachment_Reference_Index::VERSION_OPTION );
		$initializer->initialize();
		self::assertSame(
			Attachment_Reference_Index::VERSION,
			get_option( Attachment_Reference_Index::VERSION_OPTION )
		);

		$attachment_id = wp_insert_attachment(
			array(
				'post_title'  => 'Unindexed attachment',
				'post_status' => 'inherit',
			)
		);
		self::assertIsInt( $attachment_id );
		delete_option( Attachment_Reference_Index::VERSION_OPTION );
		$initializer->initialize();
		self::assertFalse( get_option( Attachment_Reference_Index::VERSION_OPTION, false ) );
	}

	public function test_reference_index_initializer_cannot_overwrite_concurrent_invalidation(): void {
		global $wpdb;

		$index       = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$initializer = new Attachment_Reference_Index_Initializer(
			$wpdb,
			$index,
			static function () use ( $index ): void {
				$index->mark_incomplete();
			}
		);
		delete_option( Attachment_Reference_Index::VERSION_OPTION );

		$initializer->initialize();

		self::assertFalse( get_option( Attachment_Reference_Index::VERSION_OPTION, false ) );
	}

	public function test_reference_index_tracks_attachment_metadata_replacement(): void {
		global $wpdb;

		$old        = $this->file( 'reference-old.jpg' );
		$new        = $this->file( 'reference-new.jpg' );
		$attachment = $this->attachment( $old );
		$table      = $wpdb->prefix . 'pwmlang_attachment_file_references';

		update_attached_file( $attachment, $new );
		$paths = $wpdb->get_col( $wpdb->prepare( 'SELECT path FROM %i WHERE attachment_id = %d', $table, $attachment ) );
		self::assertCount( 1, $paths );
		self::assertStringEndsWith( basename( $new ), (string) $paths[0] );
	}

	public function test_reference_scan_rejects_objects_from_serialized_metadata(): void {
		global $wpdb;
		$file        = $this->file( 'unsafe-serialized-reference.jpg' );
		$attachment  = wp_insert_attachment(
			array(
				'post_title'  => 'unsafe metadata reference',
				'post_status' => 'inherit',
			)
		);
		$value       = new stdClass();
		$value->file = basename( $file );
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $attachment,
				'meta_key'   => '_wp_attachment_metadata',
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deliberately hostile legacy database fixture.
				'meta_value' => serialize( $value ),
			),
			array( '%d', '%s', '%s' )
		);

		self::assertFalse( $this->protector->path_is_referenced( $file ) );
	}

	public function test_true_concurrent_final_deletions_remove_the_file_exactly_once(): void {
		// phpcs:disable -- This integration test requires real local process and filesystem IPC.
		global $wpdb;
		self::assertTrue( function_exists( 'proc_open' ) );
		$file   = $this->file( 'concurrent-final.txt' );
		$first  = $this->attachment( $file );
		$second = $this->attachment( $file );
		$dir    = sys_get_temp_dir() . '/pwmlang-media-' . wp_generate_uuid4();
		mkdir( $dir );
		$start   = $dir . '/start';
		$results = array( $dir . '/first.json', $dir . '/second.json' );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$processes = array();
		try {
			foreach ( array( $first, $second ) as $index => $attachment_id ) {
				$command     = array(
					...pwmlang_php_worker_prefix(),
					dirname( __DIR__, 3 ) . '/helpers/concurrent-attachment-delete-worker.php',
					ABSPATH,
					(string) $attachment_id,
					$start,
					$results[ $index ],
				);
				$processes[] = proc_open( $command, array(), $pipes );
				self::assertIsResource( $processes[ $index ] );
			}
			file_put_contents( $start, 'go' );
			foreach ( $processes as $process ) {
				self::assertSame( 0, proc_close( $process ) );
			}
			foreach ( $results as $result_file ) {
				$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
				self::assertTrue( $result['deleted'] );
				self::assertFalse( $result['exists'] );
			}
			self::assertFileDoesNotExist( $file );
		} finally {
			foreach ( array_merge( array( $start ), $results ) as $temporary ) {
				if ( is_file( $temporary ) ) {
					unlink( $temporary );
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
			$wpdb->delete( $wpdb->posts, array( 'ID' => $first ), array( '%d' ) );
			$wpdb->delete( $wpdb->posts, array( 'ID' => $second ), array( '%d' ) );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
		// phpcs:enable
	}

	/**
	 * @param array<string, mixed> $metadata Metadata.
	 * @param array<string, mixed> $backups Backup sizes.
	 */
	private function attachment( string $file, array $metadata = array(), array $backups = array() ): int {
		$id = wp_insert_attachment(
			array(
				'post_title'     => basename( $file ),
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
			),
			$file
		);
		update_attached_file( $id, $file );
		if ( array() !== $metadata ) {
			$metadata['file'] = get_post_meta( $id, '_wp_attached_file', true );
			wp_update_attachment_metadata( $id, $metadata );
		}
		if ( array() !== $backups ) {
			update_post_meta( $id, '_wp_attachment_backup_sizes', $backups );
		}

		return $id;
	}

	private function file( string $name ): string {
		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture setup.
		file_put_contents( $file, 'file deletion fixture' );
		$this->files[] = $file;

		return $file;
	}

	private function assert_path_lock_is_released( string $file ): void {
		global $wpdb;
		$path = $this->paths->normalize( $file );
		self::assertIsString( $path );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $path );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ) );
		$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$locker->close();
	}
}
