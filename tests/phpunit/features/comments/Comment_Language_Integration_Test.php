<?php
/**
 * Comment language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Post_Language_Change_Result;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Comment_Language_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $types;
	private Post_Translations $translations;
	private Comment_Language_Lifecycle $lifecycle;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->seed_languages( array( 'en', 'de' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		$this->languages    = Test_Service_Factory::languages();
		$this->types        = Test_Service_Factory::modes();
		$this->translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->lifecycle    = new Comment_Language_Lifecycle( $wpdb, $this->types, new Language_Mutation_Barrier( $wpdb ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_inserted_and_moved_comments_inherit_their_persisted_post_language(): void {
		$german = $this->post( 'de' );
		foreach ( array( '1', 'spam', 'trash' ) as $status ) {
			$comment_id = $this->comment( $german, $status );
			self::assertSame( array( 'de', 'de' ), array( $this->comment_language( $comment_id ), get_comment( $comment_id )->language ) );
		}
		$comment_id = $this->comment( $this->post( 'en' ) );
		self::assertSame( 'en', $this->comment_language( $comment_id ) );
		$result = wp_update_comment( array_combine( array( 'comment_ID', 'comment_post_ID', 'language' ), array( $comment_id, $german, 'en' ) ), true );
		self::assertSame( array( 1, 'de', 'de' ), array( $result, $this->comment_language( $comment_id ), get_comment( $comment_id )->language ) );
	}

	public function test_failed_insert_and_move_repairs_are_recorded_signaled_and_retryable(): void {
		global $wpdb;
		$german     = $this->post( 'de' );
		$comment_id = $this->comment( $this->post( 'en' ) );
		$fail       = true;
		$lifecycle  = $this->lifecycle_failing_at( 'before_comment_language_update', $fail );

		$events = $this->record_actions(
			array( 'pwmlang_comment_language_repair_pending' ),
			function () use ( $wpdb, $german, $comment_id, $lifecycle, &$fail ): void {
				$wpdb->update( $wpdb->comments, array_combine( array( 'comment_post_ID', 'language' ), array( $german, 'en' ) ), array( 'comment_ID' => $comment_id ) );
				clean_comment_cache( $comment_id );
				self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
				$this->assert_pending( $comment_id, true );
				self::assertSame( 'en', $this->comment_language( $comment_id ) );
				$fail = false;
				self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
				self::assertSame( array( 'de', '', false ), array( $this->comment_language( $comment_id ), $this->pending_meta( $comment_id ), $this->next_retry( $comment_id ) ) );
				$this->clear_comment_language( $comment_id );
				$fail = true;
				$lifecycle->assign_after_insert( $comment_id, get_comment( $comment_id ) );
				$this->assert_pending( $comment_id, true );
				$fail = false;
				self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
				self::assertSame( 'de', $this->comment_language( $comment_id ) );
			}
		);
		self::assertSame( $comment_id, $events[0]['args'][0] ?? null );
	}

	public function test_rejected_cron_persistence_is_reported_and_manual_retry_remains_available(): void {
		$comment_id = $this->comment( $this->post( 'de' ) );
		$fail       = true;
		$lifecycle  = $this->lifecycle_failing_at( 'before_comment_language_update', $fail );

		$events = $this->with_filter(
			'pre_schedule_event',
			static fn(): bool => false,
			function () use ( $comment_id, $lifecycle, &$fail ): array {
				return $this->record_actions(
					array( 'pwmlang_comment_language_repair_pending' ),
					function () use ( $comment_id, $lifecycle, &$fail ): void {
						$this->clear_comment_language( $comment_id );
						self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
						$this->assert_pending( $comment_id, false );

						$fail = false;
						self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
						self::assertSame( array( 'de', '' ), array( $this->comment_language( $comment_id ), $this->pending_meta( $comment_id ) ) );
					}
				);
			}
		);
		self::assertCount( 1, $events );
		self::assertSame( array( $comment_id, 'synthetic comment update failure', true, false ), array( $events[0]['args'][0], $events[0]['args'][1]->getMessage(), $events[0]['args'][2], $events[0]['args'][3] ) );
	}

	public function test_every_recovery_failure_is_contained_after_a_completed_core_write(): void {
		$comment_id = $this->comment( $this->post( 'de' ) );
		$fail       = true;
		$signal     = array();
		$lifecycle  = $this->lifecycle_failing_at( 'before_comment_language_update', $fail, 'synthetic primary failure' );
		$hooks      = array(
			array( 'pre_schedule_event', 'synthetic cron observer failure', 1 ),
			array( 'update_comment_metadata', 'synthetic meta observer failure', 1 ),
			array( 'clean_comment_cache', 'synthetic cache observer failure', 1 ),
			array( 'pwmlang_comment_language_repair_pending', 'synthetic pending observer failure', 4 ),
			array( 'pwmlang_lifecycle_observer_failed', 'synthetic observer-failure observer failure', 2 ),
		);
		$record     = static function ( int $failed_id, Throwable $error, bool $state_persisted, bool $scheduled ) use ( &$signal ): void {
			$signal = array( $failed_id, $error->getMessage(), $state_persisted, $scheduled );
		};
		$registered = array();
		add_action( 'pwmlang_comment_language_repair_pending', $record, 5, 4 );
		foreach ( $hooks as [ $hook, $message, $args ] ) {
			$cb = static function () use ( $message ): never {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic test exception.
				throw new RuntimeException( $message );
			};
			add_filter( $hook, $cb, 10, $args );
			$registered[] = array( $hook, $cb );
		}
		try {
			$this->clear_comment_language( $comment_id );
			self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame( array( $comment_id, 'synthetic primary failure', false, false ), $signal );
			self::assertSame( array( '', false ), array( $this->pending_meta( $comment_id ), $this->next_retry( $comment_id ) ) );
		} finally {
			remove_action( 'pwmlang_comment_language_repair_pending', $record, 5 );
			foreach ( $registered as [ $hook, $cb ] ) {
				remove_filter( $hook, $cb, 10 );
			}
		}
		$fail = false;
		self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
		self::assertSame( 'de', $this->comment_language( $comment_id ) );
	}

	public function test_post_language_change_updates_only_that_posts_comments_and_handles_unassigned(): void {
		$post_id       = $this->post( 'en' );
		$other_post_id = $this->post( 'en' );
		$unassigned_id = $this->post( null );
		$comment_ids   = array( $this->comment( $post_id, '1' ), $this->comment( $post_id, 'spam' ) );
		$other_comment = $this->comment( $other_post_id );
		$null_comment  = $this->comment( $unassigned_id );
		self::assertNull( $this->comment_language( $null_comment ) );

		$changer = $this->changer();
		$this->in_real_transaction(
			array( $post_id, $other_post_id, $unassigned_id ),
			function () use ( $changer, $post_id, $unassigned_id, $comment_ids, $other_comment, $null_comment ): void {
				$this->assert_change_result( $changer->change( $post_id, 'de' ), true );
				foreach ( $comment_ids as $comment_id ) {
					self::assertSame( 'de', $this->comment_language( $comment_id ) );
				}
				self::assertSame( 'en', $this->comment_language( $other_comment ) );
				self::assertNull( Explicit_Dependency_Test_Factory::posts()->find_by_object( $post_id ) );

				$this->assert_change_result( $changer->change( $unassigned_id, 'en' ), true );
				self::assertSame( 'en', $this->comment_language( $null_comment ) );
			}
		);
	}

	public function test_cache_id_read_failure_keeps_post_remapping_retryable(): void {
		$post_id    = $this->post( 'en' );
		$comment_id = $this->comment( $post_id );
		$fail       = true;
		$changer    = $this->changer( $this->lifecycle_failing_at( 'after_comment_cache_ids_read', $fail, 'synthetic cache ID read failure' ) );

		$this->in_real_transaction(
			array( $post_id ),
			function () use ( $changer, $post_id, $comment_id, &$fail ): void {
				$runner = Explicit_Dependency_Test_Factory::remapping_runner( $changer );
				$this->assert_change_result( $changer->change( $post_id, 'de' ), false );
				self::assertTrue( $runner->has_pending( $post_id ) );

				$fail = false;
				$this->assert_change_result( $runner->retry( $post_id ), true );
				self::assertFalse( $runner->has_pending( $post_id ) );
				self::assertSame( 'de', $this->comment_language( $comment_id ) );
			}
		);
	}

	public function test_comment_cache_is_invalidated_immediately_after_commit_and_after_rollback(): void {
		global $wpdb;
		$commit_post = $this->post( 'en' );
		$commit_id   = $this->comment( $commit_post );
		$this->set_post_language( $commit_post, 'de' );
		get_comment( $commit_id );
		self::assertTrue( $this->lifecycle->repair_comment( $commit_id ) );
		self::assertSame( 'de', get_comment( $commit_id )->language );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_deferred( $wpdb ) );

		$stale           = clone get_comment( $commit_id );
		$stale->language = 'en';
		wp_cache_set( $commit_id, $stale, 'comment' );
		$rollback_post = $this->post( 'en' );
		$rollback_id   = $this->comment( $rollback_post );
		$this->in_real_transaction(
			array( $commit_post, $rollback_post ),
			function () use ( $wpdb, $commit_id, $rollback_post, $rollback_id ): void {
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( 'de', get_comment( $commit_id )->language );
				$wpdb->query( 'START TRANSACTION' );
				$this->set_post_language( $rollback_post, 'de' );
				self::assertTrue( $this->lifecycle->repair_comment( $rollback_id ) );
				self::assertSame( 'de', get_comment( $rollback_id )->language );
				$wpdb->query( 'ROLLBACK' );
				After_Commit_Publications::discard_deferred( $wpdb );
				self::assertSame( 'en', get_comment( $rollback_id )->language );
			}
		);
	}

	public function test_translated_posts_and_public_admin_rest_surfaces_share_language_isolation(): void {
		$english_post    = $this->post( 'en' );
		$german_post     = $this->post( 'de' );
		$english_comment = $this->comment( $english_post, null, 'English Surface Author', 'English production surface comment' );
		$german_comment  = $this->comment( $german_post, null, 'German Surface Author', 'German production surface comment' );
		$this->translations->attach( $english_post, 'en' );
		$this->translations->attach( $german_post, 'de', $english_post );
		self::assertSame( array( $english_comment ), get_comments( array_combine( array( 'post_id', 'fields', 'language' ), array( $english_post, 'ids', 'en' ) ) ) );
		self::assertSame( array( $german_comment ), get_comments( array_combine( array( 'post_id', 'fields', 'language' ), array( $german_post, 'ids', 'de' ) ) ) );

		wp_set_current_user( 0 );
		set_current_screen( 'front' );
		$this->assert_only_german( get_comments( array_combine( array( 'fields', 'language' ), array( 'ids', 'de' ) ) ), $german_comment, $english_comment );
		$widget_args   = array_combine( array( 'before_widget', 'after_widget', 'before_title', 'after_title' ), array( '<section>', '</section>', '<h2>', '</h2>' ) );
		$widget_output = $this->capture( static fn() => ( new WP_Widget_Recent_Comments() )->widget( $widget_args, array( 'number' => 5 ) ) );
		self::assertStringContainsString( 'English Surface Author', $widget_output );
		self::assertStringNotContainsString( 'German Surface Author', $widget_output );
		$feed = new WP_Query( array_combine( array( 'feed', 'withcomments', 'language' ), array( 'comments-rss2', 1, 'de' ) ) );
		$this->assert_only_german( array_map( 'intval', wp_list_pluck( $feed->comments, 'comment_ID' ) ), $german_comment, $english_comment );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments.php' );
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		$dashboard_output = $this->capture( static fn() => wp_dashboard_recent_comments( 5 ) );
		self::assertStringContainsString( 'English production surface comment', $dashboard_output );
		self::assertStringContainsString( 'German production surface comment', $dashboard_output );
		$this->assert_only_german( wp_list_pluck( $this->rest_json( 'GET', '/wp/v2/comments', array( 'language' => 'de' ), false )->get_data(), 'id' ), $german_comment, $english_comment );
	}

	public function test_comment_bulk_update_uses_the_post_id_index(): void {
		global $wpdb;
		$post_id    = $this->post( 'en' );
		$comment_id = $this->comment( $post_id );
		self::assertSame( 'en', $this->comment_language( $comment_id ) );
		$captured = $this->count_queries( fn() => $this->lifecycle->remap_post( $post_id, 'en', 'de' ) );
		self::assertSame( 'de', $this->comment_language( $comment_id ) );
		$updates = array_values( array_filter( $captured['queries'], static fn( string $sql ): bool => 1 === preg_match( '/^\s*UPDATE\b/i', $sql ) && str_contains( $sql, $wpdb->comments ) ) );
		self::assertCount( 1, $updates );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Explains the real UPDATE SQL captured from Comment_Language_Lifecycle::remap_post().
		$plan = $wpdb->get_row( 'EXPLAIN ' . $updates[0], ARRAY_A );
		self::assertIsArray( $plan );
		self::assertStringContainsString( 'comment_post_ID', (string) ( $plan['possible_keys'] ?? '' ) );
	}

	private function assert_pending( int $comment_id, bool $scheduled ): void {
		$state = $this->pending_meta( $comment_id );
		self::assertIsArray( $state );
		self::assertSame( array( $scheduled, $scheduled ), array( $state['scheduled'], is_int( $this->next_retry( $comment_id ) ) ) );
	}

	private function assert_change_result( mixed $result, bool $complete ): void {
		self::assertInstanceOf( Post_Language_Change_Result::class, $result );
		self::assertSame( $complete, $result->remapping_complete() );
	}

	/** @param array<int, mixed> $ids */
	private function assert_only_german( array $ids, int $german, int $english ): void {
		self::assertContains( $german, $ids );
		self::assertNotContains( $english, $ids );
	}

	private function changer( ?Comment_Language_Lifecycle $lifecycle = null ): Post_Language_Changer {
		global $wpdb;
		return Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, new Pending_Remapping_Migrator( $wpdb ), null, array( $lifecycle ?? $this->lifecycle, 'remap_post' ) );
	}

	/** @param array<int, int> $cleanup_posts */
	private function in_real_transaction( array $cleanup_posts, callable $callback ): void {
		$this->without_test_transaction(
			$callback,
			static function () use ( $cleanup_posts ): void {
				foreach ( $cleanup_posts as $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
		);
	}

	private function lifecycle_failing_at( string $target_checkpoint, bool &$fail, string $message = 'synthetic comment update failure' ): Comment_Language_Lifecycle {
		global $wpdb;
		return new Comment_Language_Lifecycle(
			$wpdb,
			$this->types,
			new Language_Mutation_Barrier( $wpdb ),
			static function ( string $checkpoint ) use ( $target_checkpoint, &$fail, $message ): void {
				if ( $fail && $target_checkpoint === $checkpoint ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Synthetic test exception.
					throw new RuntimeException( $message );
				}
			}
		);
	}

	private function comment( int $post_id, ?string $approved = null, ?string $author = null, ?string $content = null ): int {
		$args = array_filter( array_combine( array( 'comment_post_ID', 'comment_approved', 'comment_author', 'comment_content' ), array( $post_id, $approved, $author, $content ) ), static fn( mixed $v ): bool => null !== $v );
		return self::factory()->comment->create( $args );
	}

	private function post( ?string $language ): int {
		global $wpdb;
		$post_id = self::factory()->post->create();
		if ( null === $language ) {
			$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
		} else {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}

	private function comment_language( int $comment_id ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id ) );
		return is_string( $value ) ? $value : null;
	}

	private function clear_comment_language( int $comment_id ): void {
		global $wpdb;
		$wpdb->update( $wpdb->comments, array( 'language' => null ), array( 'comment_ID' => $comment_id ) );
	}

	private function pending_meta( int $comment_id ): mixed {
		return get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true );
	}

	private function next_retry( int $comment_id ): int|false {
		return wp_next_scheduled( 'pwmlang_retry_comment_language', array( $comment_id ) );
	}

	private function capture( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}
}
