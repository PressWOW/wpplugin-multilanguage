<?php
/**
 * Bootstrap lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/**
 * Verifies that early scaffold lifecycle callbacks are data-safe.
 */
final class Bootstrap_Lifecycle_Integration_Test extends WP_UnitTestCase {

	public function test_plugin_initialization_is_idempotent(): void {
		global $wp_filter;

		$before = $this->callback_count(
			$wp_filter['save_post']->callbacks ?? array(),
			PressWOW\MultiLanguage\Sync\Sync_Hooks::class,
			'post_saved'
		);
		PressWOW\MultiLanguage\Plugin::instance()->init();
		$after = $this->callback_count(
			$wp_filter['save_post']->callbacks ?? array(),
			PressWOW\MultiLanguage\Sync\Sync_Hooks::class,
			'post_saved'
		);

		self::assertSame( 1, $before );
		self::assertSame( $before, $after );
	}

	public function test_real_plugin_delegates_synchronization_hooks_to_the_hook_service(): void {
		global $wp_filter;

		$save_count        = $this->callback_count(
			$wp_filter['save_post']->callbacks ?? array(),
			PressWOW\MultiLanguage\Sync\Sync_Hooks::class,
			'post_saved'
		);
		$term_count        = $this->callback_count(
			$wp_filter['edited_term']->callbacks ?? array(),
			PressWOW\MultiLanguage\Sync\Sync_Hooks::class,
			'term_saved'
		);
		$legacy_save_count = $this->callback_count(
			$wp_filter['save_post']->callbacks ?? array(),
			PressWOW\MultiLanguage\Sync\Sync_Engine::class,
			'post_saved'
		);

		self::assertSame( 1, $save_count );
		self::assertSame( 1, $term_count );
		self::assertSame( 0, $legacy_save_count );
	}

	public function test_real_plugin_registers_one_attachment_language_settings_scheduler(): void {
		global $wp_filter;

		$scheduler_count  = $this->callback_count(
			$wp_filter['updated_option']->callbacks ?? array(),
			PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler::class,
			'option_updated'
		);
		$controller_count = $this->callback_count(
			$wp_filter['updated_option']->callbacks ?? array(),
			PressWOW\MultiLanguage\Jobs\Job_Controller::class,
			'option_updated'
		);
		$legacy_count     = $this->callback_count(
			$wp_filter[ 'update_option_' . Test_Language_Runtime::OPTION ]->callbacks ?? array(),
			PressWOW\MultiLanguage\Jobs\Attachment_Backfill_Handler::class,
			'settings_updated'
		);

		self::assertSame( 1, $scheduler_count );
		self::assertSame( 0, $controller_count );
		self::assertSame( 0, $legacy_count );
	}

	/**
	 * Activation refreshes rewrites without altering persisted content.
	 */
	public function test_activation_flushes_rewrites_and_preserves_data(): void {
		$this->assert_lifecycle_callback_is_data_safe( 'pwmlang_activate' );
	}

	/**
	 * Deactivation refreshes rewrites without altering persisted content.
	 */
	public function test_deactivation_flushes_rewrites_and_preserves_data(): void {
		$this->assert_lifecycle_callback_is_data_safe( 'pwmlang_deactivate' );
	}

	public function test_deactivation_clears_ephemeral_runners_and_reactivation_reschedules_preserved_jobs(): void {
		$store = Job_Store_Test_Factory::create();
		$job   = PressWOW\MultiLanguage\Jobs\Job::create( 'test-lifecycle', array(), 'lifecycle-job' );
		$store->save( $job );
		wp_schedule_single_event( time() + 30, PressWOW\MultiLanguage\Jobs\Job_Runner::CRON_HOOK );
		$stale_store = PressWOW\MultiLanguage\Jobs\Option_Lease::acquire(
			PressWOW\MultiLanguage\Jobs\Job_Store::LOCK_OPTION,
			1,
			Test_Service_Factory::database()
		);
		$stale_job = PressWOW\MultiLanguage\Jobs\Option_Lease::acquire(
			PressWOW\MultiLanguage\Jobs\Job_Runner::lock_name( $job->id() ),
			1,
			Test_Service_Factory::database()
		);
		self::assertNotNull( $stale_store );
		self::assertNotNull( $stale_job );
		$this->expire_lease( PressWOW\MultiLanguage\Jobs\Job_Store::LOCK_OPTION );
		$this->expire_lease( PressWOW\MultiLanguage\Jobs\Job_Runner::lock_name( $job->id() ) );

		pwmlang_deactivate();
		self::assertNotNull( $store->get( $job->id() ) );
		self::assertFalse( wp_next_scheduled( PressWOW\MultiLanguage\Jobs\Job_Runner::CRON_HOOK ) );
		self::assertFalse( get_option( PressWOW\MultiLanguage\Jobs\Job_Store::LOCK_OPTION, false ) );
		self::assertFalse( get_option( PressWOW\MultiLanguage\Jobs\Job_Runner::lock_name( $job->id() ), false ) );

		pwmlang_activate();
		self::assertNotNull( $store->get( $job->id() ) );
		self::assertNotFalse( wp_next_scheduled( PressWOW\MultiLanguage\Jobs\Job_Runner::CRON_HOOK ) );
	}

