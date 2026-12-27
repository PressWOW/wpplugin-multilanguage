<?php
/**
 * Post translation creation integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/**
 * Verifies saved, permission-safe, idempotent post translation creation.
 */
final class Post_Translation_Creation_Integration_Test extends WP_UnitTestCase {

	private const ABSENT_LINKED_META = 'pwmlang_test_absent_linked_value';

	private Test_Language_Runtime $languages;

	private Content_Mode_Registry $types;

	private Post_Translation_Repository $repository;

	private Post_Translations $translations;

	private Post_Language_Lifecycle $lifecycle;

	private Sync_Engine $sync;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Sync_Engine::OPTION );
		delete_option( Schema::VERSION_OPTION );
		\PressWOW\MultiLanguage\Jobs\Job_Store::clear_locks( Test_Service_Factory::database() );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		add_post_type_support( 'post', 'page-attributes' );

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
		$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']                    = array( 'post' => 'linked' );
		$settings['taxonomy_modes']                     = array();
		$settings['internal_gutenberg_post_types']      = array();
		$settings['field_selections']['post']['post']   = array(
			'copy' => array( 'menu_order', 'status' ),
			'link' => array( 'ping_status', 'status' ),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$this->types        = Test_Service_Factory::modes();
		$this->repository   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->translations = Translation_Service_Test_Factory::posts(
			$this->repository,
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$this->lifecycle    = new Post_Language_Lifecycle( $this->types, $this->languages->catalog, $this->languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$sync_plan          = new Sync_Plan( Explicit_Dependency_Test_Factory::fields(), Explicit_Dependency_Test_Factory::settings() );
		$term_repository    = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$group_lock         = new Group_Lock( $wpdb );
		$this->sync         = Explicit_Dependency_Test_Factory::sync_engine(
			$sync_plan,
			$this->repository,
			$term_repository,
			$this->languages->catalog,
			$this->languages->availability,
			$group_lock,
			$wpdb
		);
		$this->lifecycle->register_hooks();
		$this->translations->register_hooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_action( 'wp_after_insert_post', array( $this->lifecycle, 'assign_after_insert' ), 10 );
		remove_action( 'deleted_post', array( $this->translations, 'delete_post' ), 10 );
		remove_post_type_support( 'post', 'page-attributes' );
		unregister_post_type( 'pwml_item' );
		parent::tear_down();
	}

	public function test_creation_from_any_member_saves_nonempty_draft_copies_fields_links_and_publishes_event(): void {
		global $wpdb;

		$source = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create(
				array(
					'post_status'  => 'publish',
					'post_title'   => 'Rock & Roll',
					'post_content' => '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->',
					'post_excerpt' => '“Exact”',
					'menu_order'   => 17,
					'ping_status'  => 'closed',
				)
			)
		);
		$default_member = $this->lifecycle->with_language(
			'de',
			static fn(): int => self::factory()->post->create(
				array(
					'post_title'   => 'Deutsch',
					'post_content' => 'Deutsch',
					'ping_status'  => 'closed',
				)
			)
		);
		$this->translations->attach( $default_member, 'de' );
		$this->translations->attach( $source, 'en', $default_member );
		$events   = array();
		$promoted = array();
		$listener = static function ( string $kind, int $from, int $to, string $language, string $taxonomy ) use ( &$events ): void {
			$events[] = compact( 'kind', 'from', 'to', 'language', 'taxonomy' );
		};
		$status_listener = static function ( string $new_status, string $old_status, WP_Post $post ) use ( &$promoted ): void {
			if ( 'Rock & Roll' === $post->post_title && 'publish' === $new_status && 'publish' !== $old_status ) {
				$promoted[] = $post->ID;
			}
		};
		add_action( 'pwmlang_translation_created', $listener, 10, 5 );
		add_action( 'transition_post_status', $status_listener, 20, 3 );

		try {
			$target = $this->creator()->create( $source, 'fr' );
		} finally {
			if ( is_int( $target ?? null ) ) {
				$wpdb->query( 'COMMIT' );
				\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
				$wpdb->query( 'START TRANSACTION' );
			}
			remove_action( 'pwmlang_translation_created', $listener, 10 );
			remove_action( 'transition_post_status', $status_listener, 20 );
		}

		self::assertIsInt( $target );
		$copied = get_post( $target );
		self::assertInstanceOf( WP_Post::class, $copied );
		self::assertSame( 'draft', $copied->post_status );
		self::assertSame( array(), $promoted, 'A new translation must never pass through a copied published status.' );
		self::assertSame( 'Rock & Roll', $copied->post_title );
		self::assertSame( '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->', $copied->post_content );
		self::assertSame( '“Exact”', $copied->post_excerpt );
		self::assertSame( 17, $copied->menu_order );
		self::assertSame( 'closed', $copied->ping_status );
		self::assertSame( 'fr', $this->language( $target ) );
		self::assertSame(
			array( 'de' => $default_member, 'en' => $source, 'fr' => $target ),
			$this->translations->get_map( $source )->translations()
		);
		self::assertSame(
			array(
				array(
					'kind'     => 'post',
					'from'     => $source,
					'to'       => $target,
					'language' => 'fr',
					'taxonomy' => '',
				),
			),
			$events
		);
	}

	public function test_creation_without_default_member_initializes_linked_fields_from_oldest_member_with_save_hooks_active(): void {
		$register_field = static function ( array $fields, string $post_type ): array {
			if ( 'post' === $post_type ) {
				$fields['absent_linked_value'] = array(
					'key'      => 'absent_linked_value',
					'label'    => 'Absent linked value',
					'storage'  => 'post_meta',
					'meta_key' => self::ABSENT_LINKED_META,
					'copy'     => true,
					'link'     => true,
				);
			}

			return $fields;
		};
		add_filter( 'pwmlang_post_fields', $register_field, 10, 2 );
		$source = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create(
				array(
					'post_title'  => 'Oldest linked source',
					'ping_status' => 'closed',
				)
			)
		);

		add_action( 'save_post', array( $this->sync, 'post_saved' ), 30, 3 );
		try {
			$target = $this->creator()->create( $source, 'fr' );
		} finally {
			remove_action( 'save_post', array( $this->sync, 'post_saved' ), 30 );
			remove_filter( 'pwmlang_post_fields', $register_field, 10 );
		}

		self::assertIsInt( $target );
		self::assertFalse( metadata_exists( 'post', $source, self::ABSENT_LINKED_META ) );
		self::assertSame( 'closed', get_post( $source )->ping_status, 'Translation creation must not overwrite the oldest member before initialization.' );
		self::assertSame( 'closed', get_post( $target )->ping_status );
	}

	public function test_existing_target_is_returned_without_duplicate_or_event(): void {
		$source = $this->source();
		$first  = $this->creator()->create( $source, 'fr' );
		self::assertIsInt( $first );
		$count  = wp_count_posts( 'post' )->draft;
		$events = 0;
		$listen = static function () use ( &$events ): void {
			++$events;
		};
		add_action( 'pwmlang_translation_created', $listen );

		try {
			$second = $this->creator()->create( $source, 'fr' );
		} finally {
			remove_action( 'pwmlang_translation_created', $listen );
		}

		self::assertSame( $first, $second );
		self::assertSame( $count, wp_count_posts( 'post' )->draft );
		self::assertSame( 0, $events );
	}

	public function test_creation_preserves_an_untitled_empty_source_as_an_untitled_draft(): void {
		$allow_empty = static fn(): bool => false;
		add_filter( 'wp_insert_post_empty_content', $allow_empty, 10 );
		try {
			$source = $this->lifecycle->with_language(
				'en',
				static fn(): int|WP_Error => wp_insert_post(
					array(
						'post_type'   => 'post',
						'post_status' => 'draft',
					),
					true
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, 10 );
		}
		self::assertIsInt( $source );

		$target = $this->creator()->create( $source, 'fr' );

		self::assertIsInt( $target );
		self::assertSame( 'draft', get_post_status( $target ) );
		self::assertSame( '', get_post( $target )->post_title );
		self::assertSame( '', get_post( $target )->post_content );
		self::assertSame( 'fr', $this->language( $target ) );
	}

	public function test_final_post_insert_fault_overrides_empty_draft_allowance_without_leaving_a_target(): void {
		global $wpdb;

		$source = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create(
				array( 'post_title' => '[PWMLANG E2E FAULT] post' )
			)
		);
		$post_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$fault      = static function ( bool $maybe_empty, array $postarr ): bool {
			return str_starts_with( (string) ( $postarr['post_title'] ?? '' ), '[PWMLANG E2E FAULT]' ) ? true : $maybe_empty;
		};
		add_filter( 'wp_insert_post_empty_content', $fault, PHP_INT_MAX, 2 );

		try {
			$result = $this->creator()->create( $source, 'fr' );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $fault, PHP_INT_MAX );
		}

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_translation_creation_failed', $result->get_error_code() );
		self::assertSame( $post_count, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
		self::assertSame( array( 'en' => $source ), $this->translations->get_map( $source )->translations() );
		self::assertNull( $this->translations->get_translation( $source, 'fr' ) );
		self::assertSame(
			array( $source ),
			array_map(
				'intval',
				$wpdb->get_col( "SELECT post_id FROM {$wpdb->prefix}pwmlang_post_translations ORDER BY post_id" )
			)
		);
	}

	public function test_throwing_created_observer_cannot_compensate_a_durable_translation(): void {
		global $wpdb;

		$source = $this->source();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$throw = static function (): void {
			throw new RuntimeException( 'synthetic created observer failure' );
		};
		add_action( 'pwmlang_translation_created', $throw, 10, 4 );

		try {
			$target = $this->creator()->create( $source, 'fr' );
			self::assertIsInt( $target );
			self::assertInstanceOf( WP_Post::class, get_post( $target ) );
			self::assertSame( $target, $this->translations->get_translation( $source, 'fr' ) );
		} finally {
			remove_action( 'pwmlang_translation_created', $throw, 10 );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_creation_requires_source_edit_and_target_create_capabilities(): void {
		$source  = $this->source();
		$creator = $this->creator();

		wp_set_current_user( 0 );
		$denied = $creator->create( $source, 'fr' );
		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_cannot_edit_source', $denied->get_error_code() );

		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
		$denied = $creator->create( $source, 'fr' );
		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_cannot_edit_source', $denied->get_error_code() );
		self::assertNull( $this->translations->get_translation( $source, 'fr' ) );
	}

	public function test_creation_checks_the_target_types_mapped_create_posts_capability_separately(): void {
		register_post_type(
			'pwml_item',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
				'capabilities' => array(
					'edit_post'    => 'edit_pwml_item',
					'read_post'    => 'read_pwml_item',
					'delete_post'  => 'delete_pwml_item',
					'edit_posts'   => 'edit_pwml_items',
					'create_posts' => 'create_pwml_items',
				),
				'map_meta_cap' => false,
			)
		);
		$settings                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array(
			'post'      => 'linked',
			'pwml_item' => 'linked',
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$source = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'  => 'pwml_item',
					'post_title' => 'Restricted source',
				)
			)
		);
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		self::assertInstanceOf( WP_User::class, $user );
		$user->add_cap( 'edit_pwml_item' );
		wp_set_current_user( $user_id );
		self::assertTrue( current_user_can( 'edit_post', $source ) );
		self::assertFalse( current_user_can( 'create_pwml_items' ) );

		$result = $this->creator()->create( $source, 'fr' );
		self::assertWPError( $result );
		self::assertSame( 'pwmlang_cannot_create_target', $result->get_error_code() );
	}

	public function test_failure_deletes_only_the_created_draft_and_preserves_source_content(): void {
		$source = $this->source();
		$before = get_post( $source );
		self::assertInstanceOf( WP_Post::class, $before );
		$seen_target = 0;
		$creator     = $this->creator(
			static function ( string $stage, int $target_id ) use ( &$seen_target ): void {
				if ( 'attached' === $stage ) {
					$seen_target = $target_id;
					throw new RuntimeException( 'synthetic copy failure' );
				}
			}
		);

		$result = $creator->create( $source, 'fr' );

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_translation_creation_failed', $result->get_error_code() );
		self::assertGreaterThan( 0, $seen_target );
		self::assertNull( get_post( $seen_target ) );
		self::assertNull( $this->repository->find_by_object( $seen_target ) );
		self::assertSame( $before->post_title, get_post( $source )->post_title );
		self::assertSame( $before->post_content, get_post( $source )->post_content );
		self::assertSame( array( 'en' => $source ), $this->translations->get_map( $source )->translations() );
	}

	public function test_failure_never_deletes_a_created_post_that_was_promoted_by_a_hook(): void {
		$source      = $this->source();
		$seen_target = 0;
		$creator     = $this->creator(
			static function ( string $stage, int $target_id ) use ( &$seen_target ): void {
				if ( 'attached' !== $stage ) {
					return;
				}
				$seen_target = $target_id;
				$result      = wp_update_post(
					array(
						'ID'          => $target_id,
						'post_status' => 'publish',
					),
					true
				);
				if ( $result instanceof WP_Error ) {
					throw new RuntimeException( 'synthetic promotion failed' );
				}
				throw new RuntimeException( 'synthetic post-promotion failure' );
			}
		);

		$result = $creator->create( $source, 'fr' );

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_translation_creation_incomplete', $result->get_error_code() );
		self::assertGreaterThan( 0, $seen_target );
		self::assertSame( 'publish', get_post_status( $seen_target ) );
		self::assertNotNull( $this->repository->find_by_object( $seen_target ) );
		self::assertSame( $seen_target, $result->get_error_data()['target_id'] ?? 0 );
		self::assertTrue( $result->get_error_data()['recoverable'] ?? false );
	}

	public function test_created_event_waits_for_outer_commit_and_is_discarded_on_rollback(): void {
		global $wpdb;

		$source = $this->source();
		$events = 0;
		$listen = static function () use ( &$events ): void {
			++$events;
		};
		add_action( 'pwmlang_translation_created', $listen );

		try {
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
			$target = $this->creator()->create( $source, 'fr' );
			self::assertIsInt( $target );
			self::assertSame( 0, $events );
			self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( 0, $events );
		} finally {
			remove_action( 'pwmlang_translation_created', $listen );
		}
	}

	private function creator( ?callable $checkpoint = null ): Post_Translation_Creator {
		global $wpdb;

		return new Post_Translation_Creator(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			$this->translations,
			$this->sync,
			$this->lifecycle,
			$wpdb,
			$checkpoint
		);
	}

	private function source(): int {
		return $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create(
				array(
					'post_title'   => 'Source',
					'post_content' => '<!-- wp:paragraph --><p>Content</p><!-- /wp:paragraph -->',
					'post_excerpt' => 'Excerpt',
				)
			)
		);
	}

	private function language( int $post_id ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
		);

		return is_string( $value ) ? $value : null;
	}
}
