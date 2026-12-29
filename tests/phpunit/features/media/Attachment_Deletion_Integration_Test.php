<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;

final class Attachment_Deletion_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Attachment_Deletion_Protector $protector;
	private Attachment_Reference_Index $paths;
	/** @var array<int, string> */
	private array $files = array();

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		array_map( 'remove_all_filters', array( 'pre_delete_attachment', 'delete_attachment', 'deleted_post', 'wp_delete_file' ) );
		update_option( Attachment_Reference_Index::VERSION_OPTION, Attachment_Reference_Index::VERSION, false );
		$this->paths     = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$this->protector = new Attachment_Deletion_Protector( $wpdb, $this->paths );
		$this->protector->register_hooks();
	}

	public function tear_down(): void {
		array_map( 'remove_all_filters', array( 'pre_delete_attachment', 'delete_attachment', 'deleted_post', 'wp_delete_file' ) );
		$this->protector->release_all();
		array_map( static fn( string $f ) => is_file( $f ) ? wp_delete_file( $f ) : null, $this->files );
		parent::tear_down();
	}

	/** @dataProvider provide_shared_retention_cases */
	public function test_shared_files_survive_until_final_reference( string $scenario ): void {
		$file       = $this->file( $scenario . '-main.jpg' );
		$metadata   = array();
		$backups    = array();
		$standalone = '';
		$tracked    = array( $file );
		if ( 'full_matrix' === $scenario ) {
			list( $derivative, $original, $backup ) = array( $this->file( 'matrix-100x100.jpg' ), $this->file( 'matrix-original.jpg' ), $this->file( 'matrix-backup.jpg' ) );
			$metadata                               = $this->build_metadata( $file, array( 'thumbnail' => $derivative ), array( 'original_image' => basename( $original ) ) );
			$backups                                = array( 'full-orig' => array_combine( array( 'file', 'width', 'height' ), array( basename( $backup ), 400, 300 ) ) );
			$tracked                                = array( $file, $derivative, $original, $backup );
		} elseif ( 'standalone_original_image' === $scenario ) {
			$standalone = $this->file( 'standalone-original.jpg' );
			$tracked    = array( $standalone );
		} elseif ( 'skipped_thumb_and_duplicates' === $scenario ) {
			list( $thumb, $derivative ) = array( $this->file( 'callback-accounting-thumb.jpg' ), $this->file( 'callback-accounting-size.jpg' ) );
			$metadata                   = $this->build_metadata( $file, self::dup_sizes( $derivative ), array( 'thumb' => basename( $thumb ) ) );
			$tracked                    = array( $thumb, $derivative );
		}
		$pair = array( $this->attachment( $file, $metadata, $backups ), $this->attachment( $file, $metadata, $backups ) );
		if ( '' !== $standalone ) {
			array_map( static fn( int $id ): int|bool => update_post_meta( $id, '_wp_original_image', basename( $standalone ) ), $pair );
		}
		foreach ( array( true, false ) as $idx => $should_exist ) {
			self::assertInstanceOf( WP_Post::class, wp_delete_attachment( $pair[ $idx ], true ) );
			foreach ( $tracked as $path ) {
				$should_exist ? self::assertFileExists( $path ) : self::assertFileDoesNotExist( $path );
				if ( 'skipped_thumb_and_duplicates' === $scenario ) {
					$this->with_held_path_lock( $path, static function (): void {} );
				}
			}
		}
	}

	/** @return array<string, array{0: string}> */
	public static function provide_shared_retention_cases(): array {
		return array(
			'ungrouped_original_only'        => array( 'original_only' ),
			'original_derivative_and_backup' => array( 'full_matrix' ),
			'standalone_original_image_meta' => array( 'standalone_original_image' ),
			'skipped_thumb_duplicate_sizes'  => array( 'skipped_thumb_and_duplicates' ),
		);
	}

	public function test_preserved_and_deleted_actions_have_exact_paths_and_contain_observers(): void {
		$file     = $this->file( 'lifecycle-delete.txt' );
		$pair     = array( $this->attachment( $file ), $this->attachment( $file ) );
		$events   = $this->with_filter(
			'pwmlang_attachment_file_deleted',
			static function (): void {
				throw new RuntimeException( 'synthetic file observer failure' );
			},
			fn(): array => $this->record_actions(
				array( 'pwmlang_attachment_file_preserved', 'pwmlang_attachment_file_deleted', 'pwmlang_lifecycle_observer_failed' ),
				static fn() => array_map( static fn( int $id ): mixed => wp_delete_attachment( $id, true ), $pair )
			),
			20
		);
		$path     = wp_normalize_path( $file );
		$failures = array_values( array_map( static fn( array $e ): array => array( $e['args'][0], $e['args'][1]->getMessage() ), array_filter( $events, static fn( array $e ): bool => 'pwmlang_lifecycle_observer_failed' === $e['hook'] ) ) );
		$file_log = array_values( array_map( static fn( array $e ): array => array( $e['hook'], $e['args'][0] ), array_filter( $events, static fn( array $e ): bool => 'pwmlang_lifecycle_observer_failed' !== $e['hook'] ) ) );
		self::assertSame( array( array( 'pwmlang_attachment_file_preserved', $path ), array( 'pwmlang_attachment_file_deleted', $path ) ), $file_log );
		self::assertSame( array( array( 'pwmlang_attachment_file_deleted', 'synthetic file observer failure' ) ), $failures );
	}

	public function test_normalization_rejects_traversal_and_paths_outside_uploads(): void {
		self::assertNull( $this->paths->normalize( wp_get_upload_dir()['basedir'] . '/../outside.txt' ) );
		self::assertNull( $this->paths->normalize( '/tmp/not-an-upload.txt' ) );
	}

	public function test_path_resolver_keeps_core_occurrences_and_explicit_paths_distinct(): void {
		list( $file, $derivative, $thumb, $standalone ) = array( $this->file( 'resolver-main.jpg' ), $this->file( 'resolver-size.jpg' ), $this->file( 'resolver-thumb.jpg' ), $this->file( 'resolver-original.jpg' ) );
		$attachment                                     = $this->attachment( $file, $this->build_metadata( $file, self::dup_sizes( $derivative ), array( 'thumb' => basename( $thumb ) ) ) );
		update_post_meta( $attachment, '_wp_original_image', basename( $standalone ) );
		$occurrences = $this->paths->deletion_path_occurrences( $attachment );
		self::assertSame( array( 1, 2 ), array( $occurrences[ wp_normalize_path( $file ) ], $occurrences[ wp_normalize_path( $derivative ) ] ) );
		self::assertEqualsCanonicalizing( array( wp_normalize_path( $thumb ), wp_normalize_path( $standalone ) ), $this->paths->explicit_deletion_paths( $attachment, $occurrences ) );
		self::assertEqualsCanonicalizing( array_map( 'wp_normalize_path', array( $file, $derivative, $thumb, $standalone ) ), $this->paths->paths_for_attachment( $attachment ) );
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
		self::assertSame( array( $normalized, array( $normalized ), true ), array( $references->normalize( $file ), $references->paths_for_attachment( $attachment ), $protector->path_is_referenced( $file ) ) );
		$references->delete_attachment( $attachment );
		self::assertFalse( $protector->path_is_referenced( $file ) );
	}

	/** @dataProvider provide_lock_fail_closed_cases */
	public function test_competing_path_lock_fails_closed_and_releases_partial_reservations( bool $multi_path, int $timeout ): void {
		$busy     = $this->file( $multi_path ? 'z-busy-reservation.jpg' : 'concurrent-delete.txt' );
		$released = $multi_path ? array( $this->file( 'a-duplicate-reservation.jpg' ), $this->file( 'm-partial-main.jpg' ) ) : array();
		$id       = $multi_path ? $this->attachment( $released[1], $this->build_metadata( $released[1], self::dup_sizes( $released[0] ) ), array( 'full-orig' => array( 'file' => basename( $busy ) ) ) ) : $this->attachment( $busy );
		$post     = get_post( $id );
		self::assertInstanceOf( WP_Post::class, $post );

		$this->with_held_path_lock(
			$busy,
			function () use ( $post, $busy, $id, $released ): void {
				self::assertFalse( $this->protector->prepare_deletion( null, $post, true ) );
				self::assertFileExists( $busy );
				self::assertNotNull( get_post( $id ) );
				foreach ( $released as $path ) {
					$this->with_held_path_lock( $path, static function (): void {} );
				}
			},
			$timeout
		);
	}

	/** @return array<string, array{0: bool, 1: int}> */
	public static function provide_lock_fail_closed_cases(): array {
		return array(
			'competing_single_path_owner'        => array( false, 5 ),
			'partial_multi_path_drains_bookings' => array( true, 0 ),
		);
	}

	/** @dataProvider provide_repeated_callback_cases */
	public function test_repeated_deletion_callbacks_release_path_and_emit_event_only_on_final_callback( bool $nested_two_posts ): void {
		global $wpdb;

		$target = $this->file( $nested_two_posts ? 'nested-delete.txt' : 'duplicate-callback-100x100.jpg' );
		if ( $nested_two_posts ) {
			$ids = array( $this->attachment( $target ), $this->attachment( $target ) );
		} else {
			$file = $this->file( 'duplicate-callback.jpg' );
			$ids  = array( $this->attachment( $file, $this->build_metadata( $file, self::dup_sizes( $target ) ) ) );
		}
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			self::assertInstanceOf( WP_Post::class, $post );
			self::assertNull( $this->protector->prepare_deletion( null, $post, true ) );
		}
		foreach ( $ids as $id ) {
			$wpdb->delete( $wpdb->posts, array( 'ID' => $id ), array( '%d' ) );
		}

		$hooks    = array( 'pwmlang_attachment_file_preserved', 'pwmlang_attachment_file_deleted' );
		$run      = function () use ( $target, $hooks ): array {
			$ret    = null;
			$events = $this->record_actions(
				$hooks,
				function () use ( $target, &$ret ): void {
					$ret = $this->protector->delete_or_preserve( $target );
				}
			);
			self::assertSame( '', $ret );
			return $events;
		};
		$first_ev = $run();
		self::assertFileExists( $target );
		$second_ev = $run();
		self::assertFileDoesNotExist( $target );
		if ( ! $nested_two_posts ) {
			self::assertSame( array(), $first_ev );
			self::assertSame( array( array_combine( array( 'hook', 'args' ), array( 'pwmlang_attachment_file_deleted', array( wp_normalize_path( $target ) ) ) ) ), $second_ev );
		}
	}

	/** @return array<string, array{0: bool}> */
	public static function provide_repeated_callback_cases(): array {
		return array(
			'nested_two_attachments'        => array( true ),
			'duplicate_metadata_size_paths' => array( false ),
		);
	}

	public function test_many_derivatives_use_one_bounded_reference_candidate_query(): void {
		$file  = $this->file( 'query-budget-main.jpg' );
		$sizes = array();
		for ( $i = 0; $i < 40; ++$i ) {
			$sizes[ 'size-' . $i ] = $this->file( 'query-budget-' . $i . '.jpg' );
		}
		$attachment = $this->attachment( $file, $this->build_metadata( $file, $sizes ) );
		$unrelated  = $this->insert_raw_attachment( 'unrelated reference corpus' );
		for ( $i = 0; $i < 200; ++$i ) {
			add_post_meta( $unrelated, '_wp_attachment_metadata', array_combine( array( 'file', 'sizes' ), array( 'unrelated-' . $i . '.jpg', array( 'thumbnail' => array( 'file' => 'unrelated-thumb-' . $i . '.jpg' ) ) ) ) );
		}
		$captured = $this->count_queries( static fn(): mixed => wp_delete_attachment( $attachment, true ) );
		self::assertInstanceOf( WP_Post::class, $captured['result'] );
		self::assertCount( 1, array_filter( $captured['queries'], static fn( string $q ): bool => str_contains( $q, 'pwmlang_attachment_file_references' ) && str_contains( $q, 'path_hash IN' ) ), 'All candidate paths must share one exact reference snapshot.' );
		self::assertCount( 0, array_filter( $captured['queries'], static fn( string $q ): bool => str_contains( $q, 'meta_value LIKE' ) ), 'Deletion must never scan wildcard metadata under its file locks.' );
	}

	/** @dataProvider provide_reference_backfill_cases */
	public function test_reference_index_backfill_completion_and_stale_generation_rejection( bool $invalidate_before_run ): void {
		global $wpdb;

		$index   = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		$handler = Explicit_Dependency_Test_Factory::attachment_reference_backfill( $index, Job_Store_Test_Factory::create( $wpdb ), $wpdb );
		$table   = $wpdb->prefix . 'pwmlang_attachment_file_references';
		if ( ! $invalidate_before_run ) {
			$file       = $this->file( 'reference-backfill.jpg' );
			$attachment = $this->attachment( $file );
			$wpdb->delete( $table, array( 'attachment_id' => $attachment ), array( '%d' ) );
			delete_option( Attachment_Reference_Index::VERSION_OPTION );
			self::assertTrue( $this->protector->path_is_referenced( $file ) );
		}
		$generation = $index->generation();
		if ( $invalidate_before_run ) {
			$index->mark_incomplete();
		}
		$job = Job::create( 'attachment-reference-backfill', array_combine( array( 'index_version', 'index_generation' ), array( Attachment_Reference_Index::VERSION, $generation ) ), $invalidate_before_run ? 'reference-backfill-stale-generation-test' : 'reference-backfill-test' );
		do {
			$job = $handler->process( $job->start(), 500 );
		} while ( ! $job->is_terminal() );
		if ( $invalidate_before_run ) {
			self::assertTrue( $job->is_terminal() );
			self::assertNotSame( Attachment_Reference_Index::VERSION, get_option( Attachment_Reference_Index::VERSION_OPTION ) );
		} else {
			self::assertSame( array( 'complete', Attachment_Reference_Index::VERSION, 1 ), array( $job->status(), get_option( Attachment_Reference_Index::VERSION_OPTION ), (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE attachment_id = %d', $table, $attachment ) ) ) );
		}
	}

	/** @return array<string, array{0: bool}> */
	public static function provide_reference_backfill_cases(): array {
		return array(
			'incomplete_fails_closed_then_completes' => array( false ),
			'stale_generation_cannot_publish'        => array( true ),
		);
	}

	/** @dataProvider provide_initializer_cases */
	public function test_reference_index_initializer_versioning_boundaries( string $mode ): void {
		global $wpdb;

		$index = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );
		if ( 'non_empty' === $mode ) {
			self::assertIsInt( $this->insert_raw_attachment( 'Unindexed attachment' ) );
		}
		delete_option( Attachment_Reference_Index::VERSION_OPTION );
		'concurrent_invalidation' === $mode ? $index->initialize( static fn() => $index->mark_incomplete() ) : $index->initialize();
		self::assertSame( 'empty' === $mode ? Attachment_Reference_Index::VERSION : false, get_option( Attachment_Reference_Index::VERSION_OPTION, false ) );
	}

	public function test_complete_generation_rejects_concurrent_generation_bump_even_when_version_option_already_deleted(): void {
		global $wpdb;

		$index = new Attachment_Reference_Index( $wpdb, new Schema( $wpdb ) );

		delete_option( Attachment_Reference_Index::VERSION_OPTION );
		$pre_bumped = $index->generation();
		$index->mark_incomplete();
		self::assertFalse( $index->complete_generation( $pre_bumped ) );
		self::assertSame( $pre_bumped + 1, $index->generation() );
		self::assertFalse( get_option( Attachment_Reference_Index::VERSION_OPTION, false ) );

		foreach ( array( true, false ) as $delete_before_return ) {
			delete_option( Attachment_Reference_Index::VERSION_OPTION );
			$stale  = $index->generation();
			$bumped = false;
			$race   = static function ( string $option ) use ( $stale, $delete_before_return, &$bumped ): void {
				if ( Attachment_Reference_Index::VERSION_OPTION !== $option || $bumped ) {
					return;
				}
				$bumped = true;
				update_option( Attachment_Reference_Index::GENERATION_OPTION, $stale + 1, false );
				if ( $delete_before_return ) {
					delete_option( Attachment_Reference_Index::VERSION_OPTION );
				}
			};

			$completed = $this->with_filter( 'added_option', $race, static fn(): bool => $index->complete_generation( $stale ) );
			self::assertTrue( $bumped );
			self::assertFalse( $completed );
			self::assertSame( $stale + 1, $index->generation() );
			self::assertFalse( get_option( Attachment_Reference_Index::VERSION_OPTION, false ) );
		}
	}

	/** @return array<string, array{0: string}> */
	public static function provide_initializer_cases(): array {
		return array(
			'empty_set_versions'                  => array( 'empty' ),
			'non_empty_set_skips_versioning'      => array( 'non_empty' ),
			'concurrent_invalidation_blocks_mark' => array( 'concurrent_invalidation' ),
		);
	}

	public function test_reference_index_tracks_attachment_metadata_replacement(): void {
		global $wpdb;

		$new        = $this->file( 'reference-new.jpg' );
		$attachment = $this->attachment( $this->file( 'reference-old.jpg' ) );
		update_attached_file( $attachment, $new );
		$paths = $wpdb->get_col( $wpdb->prepare( 'SELECT path FROM %i WHERE attachment_id = %d', $wpdb->prefix . 'pwmlang_attachment_file_references', $attachment ) );
		self::assertCount( 1, $paths );
		self::assertStringEndsWith( basename( $new ), (string) $paths[0] );
	}

	public function test_reference_scan_rejects_objects_from_serialized_metadata(): void {
		global $wpdb;

		$file        = $this->file( 'unsafe-serialized-reference.jpg' );
		$value       = new stdClass();
		$value->file = basename( $file );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deliberately hostile legacy database fixture.
		$wpdb->insert( $wpdb->postmeta, array_combine( array( 'post_id', 'meta_key', 'meta_value' ), array( $this->insert_raw_attachment( 'unsafe metadata reference' ), '_wp_attachment_metadata', serialize( $value ) ) ), array( '%d', '%s', '%s' ) );
		self::assertFalse( $this->protector->path_is_referenced( $file ) );
	}

	public function test_true_concurrent_final_deletions_remove_the_file_exactly_once(): void {
		global $wpdb;

		$file   = $this->file( 'concurrent-final.txt' );
		$pair   = array( $this->attachment( $file ), $this->attachment( $file ) );
		$script = dirname( __DIR__, 3 ) . '/helpers/concurrent-attachment-delete-worker.php';
		$this->without_test_transaction(
			function () use ( $file, $pair, $script ): void {
				$this->with_temp_files(
					3,
					function ( string $start, string $r1, string $r2 ) use ( $file, $pair, $script ): void {
						$workers = array();
						try {
							foreach ( array( array( $pair[0], $r1 ), array( $pair[1], $r2 ) ) as $spec ) {
								$workers[] = $this->start_worker( $script, array( ABSPATH, $spec[0], $start, $spec[1] ) );
							}
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Worker barrier file.
							file_put_contents( $start, 'go' );
							foreach ( $workers as $idx => $worker ) {
								$outcome = $this->finish_worker( $worker );
								unset( $workers[ $idx ] );
								self::assertSame( 0, $outcome['exit_code'], $outcome['stderr'] );
							}
							foreach ( array( $r1, $r2 ) as $result_file ) {
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Worker result file.
								$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
								self::assertSame( array( true, false ), array( $result['deleted'], $result['exists'] ) );
							}
							self::assertFileDoesNotExist( $file );
						} finally {
							array_map( fn( array $w ) => $this->terminate_worker( $w ), $workers );
						}
					}
				);
			},
			static fn() => array_map( static fn( int $id ): int|false => $wpdb->delete( $wpdb->posts, array( 'ID' => $id ), array( '%d' ) ), $pair )
		);
	}

	/** @return array<string, string> */
	private static function dup_sizes( string $path ): array {
		return array_combine( array( 'one', 'two' ), array( $path, $path ) );
	}

	/** @return array<string, mixed> */
	private function build_metadata( string $file, array $sizes = array(), array $extra = array() ): array {
		$entries = array_map( static fn( string $f ): array => array_combine( array( 'file', 'width', 'height' ), array( basename( $f ), 100, 100 ) ), $sizes );
		return array_merge( array_combine( array( 'file', 'width', 'height', 'sizes' ), array( basename( $file ), 400, 300, $entries ) ), $extra );
	}

	private function insert_raw_attachment( string $title ): int {
		return (int) wp_insert_attachment( array_combine( array( 'post_title', 'post_status' ), array( $title, 'inherit' ) ) );
	}

	private function attachment( string $file, array $metadata = array(), array $backups = array() ): int {
		$id = wp_insert_attachment( array_combine( array( 'post_title', 'post_status', 'post_mime_type' ), array( basename( $file ), 'inherit', 'image/jpeg' ) ), $file );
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

	private function with_held_path_lock( string $file, callable $callback, int $timeout = 0 ): void {
		global $wpdb;

		$normalized = $this->paths->normalize( $file );
		self::assertIsString( $normalized );
		$lock   = Attachment_Deletion_Protector::lock_name( $wpdb->prefix, $normalized );
		$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $timeout ) ) );
		try {
			$callback();
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$locker->close();
		}
	}
}
