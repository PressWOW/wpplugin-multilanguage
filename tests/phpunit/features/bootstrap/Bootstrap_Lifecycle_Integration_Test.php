<?php
/**
 * Bootstrap lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Plugin;
use PressWOW\MultiLanguage\Sync\Sync_Hooks;

final class Bootstrap_Lifecycle_Integration_Test extends Integration_Test_Case {

	public function test_plugin_initialization_is_idempotent(): void {
		global $wp_filter;
		$before = $this->callback_count( $wp_filter['save_post']->callbacks ?? array(), Sync_Hooks::class, 'post_saved' );
		Plugin::instance()->init();
		self::assertSame( array( 1, 1 ), array( $before, $this->callback_count( $wp_filter['save_post']->callbacks ?? array(), Sync_Hooks::class, 'post_saved' ) ) );
	}

	/**
	 * @dataProvider lifecycle_callbacks
	 */
	public function test_lifecycle_callbacks_flush_rewrites_and_preserve_data( string $callback ): void {
		global $wp_rewrite;
		$post_id = self::factory()->post->create( array_combine( array( 'post_title', 'post_content' ), array( 'Lifecycle sentinel', 'Persist this content.' ) ) );
		update_option( 'pwmlang_lifecycle_sentinel', array( 'preserve' => 'multilingual-data' ), false );
		$original    = $wp_rewrite;
		$rewrite_spy = new class() extends WP_Rewrite {
			public int $flushes = 0;
			public function flush_rules( $hard = true ): void {
				++$this->flushes;
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary rewrite spy restored in finally.
		$wp_rewrite = $rewrite_spy;
		try {
			$callback();
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores original rewrite global.
			$wp_rewrite = $original;
			delete_option( 'pwmlang_lifecycle_sentinel' );
		}
		self::assertSame( array( 1, 'Persist this content.' ), array( $rewrite_spy->flushes, get_post_field( 'post_content', $post_id ) ) );
	}

	/** @return array<string, array{string}> */
	public function lifecycle_callbacks(): array {
		return array(
			'activation'   => array( 'pwmlang_activate' ),
			'deactivation' => array( 'pwmlang_deactivate' ),
		);
	}

	public function test_deactivation_clears_stale_leases_preserves_jobs_and_keeps_live_leases_intact(): void {
		$store = Job_Store_Test_Factory::create();
		$job   = Job::create( 'test-lifecycle', array(), 'lifecycle-job' );
		$lock  = Job_Runner::lock_name( $job->id() );
		$store->save( $job );
		wp_schedule_single_event( time() + 30, Job_Runner::CRON_HOOK );
		foreach ( array( Job_Store::LOCK_OPTION, $lock ) as $name ) {
			$this->acquire_lease( $name, 1 );
			$this->expire_lease( $name );
		}
		pwmlang_deactivate();
		self::assertNotNull( $store->get( $job->id() ) );
		self::assertSame( array( false, false, false ), array( wp_next_scheduled( Job_Runner::CRON_HOOK ), get_option( Job_Store::LOCK_OPTION, false ), get_option( $lock, false ) ) );
		pwmlang_activate();
		self::assertNotNull( $store->get( $job->id() ) );
		self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
		$store_lease = $this->acquire_lease( Job_Store::LOCK_OPTION, 30 );
		$job_lease   = $this->acquire_lease( $lock, 300 );
		try {
			pwmlang_deactivate();
			self::assertSame( array( true, true ), array( $store_lease->is_owner(), $job_lease->is_owner() ) );
			pwmlang_activate();
			self::assertSame( array( true, true ), array( $store_lease->is_owner(), $job_lease->is_owner() ) );
			self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ) );
		} finally {
			$job_lease->release();
			$store_lease->release();
		}
	}

	public function test_deactivation_unschedules_comment_repair_and_job_crons(): void {
		$repair_hook = Comment_Language_Lifecycle::REPAIR_HOOK;
		$jobs_hook   = Job_Runner::CRON_HOOK;
		wp_schedule_single_event( time() + 60, $repair_hook, array( 123 ) );
		wp_schedule_event( time() + 60, 'hourly', $jobs_hook );
		self::assertNotFalse( wp_next_scheduled( $repair_hook, array( 123 ) ) );
		self::assertNotFalse( wp_next_scheduled( $jobs_hook ) );
		pwmlang_deactivate();
		self::assertSame( array( false, false ), array( wp_next_scheduled( $repair_hook, array( 123 ) ), wp_next_scheduled( $jobs_hook ) ) );
		$crons = _get_cron_array();
		foreach ( is_array( $crons ) ? $crons : array() as $timestamp_hooks ) {
			self::assertArrayNotHasKey( $repair_hook, $timestamp_hooks );
			self::assertArrayNotHasKey( $jobs_hook, $timestamp_hooks );
		}
	}

	private function acquire_lease( string $name, int $ttl ): Option_Lease {
		$lease = Option_Lease::acquire( $name, $ttl, Test_Service_Factory::database() );
		self::assertNotNull( $lease );
		return $lease;
	}

	private function expire_lease( string $name ): void {
		global $wpdb;
		$value                = get_option( $name );
		$value['acquired_at'] = time() - 1000;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $name ) );
		wp_cache_delete( $name, 'options' );
	}

	/** @param array<int, array<string, mixed>> $priorities Hook callbacks grouped by priority. */
	private function callback_count( array $priorities, string $class_name, string $method ): int {
		$all = $priorities ? array_merge( ...array_values( $priorities ) ) : array();
		return count(
			array_filter(
				$all,
				static fn( mixed $cb ): bool => is_array( $cb['function'] ?? null ) && $cb['function'][0] instanceof $class_name && ( $cb['function'][1] ?? null ) === $method
			)
		);
	}
}
