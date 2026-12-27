<?php
/**
 * Comment language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Language_Change_Result;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/**
 * Verifies that comments inherit and follow only their post language.
 */
final class Comment_Language_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Content_Mode_Registry $types;

	private Post_Translations $translations;

	private Comment_Language_Lifecycle $lifecycle;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'en', 'de' ) as $position => $code ) {
			$this->languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_' . strtoupper( $code ),
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->languages->set_default( 'en' );
		$settings                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array( 'post' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$this->types        = Test_Service_Factory::modes();
		$this->translations = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$this->lifecycle    = new Comment_Language_Lifecycle( $wpdb, $this->types, new Language_Mutation_Barrier( $wpdb ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_inserted_comments_immediately_inherit_their_post_language_in_every_status(): void {
		$post_id = $this->post( 'de' );
		$ids     = array(
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_approved' => '1',
				)
			),
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_approved' => 'spam',
				)
			),
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_approved' => 'trash',
				)
			),
		);

		foreach ( $ids as $comment_id ) {
			self::assertSame( 'de', $this->comment_language( $comment_id ) );
			self::assertSame( 'de', get_comment( $comment_id )->language );
		}
	}

	public function test_comment_updates_recalculate_from_the_persisted_comment_post_id(): void {
		$english    = $this->post( 'en' );
		$german     = $this->post( 'de' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $english ) );
		self::assertSame( 'en', $this->comment_language( $comment_id ) );

		$result = wp_update_comment(
			array(
				'comment_ID'      => $comment_id,
				'comment_post_ID' => $german,
				'language'        => 'en',
			),
			true
		);

		self::assertSame( 1, $result );
		self::assertSame( 'de', $this->comment_language( $comment_id ) );
		self::assertSame( 'de', get_comment( $comment_id )->language );
	}

	public function test_failed_insert_and_move_repairs_are_recorded_signaled_and_retryable(): void {
		global $wpdb;

		$english    = $this->post( 'en' );
		$german     = $this->post( 'de' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $english ) );
		$fail       = true;
		$signals    = array();
		$lifecycle  = new Comment_Language_Lifecycle(
			$wpdb,
			$this->types,
			new Language_Mutation_Barrier( $wpdb ),
			static function ( string $checkpoint ) use ( &$fail ): void {
				if ( $fail && 'before_comment_language_update' === $checkpoint ) {
					throw new RuntimeException( 'synthetic comment update failure' );
				}
			}
		);
		$observer   = static function ( int $failed_id ) use ( &$signals ): void {
			$signals[] = $failed_id;
		};
		add_action( 'pwmlang_comment_language_repair_pending', $observer, 10, 1 );

		try {
			$wpdb->update(
				$wpdb->comments,
				array(
					'comment_post_ID' => $german,
					'language'        => 'en',
				),
				array( 'comment_ID' => $comment_id )
			);
			clean_comment_cache( $comment_id );

			self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame( array( $comment_id ), $signals );
			$state = get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true );
			self::assertIsArray( $state );
			self::assertTrue( $state['scheduled'] );
			self::assertIsInt( wp_next_scheduled( 'pwmlang_retry_comment_language', array( $comment_id ) ) );
			self::assertSame( 'en', $this->comment_language( $comment_id ) );

			$fail = false;
			self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame( 'de', $this->comment_language( $comment_id ) );
			self::assertSame( '', get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true ) );
			self::assertFalse( wp_next_scheduled( 'pwmlang_retry_comment_language', array( $comment_id ) ) );

			$wpdb->update(
				$wpdb->comments,
				array( 'language' => null ),
				array( 'comment_ID' => $comment_id )
			);
			$fail = true;
			$lifecycle->assign_after_insert( $comment_id, get_comment( $comment_id ) );
			$state = get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true );
			self::assertIsArray( $state );
			self::assertTrue( $state['scheduled'] );
			$fail = false;
			self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame( 'de', $this->comment_language( $comment_id ) );
		} finally {
			remove_action( 'pwmlang_comment_language_repair_pending', $observer, 10 );
		}
	}

	public function test_rejected_cron_persistence_is_reported_and_manual_retry_remains_available(): void {
		global $wpdb;

		$post_id    = $this->post( 'de' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$fail       = true;
		$signal     = array();
		$lifecycle  = new Comment_Language_Lifecycle(
			$wpdb,
			$this->types,
			new Language_Mutation_Barrier( $wpdb ),
			static function ( string $checkpoint ) use ( &$fail ): void {
				if ( $fail && 'before_comment_language_update' === $checkpoint ) {
					throw new RuntimeException( 'synthetic comment update failure' );
				}
			}
		);
		$reject     = static fn(): bool => false;
		$observer   = static function (
			int $failed_id,
			Throwable $error,
			bool $state_persisted,
			bool $scheduled
		) use ( &$signal ): void {
			$signal = array( $failed_id, $error->getMessage(), $state_persisted, $scheduled );
		};
		add_filter( 'pre_schedule_event', $reject );
		add_action( 'pwmlang_comment_language_repair_pending', $observer, 10, 4 );

		try {
			$wpdb->update(
				$wpdb->comments,
				array( 'language' => null ),
				array( 'comment_ID' => $comment_id )
			);
			self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
			self::assertFalse( wp_next_scheduled( 'pwmlang_retry_comment_language', array( $comment_id ) ) );
			self::assertSame(
				array( $comment_id, 'synthetic comment update failure', true, false ),
				$signal
			);
			$state = get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true );
			self::assertIsArray( $state );
			self::assertFalse( $state['scheduled'] );

			$fail = false;
			self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame( 'de', $this->comment_language( $comment_id ) );
			self::assertSame( '', get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true ) );
		} finally {
			remove_filter( 'pre_schedule_event', $reject );
			remove_action( 'pwmlang_comment_language_repair_pending', $observer, 10 );
		}
	}

	public function test_every_recovery_failure_is_contained_after_a_completed_core_write(): void {
		global $wpdb;

		$post_id    = $this->post( 'de' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$fail       = true;
		$signal     = array();
		$lifecycle  = new Comment_Language_Lifecycle(
			$wpdb,
			$this->types,
			new Language_Mutation_Barrier( $wpdb ),
			static function ( string $checkpoint ) use ( &$fail ): void {
				if ( $fail && 'before_comment_language_update' === $checkpoint ) {
					throw new RuntimeException( 'synthetic primary failure' );
				}
			}
		);
		$cron_throw = static function (): never {
			throw new RuntimeException( 'synthetic cron observer failure' );
		};
		$meta_throw = static function (): never {
			throw new RuntimeException( 'synthetic meta observer failure' );
		};
		$cache_throw = static function (): void {
			throw new RuntimeException( 'synthetic cache observer failure' );
		};
		$record      = static function (
			int $failed_id,
			Throwable $error,
			bool $state_persisted,
			bool $scheduled
		) use ( &$signal ): void {
			$signal = array( $failed_id, $error->getMessage(), $state_persisted, $scheduled );
		};
		$action_throw = static function (): void {
			throw new RuntimeException( 'synthetic pending observer failure' );
		};
		$observer_throw = static function (): void {
			throw new RuntimeException( 'synthetic observer-failure observer failure' );
		};

		add_filter( 'pre_schedule_event', $cron_throw );
		add_filter( 'update_comment_metadata', $meta_throw );
		add_action( 'clean_comment_cache', $cache_throw );
		add_action( 'pwmlang_comment_language_repair_pending', $record, 5, 4 );
		add_action( 'pwmlang_comment_language_repair_pending', $action_throw, 10, 4 );
		add_action( 'pwmlang_lifecycle_observer_failed', $observer_throw, 10, 2 );

		try {
			$wpdb->update(
				$wpdb->comments,
				array( 'language' => null ),
				array( 'comment_ID' => $comment_id )
			);
			self::assertFalse( $lifecycle->repair_comment( $comment_id ) );
			self::assertSame(
				array( $comment_id, 'synthetic primary failure', false, false ),
				$signal
			);
			self::assertSame( '', get_comment_meta( $comment_id, Comment_Language_Lifecycle::PENDING_META, true ) );
			self::assertFalse( wp_next_scheduled( 'pwmlang_retry_comment_language', array( $comment_id ) ) );
		} finally {
			remove_filter( 'pre_schedule_event', $cron_throw );
			remove_filter( 'update_comment_metadata', $meta_throw );
			remove_action( 'clean_comment_cache', $cache_throw );
			remove_action( 'pwmlang_comment_language_repair_pending', $record, 5 );
			remove_action( 'pwmlang_comment_language_repair_pending', $action_throw, 10 );
			remove_action( 'pwmlang_lifecycle_observer_failed', $observer_throw, 10 );
		}

		$fail = false;
		self::assertTrue( $lifecycle->repair_comment( $comment_id ) );
		self::assertSame( 'de', $this->comment_language( $comment_id ) );
	}

	public function test_post_language_change_updates_only_that_posts_comments_without_membership(): void {
		global $wpdb;

		$post_id       = $this->post( 'en' );
		$other_post_id = $this->post( 'en' );
		$comment_ids   = array(
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_approved' => '1',
				)
			),
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_approved' => 'spam',
				)
			),
		);
		$other_comment = self::factory()->comment->create( array( 'comment_post_ID' => $other_post_id ) );
		$changer       = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			new Pending_Remapping_Migrator( $wpdb ),
			null,
			array( $this->lifecycle, 'remap_post' )
		);

		$this->without_test_transaction(
			function () use ( $changer, $post_id, $comment_ids, $other_comment ): void {
				$result = $changer->change( $post_id, 'de' );
				self::assertInstanceOf( Post_Language_Change_Result::class, $result );
				self::assertTrue( $result->remapping_complete() );
				foreach ( $comment_ids as $comment_id ) {
					self::assertSame( 'de', $this->comment_language( $comment_id ) );
				}
				self::assertSame( 'en', $this->comment_language( $other_comment ) );
				self::assertNull( ( Explicit_Dependency_Test_Factory::posts() )->find_by_object( $post_id ) );
			},
			array( $post_id, $other_post_id )
		);
	}

	/**
	 * Run production-autocommit behavior and remove committed fixtures.
	 *
	 * @param array<int, int> $post_ids Fixture post IDs.
	 */
	private function without_test_transaction( callable $assertion, array $post_ids ): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$assertion();
		} finally {
			foreach ( $post_ids as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_unassigned_comments_transition_with_their_post_to_the_default_language(): void {
		global $wpdb;

		$post_id    = $this->post( null );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		self::assertNull( $this->comment_language( $comment_id ) );

		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			new Pending_Remapping_Migrator( $wpdb ),
			null,
			array( $this->lifecycle, 'remap_post' )
		);
		$this->without_test_transaction(
			function () use ( $changer, $post_id, $comment_id ): void {
				$result = $changer->change( $post_id, 'en' );
				self::assertInstanceOf( Post_Language_Change_Result::class, $result );
				self::assertTrue( $result->remapping_complete() );
				self::assertSame( 'en', $this->comment_language( $comment_id ) );
			},
			array( $post_id )
		);
	}

	public function test_cache_id_read_failure_keeps_post_remapping_retryable(): void {
		global $wpdb;

		$post_id    = $this->post( 'en' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$fail       = true;
		$lifecycle  = new Comment_Language_Lifecycle(
			$wpdb,
			$this->types,
			new Language_Mutation_Barrier( $wpdb ),
			static function ( string $checkpoint ) use ( &$fail ): void {
				if ( $fail && 'after_comment_cache_ids_read' === $checkpoint ) {
					throw new RuntimeException( 'synthetic cache ID read failure' );
				}
			}
		);
		$changer    = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			new Pending_Remapping_Migrator( $wpdb ),
			null,
			array( $lifecycle, 'remap_post' )
		);

		$this->without_test_transaction(
			function () use ( $changer, $post_id, $comment_id, &$fail ): void {
				$result = $changer->change( $post_id, 'de' );
				self::assertInstanceOf( Post_Language_Change_Result::class, $result );
				self::assertFalse( $result->remapping_complete() );
				self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );

				$fail  = false;
				$retry = Explicit_Dependency_Test_Factory::remapping_runner( $changer )->retry( $post_id );
				self::assertInstanceOf( Post_Language_Change_Result::class, $retry );
				self::assertTrue( $retry->remapping_complete() );
				self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
				self::assertSame( 'de', $this->comment_language( $comment_id ) );
			},
			array( $post_id )
		);
	}

	public function test_comment_cache_is_invalidated_immediately_and_after_commit(): void {
		global $wpdb;

		$post_id    = $this->post( 'en' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		get_comment( $comment_id );

		self::assertTrue( $this->lifecycle->repair_comment( $comment_id ) );
		self::assertSame( 'de', get_comment( $comment_id )->language );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );

		$stale           = clone get_comment( $comment_id );
		$stale->language = 'en';
		wp_cache_set( $comment_id, $stale, 'comment' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( 'de', get_comment( $comment_id )->language );
		wp_delete_post( $post_id, true );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_comment_cache_is_invalidated_after_rollback(): void {
		global $wpdb;

		$post_id    = $this->post( 'en' );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );

		self::assertTrue( $this->lifecycle->repair_comment( $comment_id ) );
		self::assertSame( 'de', get_comment( $comment_id )->language );
		$wpdb->query( 'ROLLBACK' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		self::assertSame( 'en', get_comment( $comment_id )->language );
		wp_delete_post( $post_id, true );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_translated_posts_keep_separate_comment_threads(): void {
		$english         = $this->post( 'en' );
		$german          = $this->post( 'de' );
		$english_comment = self::factory()->comment->create( array( 'comment_post_ID' => $english ) );
		$german_comment  = self::factory()->comment->create( array( 'comment_post_ID' => $german ) );
		$this->translations->attach( $english, 'en' );
		$this->translations->attach( $german, 'de', $english );

		self::assertSame(
			array( $english_comment ),
			get_comments(
				array(
					'post_id'  => $english,
					'fields'   => 'ids',
					'language' => 'en',
				)
			)
		);
		self::assertSame(
			array( $german_comment ),
			get_comments(
				array(
					'post_id'  => $german,
					'fields'   => 'ids',
					'language' => 'de',
				)
			)
		);
	}

	public function test_global_widget_dashboard_feed_and_rest_surfaces_share_language_isolation(): void {
		global $wp_rest_server;

		$english_post    = $this->post( 'en' );
		$german_post     = $this->post( 'de' );
		$english_comment = self::factory()->comment->create(
			array(
				'comment_post_ID' => $english_post,
				'comment_content' => 'English production surface comment',
				'comment_author'  => 'English Surface Author',
			)
		);
		$german_comment  = self::factory()->comment->create(
			array(
				'comment_post_ID' => $german_post,
				'comment_content' => 'German production surface comment',
				'comment_author'  => 'German Surface Author',
			)
		);
		wp_set_current_user( 0 );
		set_current_screen( 'front' );

		$global_ids = get_comments(
			array(
				'fields'   => 'ids',
				'language' => 'de',
			)
		);
		self::assertContains( $german_comment, $global_ids );
		self::assertNotContains( $english_comment, $global_ids );

		$widget = new WP_Widget_Recent_Comments();
		ob_start();
		$widget->widget(
			array(
				'before_widget' => '<section>',
				'after_widget'  => '</section>',
				'before_title'  => '<h2>',
				'after_title'   => '</h2>',
			),
			array( 'number' => 5 )
		);
		$widget_output = (string) ob_get_clean();
		self::assertStringContainsString( 'English Surface Author', $widget_output );
		self::assertStringNotContainsString( 'German Surface Author', $widget_output );

		$feed = new WP_Query(
			array(
				'feed'         => 'comments-rss2',
				'withcomments' => 1,
				'language'     => 'de',
			)
		);
		$feed_ids = array_map( 'intval', wp_list_pluck( $feed->comments, 'comment_ID' ) );
		self::assertContains( $german_comment, $feed_ids );
		self::assertNotContains( $english_comment, $feed_ids );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments.php' );
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		ob_start();
		wp_dashboard_recent_comments( 5 );
		$dashboard_output = (string) ob_get_clean();
		self::assertStringContainsString( 'English production surface comment', $dashboard_output );
		self::assertStringContainsString( 'German production surface comment', $dashboard_output );

		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'language', 'de' );
		$rest_ids = wp_list_pluck( rest_do_request( $request )->get_data(), 'id' );
		self::assertContains( $german_comment, $rest_ids );
		self::assertNotContains( $english_comment, $rest_ids );
	}

	public function test_comment_bulk_update_uses_the_post_id_index(): void {
		global $wpdb;

		$sql = $wpdb->prepare(
			'EXPLAIN UPDATE %i SET language = %s WHERE comment_post_ID = %d',
			$wpdb->comments,
			'de',
			123
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$plan = $wpdb->get_row( $sql, ARRAY_A );

		self::assertSame( 'comment_post_ID', (string) $plan['key'] );
	}

	private function post( ?string $language ): int {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		return $post_id;
	}

	private function comment_language( int $comment_id ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id )
		);

		return is_string( $value ) ? $value : null;
	}
}