	public function test_deactivation_and_reactivation_leave_live_owner_leases_intact(): void {
		$store = Job_Store_Test_Factory::create();
		$job   = PressWOW\MultiLanguage\Jobs\Job::create( 'test-lifecycle', array(), 'live-lifecycle-job' );
		$store->save( $job );
		$store_lease = PressWOW\MultiLanguage\Jobs\Option_Lease::acquire(
			PressWOW\MultiLanguage\Jobs\Job_Store::LOCK_OPTION,
			30,
			Test_Service_Factory::database()
		);
		$job_lease = PressWOW\MultiLanguage\Jobs\Option_Lease::acquire(
			PressWOW\MultiLanguage\Jobs\Job_Runner::lock_name( $job->id() ),
			300,
			Test_Service_Factory::database()
		);
		self::assertNotNull( $store_lease );
		self::assertNotNull( $job_lease );

		pwmlang_deactivate();
		self::assertTrue( $store_lease->is_owner() );
		self::assertTrue( $job_lease->is_owner() );

		pwmlang_activate();
		self::assertTrue( $store_lease->is_owner() );
		self::assertTrue( $job_lease->is_owner() );
		self::assertNotFalse( wp_next_scheduled( PressWOW\MultiLanguage\Jobs\Job_Runner::CRON_HOOK ) );

		$job_lease->release();
		$store_lease->release();
	}

	/**
	 * Execute a lifecycle callback and verify its observable contract.
	 *
	 * @param callable $callback Lifecycle callback.
	 */
	private function assert_lifecycle_callback_is_data_safe( callable $callback ): void {
		global $wp_rewrite;

		$post_id  = self::factory()->post->create(
			array(
				'post_title'   => 'Lifecycle sentinel',
				'post_content' => 'Persist this content.',
			)
		);
		$sentinel = array( 'preserve' => 'multilingual-data' );

		update_option( 'pwmlang_lifecycle_sentinel', $sentinel, false );

		$original_rewrite = $wp_rewrite;
		$rewrite_spy      = new class() extends WP_Rewrite {
			/**
			 * Number of requested flushes.
			 *
			 * @var int
			 */
			public int $flushes = 0;

			/**
			 * Record the core flush request without changing the test database.
			 *
			 * @param bool $hard Whether to update server rewrite configuration.
			 */
			public function flush_rules( $hard = true ): void {
				++$this->flushes;
			}
		};

		$wp_rewrite = $rewrite_spy;
		try {
			$callback();
		} finally {
			$wp_rewrite = $original_rewrite;
		}

		self::assertSame( 1, $rewrite_spy->flushes );
		self::assertSame( $sentinel, get_option( 'pwmlang_lifecycle_sentinel' ) );
		self::assertSame( 'Persist this content.', get_post_field( 'post_content', $post_id ) );
	}

	private function expire_lease( string $name ): void {
		global $wpdb;

		$value                = get_option( $name );
		$value['acquired_at'] = time() - 1000;
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $value ) ),
			array( 'option_name' => $name )
		);
		wp_cache_delete( $name, 'options' );
	}

	private function callback_count( array $priorities, string $class, string $method ): int {
		$count = 0;
		foreach ( $priorities as $callbacks ) {
			foreach ( is_array( $callbacks ) ? $callbacks : array() as $callback ) {
				$function = $callback['function'] ?? null;
				if ( is_array( $function ) && $function[0] instanceof $class && $method === ( $function[1] ?? null ) ) {
					++$count;
				}
			}
		}

		return $count;
	}

	public function test_deactivation_unschedules_comment_repair_events_with_args_and_job_cron_and_textdomain_is_deferred_to_init(): void {
		$plugin = PressWOW\MultiLanguage\Plugin::initialized();
		self::assertInstanceOf( PressWOW\MultiLanguage\Plugin::class, $plugin );
		self::assertNotFalse( has_action( 'init', array( $plugin, 'load_textdomain' ) ) );

		$repair_hook = PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle::REPAIR_HOOK;
		$jobs_hook   = PressWOW\MultiLanguage\Jobs\Job_Runner::CRON_HOOK;
		wp_schedule_single_event( time() + 60, $repair_hook, array( 123 ) );
		wp_schedule_event( time() + 60, 'hourly', $jobs_hook );

		self::assertNotFalse( wp_next_scheduled( $repair_hook, array( 123 ) ) );
		self::assertNotFalse( wp_next_scheduled( $jobs_hook ) );

		pwmlang_deactivate();

		self::assertFalse( wp_next_scheduled( $repair_hook, array( 123 ) ) );
		self::assertFalse( wp_next_scheduled( $jobs_hook ) );

		$crons = _get_cron_array();
		foreach ( is_array( $crons ) ? $crons : array() as $timestamp_hooks ) {
			self::assertArrayNotHasKey( $repair_hook, $timestamp_hooks );
			self::assertArrayNotHasKey( $jobs_hook, $timestamp_hooks );
		}
	}
}
