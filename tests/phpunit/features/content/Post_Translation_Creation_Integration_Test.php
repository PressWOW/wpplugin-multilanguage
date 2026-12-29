<?php
/**
 * Post translation creation integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Post_Translation_Creation_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private const ABSENT_LINKED_META = 'pwmlang_test_absent_linked_value';
	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $types;
	private Post_Translation_Repository $repository;
	private Post_Translations $translations;
	private Post_Language_Lifecycle $lifecycle;
	private Sync_Engine $sync;
	/** @var array<int, int> */
	private array $cleanup_ids = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		Job_Store::clear_locks( $wpdb );
		add_post_type_support( 'post', 'page-attributes' );
		$post_sync = array(
			'copy' => array( 'menu_order', 'status' ),
			'link' => array( 'ping_status', 'status' ),
		);
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de', array( 'post' => Content_Mode::LINKED ), array(), array( 'post' => array( 'post' => $post_sync ) ) );
		$this->languages    = Test_Service_Factory::languages();
		$this->types        = Test_Service_Factory::modes();
		$this->repository   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$this->translations = Translation_Service_Test_Factory::posts( $this->repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$this->lifecycle    = new Post_Language_Lifecycle( $this->types, $this->languages->catalog, $this->languages->availability, $wpdb, new Language_Mutation_Barrier( $wpdb ) );
		$this->sync         = Explicit_Dependency_Test_Factory::sync_engine( new Sync_Plan( Explicit_Dependency_Test_Factory::fields(), Explicit_Dependency_Test_Factory::settings() ), $this->repository, Explicit_Dependency_Test_Factory::terms( $wpdb ), $this->languages->catalog, $this->languages->availability, new Group_Lock( $wpdb ), $wpdb );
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
		$source         = $this->create_post( 'en', 'Rock & Roll', '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->', '“Exact”', 'publish', 17, 'closed' );
		$default_member = $this->create_post( 'de', 'Deutsch', 'Deutsch', '', 'publish', 0, 'closed' );
		$this->translations->attach( $default_member, 'de' );
		$this->translations->attach( $source, 'en', $default_member );
		$promoted = array();
		$this->in_autocommit(
			array( $source, $default_member ),
			function () use ( $source, $default_member, &$promoted ): void {
				$watcher                 = static function ( string $new_status, string $old_status, WP_Post $post ) use ( &$promoted ): void {
					if ( 'Rock & Roll' === $post->post_title && 'publish' === $new_status && 'publish' !== $old_status ) {
						$promoted[] = $post->ID;
					}
				};
				list( $target, $events ) = $this->with_filter( 'transition_post_status', $watcher, fn(): array => $this->create_and_record( $source, 'fr' ), 20, 3 );
				self::assertIsInt( $target );
				$this->cleanup_ids[] = $target;
				$copied              = get_post( $target );
				self::assertInstanceOf( WP_Post::class, $copied );
				self::assertSame( array(), $promoted, 'A new translation must never pass through a copied published status.' );
				self::assertSame( array( 'draft', 'Rock & Roll', '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->', '“Exact”', 17, 'closed', 'fr' ), array( $copied->post_status, $copied->post_title, $copied->post_content, $copied->post_excerpt, $copied->menu_order, $copied->ping_status, $this->post_language( $target ) ) );
				self::assertSame(
					array(
						'de' => $default_member,
						'en' => $source,
						'fr' => $target,
					),
					$this->translations->get_map( $source )->translations()
				);
				self::assertSame( array( 1, array( 'post', $source, $target, 'fr', '' ) ), array( count( $events ), $events[0]['args'] ) );
			}
		);
	}

	public function test_creation_without_default_member_initializes_linked_fields_from_oldest_member_with_save_hooks_active(): void {
		$source = $this->create_post( 'en', 'Oldest linked source', ping_status: 'closed' );
		$field  = array(
			'key'      => 'absent_linked_value',
			'label'    => 'Absent linked value',
			'storage'  => 'post_meta',
			'meta_key' => self::ABSENT_LINKED_META,
			'copy'     => true,
			'link'     => true,
		);
		$target = $this->with_filter( 'pwmlang_post_fields', static fn( array $fields, string $post_type ): array => 'post' === $post_type ? array_merge( $fields, array( 'absent_linked_value' => $field ) ) : $fields, fn(): int|WP_Error => $this->with_filter( 'save_post', array( $this->sync, 'post_saved' ), fn(): int|WP_Error => $this->creator()->create( $source, 'fr' ), 30, 3 ), 10, 2 );
		self::assertIsInt( $target );
		self::assertSame( 'closed', get_post( $source )->ping_status, 'Translation creation must not overwrite the oldest member before initialization.' );
		self::assertSame( array( false, 'closed' ), array( metadata_exists( 'post', $source, self::ABSENT_LINKED_META ), get_post( $target )->ping_status ) );
	}

	public function test_existing_target_is_returned_without_duplicate_or_event(): void {
		$source = $this->create_post( 'en' );
		$first  = $this->creator()->create( $source, 'fr' );
		self::assertIsInt( $first );
		$count                   = wp_count_posts( 'post' )->draft;
		list( $second, $events ) = $this->create_and_record( $source, 'fr' );
		self::assertSame( array( $first, $count, array() ), array( $second, wp_count_posts( 'post' )->draft, $events ) );
	}

	/**
	 * @dataProvider empty_content_filter_cases
	 */
	public function test_empty_content_filter_controls_empty_draft_creation_and_insert_faults( bool $inject_fault ): void {
		global $wpdb;
		if ( ! $inject_fault ) {
			$draft_args = array(
				'post_type'   => 'post',
				'post_status' => 'draft',
			);
			$source     = $this->with_filter( 'wp_insert_post_empty_content', static fn(): bool => false, fn(): int|WP_Error => $this->lifecycle->with_language( 'en', static fn(): int|WP_Error => wp_insert_post( $draft_args, true ) ) );
			self::assertIsInt( $source );
			$target = $this->creator()->create( $source, 'fr' );
			self::assertIsInt( $target );
			self::assertSame( array( 'draft', '', '', 'fr' ), array( get_post_status( $target ), get_post( $target )->post_title, get_post( $target )->post_content, $this->post_language( $target ) ) );
			return;
		}
		$source     = $this->create_post( 'en', '[PWMLANG E2E FAULT] post' );
		$post_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$result     = $this->with_filter( 'wp_insert_post_empty_content', static fn( bool $maybe_empty, array $postarr ): bool => str_starts_with( (string) ( $postarr['post_title'] ?? '' ), '[PWMLANG E2E FAULT]' ) ? true : $maybe_empty, fn(): int|WP_Error => $this->creator()->create( $source, 'fr' ), PHP_INT_MAX, 2 );
		self::assertWPError( $result );
		self::assertSame( array( 'pwmlang_translation_creation_failed', $post_count, array( 'en' => $source ), null, array( $source ) ), array( $result->get_error_code(), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ), $this->translations->get_map( $source )->translations(), $this->translations->get_translation( $source, 'fr' ), array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->prefix}pwmlang_post_translations ORDER BY post_id" ) ) ) );
	}

	/** @return array<string, array{bool}> */
	public function empty_content_filter_cases(): array {
		return array(
			'untitled empty source preserved'   => array( false ),
			'final insert fault leaves no rows' => array( true ),
		);
	}

	/**
	 * @dataProvider autocommit_event_cases
	 */
	public function test_created_event_durability_and_observer_containment_in_autocommit( string $scenario ): void {
		global $wpdb;
		$source = $this->create_post( 'en' );
		$this->in_autocommit(
			array( $source ),
			function () use ( $wpdb, $source, $scenario ): void {
				if ( 'throwing_observer' === $scenario ) {
					$target = $this->with_filter( 'pwmlang_translation_created', static fn(): never => throw new RuntimeException( 'synthetic created observer failure' ), fn(): int|WP_Error => $this->creator()->create( $source, 'fr' ), 10, 4 );
					self::assertIsInt( $target );
					$this->cleanup_ids[] = $target;
					self::assertInstanceOf( WP_Post::class, get_post( $target ) );
					self::assertSame( $target, $this->translations->get_translation( $source, 'fr' ) );
					return;
				}
				$wpdb->query( 'START TRANSACTION' );
				list( $target, $events ) = $this->create_and_record( $source, 'fr' );
				self::assertIsInt( $target );
				self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
				$wpdb->query( 'ROLLBACK' );
				After_Commit_Publications::discard_deferred( $wpdb );
				self::assertSame( array(), $events );
			}
		);
	}

	/** @return array<string, array{string}> */
	public function autocommit_event_cases(): array {
		return array(
			'throwing observer cannot undo durable target' => array( 'throwing_observer' ),
			'deferred event discarded on outer rollback'   => array( 'outer_rollback' ),
		);
	}

	/**
	 * @dataProvider capability_denial_cases
	 */
	public function test_creation_enforces_source_edit_and_target_create_capabilities( string $scenario, string $expected_code ): void {
		if ( 'mapped_create' === $scenario ) {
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
			$this->types->set_post_mode( 'pwml_item', Content_Mode::LINKED );
			$source = $this->create_post( 'en', 'Restricted source', post_type: 'pwml_item' );
			$user   = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			self::assertInstanceOf( WP_User::class, $user );
			$user->add_cap( 'edit_pwml_item' );
			wp_set_current_user( $user->ID );
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Custom capability registered above on pwml_item.
			self::assertSame( array( true, false ), array( current_user_can( 'edit_post', $source ), current_user_can( 'create_pwml_items' ) ) );
		} else {
			$source = $this->create_post( 'en' );
			wp_set_current_user( 'logged_out' === $scenario ? 0 : self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		}
		$result = $this->creator()->create( $source, 'fr' );
		self::assertWPError( $result );
		self::assertSame( array( $expected_code, null ), array( $result->get_error_code(), $this->translations->get_translation( $source, 'fr' ) ) );
	}

	/** @return array<string, array{string, string}> */
	public function capability_denial_cases(): array {
		return array(
			'logged out'          => array( 'logged_out', 'pwmlang_cannot_edit_source' ),
			'subscriber'          => array( 'subscriber', 'pwmlang_cannot_edit_source' ),
			'mapped create_posts' => array( 'mapped_create', 'pwmlang_cannot_create_target' ),
		);
	}

	/**
	 * @dataProvider creation_failure_compensation_cases
	 */
	public function test_creation_failure_compensation_respects_promotion_state( bool $promote ): void {
		$source = $this->create_post( 'en' );
		$before = get_post( $source );
		self::assertInstanceOf( WP_Post::class, $before );
		$seen_target = 0;
		$result      = $this->creator(
			static function ( string $stage, int $target_id ) use ( &$seen_target, $promote ): void {
				if ( 'attached' !== $stage ) {
					return;
				}
				$seen_target = $target_id;
				if ( $promote && wp_update_post(
					array(
						'ID'          => $target_id,
						'post_status' => 'publish',
					),
					true
				) instanceof WP_Error ) {
					throw new RuntimeException( 'synthetic promotion failed' );
				}
				throw new RuntimeException( $promote ? 'synthetic post-promotion failure' : 'synthetic copy failure' );
			}
		)->create( $source, 'fr' );
		self::assertWPError( $result );
		self::assertGreaterThan( 0, $seen_target );
		if ( $promote ) {
			self::assertNotNull( $this->repository->find_by_object( $seen_target ) );
			self::assertSame( array( 'pwmlang_translation_creation_incomplete', 'publish', $seen_target, true ), array( $result->get_error_code(), get_post_status( $seen_target ), $result->get_error_data()['target_id'] ?? 0, $result->get_error_data()['recoverable'] ?? false ) );
		} else {
			self::assertSame( array( 'pwmlang_translation_creation_failed', null, null, $before->post_title, $before->post_content, array( 'en' => $source ) ), array( $result->get_error_code(), get_post( $seen_target ), $this->repository->find_by_object( $seen_target ), get_post( $source )->post_title, get_post( $source )->post_content, $this->translations->get_map( $source )->translations() ) );
		}
	}

	/** @return array<string, array{bool}> */
	public function creation_failure_compensation_cases(): array {
		return array(
			'unpromoted draft deleted' => array( false ),
			'promoted post preserved'  => array( true ),
		);
	}

	/** @return array{0: int|WP_Error|null, 1: array<int, array<string, mixed>>} */
	private function create_and_record( int $source, string $language ): array {
		$target = null;
		$events = $this->record_actions(
			array( 'pwmlang_translation_created' ),
			function () use ( $source, $language, &$target ): void {
				$target = $this->creator()->create( $source, $language );
			}
		);
		return array( $target, $events );
	}

	/** @param array<int, int> $initial_ids Post IDs to clean up after autocommit execution. */
	private function in_autocommit( array $initial_ids, callable $callback ): void {
		$this->cleanup_ids = $initial_ids;
		$this->without_test_transaction(
			$callback,
			function (): void {
				foreach ( $this->cleanup_ids as $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
		);
	}

	private function creator( ?callable $checkpoint = null ): Post_Translation_Creator {
		global $wpdb;
		return new Post_Translation_Creator( $this->types, $this->languages->catalog, $this->languages->availability, $this->translations, $this->sync, $this->lifecycle, $wpdb, $checkpoint );
	}

	private function create_post( string $language, string $title = 'Source', string $content = '<!-- wp:paragraph --><p>Content</p><!-- /wp:paragraph -->', string $excerpt = 'Excerpt', string $status = 'publish', int $menu_order = 0, string $ping_status = 'open', string $post_type = 'post' ): int {
		$args = array(
			'post_type'    => $post_type,
			'post_status'  => $status,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'menu_order'   => $menu_order,
			'ping_status'  => $ping_status,
		);
		return $this->lifecycle->with_language( $language, static fn(): int => self::factory()->post->create( $args ) );
	}

	private function post_language( int $post_id ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		return is_string( $value ) ? $value : null;
	}
}
