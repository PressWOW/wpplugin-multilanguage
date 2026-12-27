<?php
/**
 * Type backfill integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

/**
 * Verifies bounded, resumable default-language assignment.
 */
final class Type_Backfill_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Job_Store $store;

	private Content_Mode_Registry $modes;

	private Test_Linked_Mode_Runtime $activator;

	private Job_Runner $runner;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		wp_cache_flush();
		$this->languages = Test_Service_Factory::languages();
		$this->store     = Job_Store_Test_Factory::create();
		$this->modes     = Test_Service_Factory::modes();
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, $this->store, modes: $this->modes );
		$this->runner    = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$this->runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
	}

	public function test_backfill_uses_bounded_cursors_and_is_idempotent_across_interruption(): void {
		global $wpdb;

		$this->add_default_language();
		$ids = self::factory()->post->create_many( 7, array( 'post_type' => 'post' ) );
		$this->activator->activate_post_type( 'post' );
		$job_id = $this->activator->backfill_job_id( 'post' );

		add_filter( 'pwmlang_batch_size', static fn(): int => 3 );
		$first = $this->runner->run( $job_id );
		remove_all_filters( 'pwmlang_batch_size' );

		self::assertSame( 'pending', $first->status() );
		self::assertSame( 3, $first->processed() );
		self::assertSame( 3, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ) );
		self::assertTrue( $this->activator->is_backfilling_post_type( 'post' ) );

		$reloaded_runner = new Job_Runner( Job_Store_Test_Factory::create(), Test_Service_Factory::database() );
		$reloaded_runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
		while ( ! $reloaded_runner->run( $job_id )->is_terminal() ) {
			// Simulate one authenticated request/cron batch per iteration.
		}

		self::assertSame( 7, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ) );
		self::assertFalse( $this->activator->is_backfilling_post_type( 'post' ) );
		self::assertSame( 'complete', $reloaded_runner->run( $job_id )->status() );

		foreach ( $ids as $id ) {
			self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $id ) ) );
		}
	}

	public function test_entering_linked_backfills_neutral_comments_from_nondefault_parents_in_resumable_batches(): void {
		global $wpdb;

		$this->add_default_language();
		$this->languages->add(
			array(
				'code'        => 'en',
				'locale'      => 'en_US',
				'name'        => 'English',
				'native_name' => 'English',
				'direction'   => 'ltr',
				'position'    => 1,
				'active'      => true,
				'flag'        => 'us',
			)
		);
		$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		$default_post = self::factory()->post->create();
		$english_post = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $english_post ) );
		$comments = array(
			self::factory()->comment->create( array( 'comment_post_ID' => $english_post ) ),
			self::factory()->comment->create( array( 'comment_post_ID' => $default_post ) ),
			self::factory()->comment->create( array( 'comment_post_ID' => $english_post ) ),
		);
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET language = NULL WHERE comment_ID IN (%d, %d, %d)',
				$wpdb->comments,
				...$comments
			)
		);

		$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
		$job_id = $this->activator->backfill_job_id( 'post' );
		add_filter( 'pwmlang_batch_size', static fn(): int => 1 );
		try {
			for ( $attempt = 0; 500 > $attempt; ++$attempt ) {
				$state    = $this->runner->run( $job_id );
				$assigned = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE comment_ID IN (%d, %d, %d) AND language IS NOT NULL',
						$wpdb->comments,
						...$comments
					)
				);
				if ( 1 === $assigned ) {
					break;
				}
			}
			self::assertSame( 'pending', $state->status() );

			$resumed = new Job_Runner( Job_Store_Test_Factory::create(), Test_Service_Factory::database() );
			$resumed->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
			while ( ! $resumed->run( $job_id )->is_terminal() ) {
				// Resume one bounded comment page at a time.
			}
		} finally {
			remove_all_filters( 'pwmlang_batch_size' );
		}

		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comments[0] ) ) );
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comments[1] ) ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comments[2] ) ) );
		self::assertSame( 'complete', $resumed->run( $job_id )->status() );
	}

	public function test_successful_batches_reset_handler_error_quarantine_budget(): void {
		$job = Job::create( 'test-consecutive-errors', array(), 'consecutive-errors' );
		$this->store->save( $job );
		$handler = new class() {
			public int $calls = 0;

			public function process( Job $job, int $batch_size ): Job {
				unset( $batch_size );
				++$this->calls;
				if ( in_array( $this->calls, array( 3, 4, 5 ), true ) ) {
					throw new RuntimeException( 'transient handler failure' );
				}

				return $job->advance( $job->cursor() + 1, 1, array(), false, 1 );
			}
		};
		$runner  = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler( 'test-consecutive-errors', $handler );

		self::assertSame( 'pending', $runner->run( $job->id() )->status() );
		self::assertSame( 'pending', $runner->run( $job->id() )->status() );
		$first_error = $runner->run( $job->id() );
		self::assertSame( 'pending', $first_error->status() );
		self::assertSame( 1, $first_error->to_array()['attempts'] );
		$second_error = $runner->run( $job->id() );
		self::assertSame( 'pending', $second_error->status() );
		self::assertSame( 2, $second_error->to_array()['attempts'] );
		$quarantined = $runner->run( $job->id() );
		self::assertSame( 'failed', $quarantined->status() );
		self::assertSame( 3, $quarantined->to_array()['attempts'] );

		$this->store->save( $quarantined->retry() );
		$retried = $runner->run( $job->id() );
		self::assertSame( 'pending', $retried->status() );
		self::assertSame( 0, $retried->to_array()['attempts'] );
		self::assertSame( '', $retried->to_array()['last_error'] );
	}

	public function test_failure_is_bounded_and_retry_only_changes_null_rows(): void {
		global $wpdb;

		$this->add_default_language();
		$ids = self::factory()->post->create_many( 4 );
		$this->activator->activate_post_type( 'post' );
		$job_id = $this->activator->backfill_job_id( 'post' );

		$handler = Explicit_Dependency_Test_Factory::type_backfill(
			$this->activator->backfill_coordinator(),
			static function ( int $post_id ) use ( $ids ): bool {
				return $post_id !== $ids[1];
			}
		);
		$runner  = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler( 'type-backfill', $handler );
		while ( ! $runner->run( $job_id )->is_terminal() ) {
		}

		$failed = $this->store->get( $job_id );
		self::assertSame( 'failed', $failed->status() );
		self::assertContains( $ids[1], $failed->failed_ids() );
		self::assertTrue( $this->activator->is_backfilling_post_type( 'post' ) );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $ids[1] ) ) );

		$this->store->save( $failed->retry() );
		$retry_runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$retry_runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
		while ( ! $retry_runner->run( $job_id )->is_terminal() ) {
		}

		self::assertSame( 'complete', $this->store->get( $job_id )->status() );
		self::assertSame( 4, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE language = 'de' AND post_type = 'post'" ) );
	}

	public function test_interrupted_running_job_is_reclaimed_and_resumed(): void {
		$this->add_default_language();
		self::factory()->post->create_many( 3 );
		$this->activator->activate_post_type( 'post' );
		$job_id  = $this->activator->backfill_job_id( 'post' );
		$pending = $this->store->get( $job_id );
		self::assertNotNull( $pending );
		self::assertTrue( $this->store->replace_if_matches( $pending, $pending->start() ) );
		self::assertSame( 'running', $this->store->get( $job_id )->status() );

		$resumed = new Job_Runner( Job_Store_Test_Factory::create(), Test_Service_Factory::database() );
		$resumed->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
		while ( ! $resumed->run_next()->is_terminal() ) {
		}
		self::assertSame( 'complete', $this->store->get( $job_id )->status() );
	}

	public function test_in_flight_batch_stops_without_writing_after_type_is_disabled(): void {
		global $wpdb;

		$this->add_default_language();
		$post_id = self::factory()->post->create();
		$this->activator->activate_post_type( 'post' );
		$job_id  = $this->activator->backfill_job_id( 'post' );
		$running = $this->store->get( $job_id )->start();

		$this->activator->leave_post_type( 'post', null );
		$result = ( Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) )->process( $running, 100 );

		self::assertSame( 'complete', $result->status() );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) );
	}

	public function test_store_is_bounded_and_jobs_never_contain_runtime_services(): void {
		for ( $index = 0; $index < Job_Store::JOB_LIMIT + 5; ++$index ) {
			$job = Job::create( 'type-backfill', array( 'index' => $index ), 'job-' . $index )
				->start()
				->advance( 0, 0, array(), true, 0 );
			$this->store->save( $job );
		}

		$stored = get_option( Job_Store::OPTION );
		self::assertCount( Job_Store::JOB_LIMIT, $stored );
		self::assertLessThan( 100000, strlen( serialize( $stored ) ) );
	}

	public function test_store_is_also_bounded_by_serialized_bytes(): void {
		for ( $index = 0; $index < Job_Store::JOB_LIMIT; ++$index ) {
			$job = Job::create(
				'type-backfill',
				array( 'padding' => str_repeat( (string) ( $index % 10 ), 12000 ) ),
				'byte-job-' . $index
			)->start()->advance( 0, 0, array(), true, 0 );
			$this->store->save( $job );
		}

		$stored = get_option( Job_Store::OPTION );
		self::assertLessThanOrEqual( Job_Store::BYTE_LIMIT, strlen( serialize( $stored ) ) );
		self::assertLessThan( Job_Store::JOB_LIMIT, count( $stored ) );
	}

	public function test_taxonomy_backfill_assigns_terms_directly_and_preserves_them_when_disabled(): void {
		global $wpdb;

		$this->add_default_language();
		$term_ids = array(
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
		);
		$this->activator->activate_taxonomy( 'category' );
		$job_id = $this->activator->backfill_job_id( 'category', 'term' );
		while ( ! $this->runner->run( $job_id )->is_terminal() ) {
		}

		foreach ( $term_ids as $term_id ) {
			self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $term_id ) ) );
		}

		$this->activator->leave_taxonomy( 'category', null );
		self::assertFalse( $this->modes->is_linked_taxonomy( 'category' ) );
		foreach ( $term_ids as $term_id ) {
			self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $term_id ) ) );
		}
	}

	public function test_backfill_refreshes_warm_post_and_term_objects_once_and_hreflang_reads_the_new_language(): void {
		$this->add_default_language();
		$post_id   = self::factory()->post->create(
			array(
				'post_name'   => 'warm-backfill-post',
				'post_status' => 'publish',
			)
		);
		$term_id   = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'slug'     => 'warm-backfill-term',
			)
		);
		$warm_post = get_post( $post_id );
		$warm_term = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Post::class, $warm_post );
		self::assertInstanceOf( WP_Term::class, $warm_term );
		self::assertNull( get_object_vars( $warm_post )['language'] ?? null );
		self::assertNull( get_object_vars( $warm_term )['language'] ?? null );

		$cleaned_posts = array();
		$post_cleaner  = static function ( int $cleaned_post_id ) use ( &$cleaned_posts ): void {
			$cleaned_posts[] = $cleaned_post_id;
		};
		add_action( 'clean_post_cache', $post_cleaner, 10, 1 );
		try {
			$post_job_id = $this->activator->activate_post_type( 'post' );
			while ( ! $this->runner->run( $post_job_id )->is_terminal() ) {
				// Process every bounded batch.
			}
		} finally {
			remove_action( 'clean_post_cache', $post_cleaner, 10 );
		}

		$cleaned_terms = array();
		$term_cleaner  = static function ( array $term_ids ) use ( &$cleaned_terms ): void {
			array_push( $cleaned_terms, ...$term_ids );
		};
		add_action( 'clean_term_cache', $term_cleaner, 10, 1 );
		try {
			$term_job_id = $this->activator->activate_taxonomy( 'category' );
			while ( ! $this->runner->run( $term_job_id )->is_terminal() ) {
				// Process every bounded batch.
			}
		} finally {
			remove_action( 'clean_term_cache', $term_cleaner, 10 );
		}

		self::assertSame( 1, count( array_keys( $cleaned_posts, $post_id, true ) ) );
		self::assertCount( count( array_unique( $cleaned_posts ) ), $cleaned_posts );
		self::assertSame( 1, count( array_keys( $cleaned_terms, $term_id, true ) ) );
		self::assertCount( count( array_unique( $cleaned_terms ) ), $cleaned_terms );
		$refreshed_post = get_post( $post_id );
		$refreshed_term = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Post::class, $refreshed_post );
		self::assertInstanceOf( WP_Term::class, $refreshed_term );
		self::assertSame( 'de', get_object_vars( $refreshed_post )['language'] ?? null );
		self::assertSame( 'de', get_object_vars( $refreshed_term )['language'] ?? null );

		$context            = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$posts              = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$terms              = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$paths              = new Language_Path( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$links              = Link_Resolver_Test_Factory::create(
			$this->languages->catalog,
			$this->languages->availability,
			$this->modes,
			$posts,
			$terms,
			$context,
			$paths,
			new Canonical_Redirect_Policy( $paths ),
			new Integrated_Link_Projector( $this->languages->catalog, $this->languages->availability, $context, $paths ),
			Test_Service_Factory::database()
		);
		$hreflang           = Test_Service_Factory::hreflang(
			$this->modes,
			$this->languages,
			$links,
			$context
		);

		$post_query                    = new WP_Query();
		$post_query->queried_object    = $refreshed_post;
		$post_query->queried_object_id = $post_id;
		$post_query->is_single         = true;
		$post_query->is_singular       = true;
		$GLOBALS['wp_query']           = $post_query;
		self::assertSame( array( 'de-DE' ), array_keys( $hreflang->entries() ) );

		$term_query                    = new WP_Query();
		$term_query->queried_object    = $refreshed_term;
		$term_query->queried_object_id = $term_id;
		$term_query->is_category       = true;
		$term_query->is_archive        = true;
		$GLOBALS['wp_query']           = $term_query;
		self::assertSame( array( 'de-DE' ), array_keys( $hreflang->entries() ) );
	}

	public function test_runner_exposes_cron_and_authenticated_admin_seams_and_clamps_batch_size(): void {
		$filter_arguments = array();
		$handler          = new class() {
			public int $batch_size = 0;

			public function process( Job $job, int $batch_size ): Job {
				$this->batch_size = $batch_size;

				return $job->advance( 0, 0, array(), true, 0 );
			}
		};
		$job              = Job::create( 'test-batch', array(), 'bounded-batch' );
		$this->store->save( $job );
		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler( 'test-batch', $handler );
		$runner->register_hooks();

		self::assertNotFalse( has_action( Job_Runner::CRON_HOOK, array( $runner, 'run_scheduled' ) ) );
		self::assertNotFalse( has_action( 'admin_init', array( $runner, 'maybe_run_admin_request' ) ) );

		add_filter(
			'pwmlang_batch_size',
			static function ( mixed ...$arguments ) use ( &$filter_arguments ): int {
				$filter_arguments = $arguments;

				return 50000;
			},
			10,
			10
		);
		$runner->run( $job->id() );
		remove_all_filters( 'pwmlang_batch_size' );
		self::assertSame( array( 100, 'test-batch' ), $filter_arguments );
		self::assertSame( 500, $handler->batch_size );
	}

	public function test_poison_jobs_are_bounded_quarantined_and_do_not_starve_later_work(): void {
		$throwing  = Job::create( 'test-throwing', array(), 'poison-throwing' );
		$malformed = Job::create( 'test-malformed', array(), 'poison-malformed' );
		$healthy   = Job::create( 'test-healthy', array(), 'healthy-after-poison' );
		$this->store->save( $throwing );
		$this->store->save( $malformed );
		$this->store->save( $healthy );

		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler(
			'test-throwing',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $job, $batch_size );
					throw new RuntimeException( 'poison handler' );
				}
			}
		);
		$runner->register_handler(
			'test-malformed',
			new class() {
				public function process( Job $job, int $batch_size ): stdClass {
					unset( $job, $batch_size );
					return new stdClass();
				}
			}
		);
		$runner->register_handler(
			'test-healthy',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $batch_size );
					return $job->advance( 0, 0, array(), true, 0 );
				}
			}
		);

		for ( $attempt = 1; $attempt <= 3; ++$attempt ) {
			$result = $runner->run_next();
			self::assertNotNull( $result );
			self::assertSame( $attempt < 3 ? 'pending' : 'failed', $result->status() );
			self::assertSame( $attempt, $result->to_array()['attempts'] );
		}
		for ( $attempt = 1; $attempt <= 3; ++$attempt ) {
			$result = $runner->run_next();
			self::assertNotNull( $result );
			self::assertSame( $attempt < 3 ? 'pending' : 'failed', $result->status() );
			self::assertSame( $attempt, $result->to_array()['attempts'] );
		}

		$completed = $runner->run_next();
		self::assertNotNull( $completed );
		self::assertSame( $healthy->id(), $completed->id() );
		self::assertSame( 'complete', $completed->status() );
		self::assertSame( 'poison handler', $this->store->get( $throwing->id() )->to_array()['last_error'] );
		self::assertNotSame( '', $this->store->get( $malformed->id() )->to_array()['last_error'] );

		$runner->register_handler(
			'test-throwing',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $batch_size );
					return $job->advance( 0, 0, array(), true, 0 );
				}
			}
		);
		$this->store->save( $this->store->get( $throwing->id() )->retry() );
		$recovered = $runner->run( $throwing->id() );
		self::assertSame( 'complete', $recovered->status() );
		self::assertSame( '', $recovered->to_array()['last_error'] );
	}

	public function test_admin_runner_rejects_unauthorized_users_and_missing_or_invalid_nonces(): void {
		$job = Job::create( 'test-admin-auth', array(), 'admin-auth-job' );
		$this->store->save( $job );
		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler(
			'test-admin-auth',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $batch_size );
					return $job->advance( 0, 0, array(), true, 0 );
				}
			}
		);
		$original_request = $_REQUEST;

		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$_REQUEST = array( 'pwmlang_run_jobs' => '1' );
			try {
				$runner->maybe_run_admin_request();
				self::fail( 'An unauthorized user ran background work.' );
			} catch ( WPDieException ) {
				self::assertSame( 'pending', $this->store->get( $job->id() )->status() );
			}

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			foreach ( array( null, 'invalid-nonce' ) as $nonce ) {
				$_REQUEST = array( 'pwmlang_run_jobs' => '1' );
				if ( null !== $nonce ) {
					$_REQUEST['_wpnonce'] = $nonce;
				}
				try {
					$runner->maybe_run_admin_request();
					self::fail( 'An invalid admin nonce ran background work.' );
				} catch ( WPDieException ) {
					self::assertSame( 'pending', $this->store->get( $job->id() )->status() );
				}
			}
		} finally {
			$_REQUEST = $original_request;
			wp_set_current_user( 0 );
		}
	}

	public function test_authorized_admin_init_runs_one_bounded_batch(): void {
		global $wp_filter;

		$handler = new class() {
			public int $calls = 0;

			public function process( Job $job, int $batch_size ): Job {
				++$this->calls;

				return $job->advance( $batch_size, $batch_size, array(), false, $batch_size );
			}
		};
		$job     = Job::create( 'test-admin-runner', array(), 'admin-bounded-job' );
		$this->store->save( $job );
		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler( 'test-admin-runner', $handler );
		$original_admin_init = $wp_filter['admin_init'] ?? null;
		unset( $wp_filter['admin_init'] );
		$runner->register_hooks();
		$original_request = $_REQUEST;
		$batch_filter     = static fn(): int => 7;
		add_filter( 'pwmlang_batch_size', $batch_filter );

		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$_REQUEST = array(
				'pwmlang_run_jobs' => '1',
				'_wpnonce'         => wp_create_nonce( 'pwmlang_run_jobs' ),
			);
			do_action( 'admin_init' );

			$stored = $this->store->get( $job->id() );
			self::assertNotNull( $stored );
			self::assertSame( 1, $handler->calls );
			self::assertSame( 7, $stored->cursor() );
			self::assertSame( 7, $stored->processed() );
			self::assertSame( 'pending', $stored->status() );
		} finally {
			remove_filter( 'pwmlang_batch_size', $batch_filter );
			if ( null === $original_admin_init ) {
				unset( $wp_filter['admin_init'] );
			} else {
				$wp_filter['admin_init'] = $original_admin_init;
			}
			$_REQUEST = $original_request;
			wp_set_current_user( 0 );
		}
	}

	public function test_held_and_crashed_job_locks_always_leave_runnable_cron_scheduled(): void {
		global $wpdb;

		$job = Job::create( 'test-lock', array(), 'held-lock-job' );
		$this->store->save( $job );
		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler(
			'test-lock',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $batch_size );
					return $job->advance( 0, 0, array(), true, 0 );
				}
			}
		);

		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		$lock_name = Job_Runner::lock_name( $job->id() );
		$held      = Option_Lease::acquire( $lock_name, Job_Runner::LOCK_TTL, Test_Service_Factory::database() );
		self::assertNotNull( $held );
		self::assertSame( 'pending', $runner->run( $job->id() )->status() );
		self::assertTrue( $held->is_owner() );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );

		$value                = get_option( $lock_name );
		$value['acquired_at'] = time() - Job_Runner::LOCK_TTL - 1;
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $value ) ),
			array( 'option_name' => $lock_name )
		);
		wp_cache_delete( $lock_name, 'options' );
		self::assertSame( 'complete', $runner->run( $job->id() )->status() );
		self::assertFalse( $held->is_owner() );
		self::assertFalse( get_option( $lock_name, false ) );

		$crash_job = Job::create( 'test-lock', array(), 'crash-lock-job' );
		$this->store->save( $crash_job );
		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		$crashing = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$crashing->register_handler(
			'test-lock',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $job, $batch_size );
					throw new RuntimeException( 'crash' );
				}
			}
		);
		$crashed = $crashing->run( $crash_job->id() );
		self::assertSame( 'pending', $crashed->status() );
		self::assertSame( 1, $crashed->to_array()['attempts'] );
		self::assertSame( 'crash', $crashed->to_array()['last_error'] );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
		self::assertFalse( get_option( Job_Runner::lock_name( $crash_job->id() ), false ) );
	}

	public function test_stolen_lease_cannot_be_deleted_by_the_expired_owner(): void {
		global $wpdb;

		$name = 'pwmlang_job_lock_lease-ownership';
		$old  = Option_Lease::acquire( $name, 1, Test_Service_Factory::database() );
		self::assertNotNull( $old );
		$value                = get_option( $name );
		$value['acquired_at'] = time() - 1000;
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $value ) ),
			array( 'option_name' => $name )
		);
		wp_cache_delete( $name, 'options' );

		$new = Option_Lease::acquire( $name, 1, Test_Service_Factory::database() );
		self::assertNotNull( $new );
		self::assertNotSame( $old->owner(), $new->owner() );

		$old->release();
		self::assertFalse( $old->is_owner() );
		self::assertTrue( $new->is_owner() );

		$new->release();
		self::assertFalse( get_option( $name, false ) );
	}

	public function test_expired_runner_cannot_regress_a_real_takeover_runners_progress(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$job = Job::create( 'test-takeover', array(), 'expired-runner-takeover' );
		$this->store->save( $job );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
			$runner->register_handler(
				'test-takeover',
				new class( $this, $wpdb ) {
					public function __construct(
						private Type_Backfill_Integration_Test $test,
						private wpdb $wpdb
					) {}

					public function process( Job $job, int $batch_size ): Job {
						unset( $batch_size );
						$name                 = Job_Runner::lock_name( $job->id() );
						$value                = get_option( $name );
						$value['acquired_at'] = time() - Job_Runner::LOCK_TTL - 1;
						$this->wpdb->update(
							$this->wpdb->options,
							array( 'option_value' => maybe_serialize( $value ) ),
							array( 'option_name' => $name )
						);
						wp_cache_delete( $name, 'options' );

						$result = $this->test->run_takeover_worker( $job->id(), 20 );
						if ( isset( $result['error'] ) || 20 !== ( $result['cursor'] ?? null ) ) {
							throw new RuntimeException( 'Takeover worker failed: ' . wp_json_encode( $result ) );
						}

						return $job->advance( 10, 10, array(), true, 10 );
					}
				}
			);

			$result = $runner->run( $job->id() );
			$stored = $this->store->get( $job->id() );
			self::assertNotNull( $stored );
			self::assertSame( 20, $result->cursor() );
			self::assertSame( 20, $stored->cursor() );
			self::assertSame( 20, $stored->processed() );
			self::assertSame( 20, $stored->succeeded() );
			self::assertSame( 0, $stored->to_array()['attempts'] );
		} finally {
			delete_option( Job_Store::OPTION );
			Job_Store::clear_locks( Test_Service_Factory::database() );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_completing_one_job_schedules_the_next_runnable_job(): void {
		$first  = Job::create( 'test-queue', array(), 'queue-first' );
		$second = Job::create( 'test-queue', array(), 'queue-second' );
		$this->store->save( $first );
		$this->store->save( $second );
		$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
		$runner->register_handler(
			'test-queue',
			new class() {
				public function process( Job $job, int $batch_size ): Job {
					unset( $batch_size );
					return $job->advance( 0, 0, array(), true, 0 );
				}
			}
		);

		wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
		self::assertSame( 'complete', $runner->run( $first->id() )->status() );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
		self::assertSame( 'pending', $this->store->get( $second->id() )->status() );
	}

	public function test_disable_during_first_write_stops_post_and_term_batches_and_rejects_stale_saves(): void {
		global $wpdb;

		$this->add_default_language();
		$post_ids = self::factory()->post->create_many( 3 );
		$term_ids = array(
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
		);

		foreach (
			array(
				'post' => array(
					'type' => 'post',
					'ids'  => $post_ids,
				),
				'term' => array(
					'type' => 'category',
					'ids'  => $term_ids,
				),
			) as $kind => $fixture
		) {
			$job_id     = 'post' === $kind
			? $this->activator->activate_post_type( $fixture['type'] )
			: $this->activator->activate_taxonomy( $fixture['type'] );
			$positioned = $this->store->get( $job_id )
				->start()
				->advance( min( $fixture['ids'] ) - 1, 0, array(), false, 0 );
			$this->store->save( $positioned );
			$disabled = false;
			$handler  = Explicit_Dependency_Test_Factory::type_backfill(
				$this->activator->backfill_coordinator(),
				null,
				null,
				function () use ( &$disabled, $kind, $fixture ): void {
					if ( $disabled ) {
						return;
					}
					$disabled = true;
					if ( 'post' === $kind ) {
						$this->activator->leave_post_type( $fixture['type'], null );
					} else {
						$this->activator->leave_taxonomy( $fixture['type'], null );
					}
				}
			);
			$runner   = new Job_Runner( $this->store, Test_Service_Factory::database() );
			$runner->register_handler( 'type-backfill', $handler );
			$runner->run( $job_id );

			self::assertTrue( $disabled, $kind . ' did not reach an eligible write.' );
			self::assertNull( $this->store->get( $job_id ), 'A stale runner resurrected a disabled job.' );
			$table  = 'post' === $kind ? $wpdb->posts : $wpdb->terms;
			$id_col = 'post' === $kind ? 'ID' : 'term_id';
			$ids    = implode( ',', array_map( 'intval', $fixture['ids'] ) );
			self::assertSame(
				1,
				(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$id_col} IN ({$ids}) AND language = 'de'" ),
				$kind . ': ' . wp_json_encode( $wpdb->get_results( "SELECT {$id_col}, language FROM {$table} WHERE {$id_col} IN ({$ids})", ARRAY_A ) )
			);
		}
	}

	public function test_cross_request_disable_after_cache_priming_prevents_writes_resurrection_and_job_loss(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$this->add_default_language();
		$post_ids = self::factory()->post->create_many( 3 );
		$term_ids = array(
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
			self::factory()->term->create( array( 'taxonomy' => 'category' ) ),
		);
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			foreach (
				array(
					'post' => array(
						'type' => 'post',
						'ids'  => $post_ids,
					),
					'term' => array(
						'type' => 'category',
						'ids'  => $term_ids,
					),
				) as $kind => $fixture
			) {
				wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
				wp_cache_delete( Job_Store::OPTION, 'options' );
				$job_id = 'post' === $kind
				? $this->activator->activate_post_type( $fixture['type'] )
				: $this->activator->activate_taxonomy( $fixture['type'] );

				// Prime both request-local option caches before the other process mutates them.
				get_option( Test_Language_Runtime::OPTION );
				$this->store->get( $job_id );
				$result = $this->run_cross_request_disable( $kind, $fixture['type'] );
				self::assertArrayNotHasKey( 'error', $result, wp_json_encode( $result ) );

				$runner = new Job_Runner( $this->store, Test_Service_Factory::database() );
				$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
				try {
					$runner->run( $job_id );
				} catch ( DomainException ) {
					// The authoritative store correctly reports the removed job.
				}

				self::assertNull( $this->store->get( $job_id ) );
				self::assertNotNull( $this->store->get( $result['unrelated_job_id'] ) );
				$table  = 'post' === $kind ? $wpdb->posts : $wpdb->terms;
				$id_col = 'post' === $kind ? 'ID' : 'term_id';
				$ids    = implode( ',', array_map( 'intval', $fixture['ids'] ) );
				self::assertSame(
					0,
					(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$id_col} IN ({$ids}) AND language IS NOT NULL" ),
					$kind
				);
			}
		} finally {
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			Job_Store::clear_locks( Test_Service_Factory::database() );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_synthetic_ten_thousand_rows_complete_over_multiple_batches(): void {
		global $wpdb;

		$this->add_default_language();
		$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
		$now    = esc_sql( current_time( 'mysql' ) );
		// Fixture creation is intentionally one set operation; production processing remains bounded.
		$wpdb->query(
			"INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count, language)
			SELECT 900001 + ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000, 1, '{$now}', '{$now}', '', 'Synthetic', '', 'publish', 'closed', 'closed', '', CONCAT('synthetic-', ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000), '', '', '{$now}', '{$now}', '', 0, '', 0, 'post', '', 0, NULL
			FROM {$digits} ones CROSS JOIN {$digits} tens CROSS JOIN {$digits} hundreds CROSS JOIN {$digits} thousands"
		);

		$this->activator->activate_post_type( 'post' );
		$job_id  = $this->activator->backfill_job_id( 'post' );
		$batches = 0;
		add_filter( 'pwmlang_batch_size', static fn(): int => 250 );
		while ( ! $this->runner->run( $job_id )->is_terminal() ) {
			++$batches;
		}
		remove_all_filters( 'pwmlang_batch_size' );

		self::assertGreaterThanOrEqual( 39, $batches );
		self::assertSame( 10000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID BETWEEN 900001 AND 910000 AND language = 'de'" ) );
	}

	public function test_sparse_post_and_term_backfills_advance_over_primary_key_windows_not_matches(): void {
		global $wpdb;

		$this->add_default_language();
		for ( $offset = 0; $offset < 60; ++$offset ) {
			$post_id  = 920000 + $offset;
			$term_id  = 930000 + $offset;
			$type     = 59 === $offset ? 'post' : 'page';
			$taxonomy = 59 === $offset ? 'category' : 'post_tag';
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (ID, post_type, post_status, post_title, post_date, post_date_gmt, post_modified, post_modified_gmt, language) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, NULL)',
					$wpdb->posts,
					$post_id,
					$type,
					'publish',
					'Sparse fixture',
					'2026-01-01 00:00:00',
					'2026-01-01 00:00:00',
					'2026-01-01 00:00:00',
					'2026-01-01 00:00:00'
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (term_id, name, slug, term_group, language) VALUES (%d, %s, %s, 0, NULL)',
					$wpdb->terms,
					$term_id,
					'Sparse ' . $offset,
					'sparse-' . $term_id
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES (%d, %d, %s, %s, 0, 0)',
					$wpdb->term_taxonomy,
					$term_id,
					$term_id,
					$taxonomy,
					''
				)
			);
		}

		$post_job_id = $this->activator->activate_post_type( 'post' );
		$post_job    = $this->store->get( $post_job_id )
			->start()
			->advance( 919999, 0, array(), false, 0 )
			->start();
		$post_result = ( Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) )->process( $post_job, 25 );
		self::assertSame( 920024, $post_result->cursor() );
		self::assertSame( 0, $post_result->processed() );
		self::assertSame( 'pending', $post_result->status() );

		$term_job_id = $this->activator->activate_taxonomy( 'category' );
		$term_job    = $this->store->get( $term_job_id )
			->start()
			->advance( 929999, 0, array(), false, 0 )
			->start();
		$term_result = ( Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) )->process( $term_job, 25 );
		self::assertSame( 930024, $term_result->cursor() );
		self::assertSame( 0, $term_result->processed() );
		self::assertSame( 'pending', $term_result->status() );

		foreach (
			array(
				"EXPLAIN SELECT ID, post_type, language FROM {$wpdb->posts} FORCE INDEX (PRIMARY) WHERE ID > 919999 ORDER BY ID ASC LIMIT 25",
				"EXPLAIN SELECT term_id, language FROM {$wpdb->terms} FORCE INDEX (PRIMARY) WHERE term_id > 929999 ORDER BY term_id ASC LIMIT 25",
			) as $explain
		) {
			$plan = $wpdb->get_row( $explain, ARRAY_A );
			self::assertSame( 'PRIMARY', $plan['key'] );
		}
	}

	private function add_default_language(): void {
		$this->languages->add(
			array(
				'code'        => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
				'direction'   => 'ltr',
				'position'    => 0,
				'active'      => true,
				'flag'        => 'de',
			)
		);
		$this->languages->set_default( 'de' );
	}

	/**
	 * Run an independent disable plus unrelated enqueue after this request primed caches.
	 *
	 * @return array<string, mixed>
	 */
	private function run_cross_request_disable( string $kind, string $type ): array {
		global $wpdb;

		$ready_file   = tempnam( sys_get_temp_dir(), 'pwmlang-disable-ready-' );
		$trigger_file = tempnam( sys_get_temp_dir(), 'pwmlang-disable-trigger-' );
		$result_file  = tempnam( sys_get_temp_dir(), 'pwmlang-disable-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $trigger_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $trigger_file );
		unlink( $result_file );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-type-enable-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$kind,
			$type,
			$ready_file,
			$trigger_file,
			$result_file,
		);
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		fclose( $pipes[0] );

		try {
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $ready_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			self::assertFileExists( $ready_file );
			file_put_contents( $trigger_file, 'go' );
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			if ( ! file_exists( $result_file ) ) {
				$status = proc_get_status( $process );
				if ( $status['running'] ) {
					proc_terminate( $process, 9 );
				}
				self::fail( 'Cross-request disable failed: ' . stream_get_contents( $pipes[2] ) );
			}
			proc_close( $process );
			$process = null;

			return json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $trigger_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
		}
	}

	/**
	 * Run a second process that takes over one expired runner lease.
	 *
	 * @return array<string, mixed>
	 */
	public function run_takeover_worker( string $job_id, int $cursor ): array {
		global $wpdb;

		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-takeover-result-' );
		self::assertIsString( $result_file );
		unlink( $result_file );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/job-takeover-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$job_id,
			(string) $cursor,
			$result_file,
		);
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		fclose( $pipes[0] );

		try {
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			if ( ! file_exists( $result_file ) ) {
				$status = proc_get_status( $process );
				if ( $status['running'] ) {
					proc_terminate( $process, 9 );
				}
				self::fail( 'Takeover worker failed: ' . stream_get_contents( $pipes[2] ) );
			}
			proc_close( $process );
			$process = null;

			return json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			if ( file_exists( $result_file ) ) {
				unlink( $result_file );
			}
		}
	}

	public function test_backfill_coordination_cached_read_path_skips_repeated_option_sql_and_refreshes_on_completion(): void {
		global $wpdb;

		$this->add_default_language();
		self::factory()->post->create_many( 2, array( 'post_type' => 'post' ) );
		$this->activator->activate_post_type( 'post' );
		$coordination   = $this->activator->coordination_repository();
		$post_type      = \PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::post_type( 'post' );
		$taxonomy_type  = \PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::taxonomy( 'category' );
		$option_queries = 0;
		$watcher        = static function ( string $query ) use ( &$option_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->options ) && str_contains( $query, Test_Language_Runtime::OPTION ) ) {
				++$option_queries;
			}

			return $query;
		};

		self::assertTrue( $coordination->is_backfilling_cached( $post_type ) );
		self::assertFalse( $coordination->is_backfilling_cached( $taxonomy_type ) );

		add_filter( 'query', $watcher );
		try {
			$queries_before = $option_queries;
			for ( $i = 0; $i < 5; ++$i ) {
				self::assertTrue( $coordination->is_backfilling_cached( $post_type ) );
				self::assertFalse( $coordination->is_backfilling_cached( $taxonomy_type ) );
			}
			self::assertSame( $queries_before, $option_queries );
		} finally {
			remove_filter( 'query', $watcher );
		}

		$job_id = $this->activator->backfill_job_id( 'post' );
		while ( ! $this->runner->run( $job_id )->is_terminal() ) {
			// Finish backfill so coordination state transitions to cleared.
		}

		self::assertFalse( $coordination->is_backfilling_cached( $post_type ) );
	}
}
