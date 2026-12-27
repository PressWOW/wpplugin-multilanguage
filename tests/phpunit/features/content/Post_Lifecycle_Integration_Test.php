<?php
/**
 * Post language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Language_Change_Result;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Map;

/**
 * Verifies direct language writes, language changes, and deletion behavior.
 */
final class Post_Lifecycle_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Content_Mode_Registry $types;

	private Post_Translation_Repository $repository;

	private Post_Translations $translations;

	private Post_Language_Lifecycle $lifecycle;

	private Pending_Remapping_Migrator $pending;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Schema::VERSION_OPTION );
		\PressWOW\MultiLanguage\Jobs\Job_Store::clear_locks( Test_Service_Factory::database() );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );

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
		$settings                         = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']      = array( 'post' => 'linked' );
		$settings['taxonomy_modes']       = array( 'category' => 'linked' );
		$settings['internal_gutenberg_post_types'] = array();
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
		$this->pending      = new Pending_Remapping_Migrator( $wpdb );
		$this->lifecycle->register_hooks();
		$this->translations->register_hooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_action( 'wp_after_insert_post', array( $this->lifecycle, 'assign_after_insert' ), 10 );
		remove_action( 'deleted_post', array( $this->translations, 'delete_post' ), 10 );
		parent::tear_down();
	}

	public function test_scoped_insert_and_update_persist_the_requested_direct_language(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int|WP_Error => wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'draft',
					'post_title'  => 'English',
				),
				true
			)
		);
		self::assertIsInt( $post_id );
		self::assertSame( 'en', $this->language( $post_id ) );
		self::assertSame( '', get_post( $post_id )->post_content_filtered );
		$wpdb->update(
			$wpdb->posts,
			array( 'post_content_filtered' => 'preserved-filtered-content' ),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );

		$result = $this->lifecycle->with_language(
			'fr',
			static fn(): int|WP_Error => wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => 'Français',
				),
				true
			)
		);
		self::assertSame( $post_id, $result );
		self::assertSame( 'fr', $this->language( $post_id ) );
		self::assertSame( 'preserved-filtered-content', get_post( $post_id )->post_content_filtered );

		$ordinary = self::factory()->post->create();
		self::assertSame( 'de', $this->language( $ordinary ) );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
	}

	public function test_scoped_language_is_visible_to_save_hooks_without_leaking_to_nested_saves(): void {
		$observed = array();
		$nested   = 0;
		$nesting  = false;
		$lower    = function ( array $data ) use ( &$observed, &$nested, &$nesting ): array {
			if ( 'Scoped outer' !== $data['post_title'] || $nesting ) {
				return $data;
			}
			$observed['lower_field'] = $data['post_content_filtered'];
			$nesting                 = true;
			$nested                  = $this->lifecycle->with_language(
				'fr',
				static fn(): int => self::factory()->post->create(
					array(
						'post_title'            => 'Nested explicit',
						'post_content_filtered' => 'nested-original',
					)
				)
			);
			$nesting = false;

			return $data;
		};
		$latest   = function ( array $data ) use ( &$observed ): array {
			if ( 'Scoped outer' === $data['post_title'] ) {
				$observed['latest_field'] = $data['post_content_filtered'];
			}

			return $data;
		};
		$save     = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( 'Scoped outer' === $post->post_title ) {
				$observed['save']       = $this->language( $post_id );
				$observed['save_field'] = $post->post_content_filtered;
			}
		};
		$after    = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( 'Scoped outer' === $post->post_title ) {
				$observed['after'] = $this->language( $post_id );
			}
		};
		add_filter( 'wp_insert_post_data', $lower, 20, 1 );
		add_filter( 'wp_insert_post_data', $latest, PHP_INT_MAX, 1 );
		add_action( 'save_post', $save, 20, 2 );
		add_action( 'wp_after_insert_post', $after, 20, 2 );

		try {
			$outer = $this->lifecycle->with_language(
				'en',
				static fn(): int => self::factory()->post->create(
					array(
						'post_title'            => 'Scoped outer',
						'post_content_filtered' => 'outer-original',
					)
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $lower, 20 );
			remove_filter( 'wp_insert_post_data', $latest, PHP_INT_MAX );
			remove_action( 'save_post', $save, 20 );
			remove_action( 'wp_after_insert_post', $after, 20 );
		}

		self::assertSame( 'en', $observed['save'] ?? null );
		self::assertSame( 'en', $observed['after'] ?? null );
		self::assertSame( 'outer-original', $observed['lower_field'] ?? null );
		self::assertSame( 'outer-original', $observed['latest_field'] ?? null );
		self::assertSame( 'outer-original', $observed['save_field'] ?? null );
		self::assertSame( 'en', $this->language( $outer ) );
		self::assertSame( 'fr', $this->language( $nested ) );
		self::assertSame( 'outer-original', get_post( $outer )->post_content_filtered );
		self::assertSame( 'nested-original', get_post( $nested )->post_content_filtered );
	}

	public function test_failed_post_data_frame_does_not_poison_the_next_nested_scoped_save(): void {
		$fail = static function ( array $data ): array {
			if ( 'Fail before transition' === $data['post_title'] ) {
				throw new RuntimeException( 'synthetic failure after the completed data frame' );
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $fail, PHP_INT_MAX, 1 );
		try {
			wp_insert_post( array( 'post_title' => 'Fail before transition' ) );
			self::fail( 'The synthetic post-data failure should interrupt the insert.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'synthetic failure after the completed data frame', $error->getMessage() );
		} finally {
			remove_filter( 'wp_insert_post_data', $fail, PHP_INT_MAX );
		}

		$observed = array();
		$nesting  = false;
		$lower    = function ( array $data ) use ( &$nesting ): array {
			if ( 'Outer after failure' !== $data['post_title'] || $nesting ) {
				return $data;
			}
			$nesting = true;
			$this->lifecycle->with_language(
				'fr',
				static fn(): int => self::factory()->post->create(
					array( 'post_title' => 'Nested after failure' )
				)
			);
			$nesting = false;

			return $data;
		};
		$save     = function ( int $post_id, WP_Post $post ) use ( &$observed ): void {
			if ( in_array( $post->post_title, array( 'Outer after failure', 'Nested after failure' ), true ) ) {
				$observed[ $post->post_title ] = $this->language( $post_id );
			}
		};
		add_filter( 'wp_insert_post_data', $lower, 20, 1 );
		add_action( 'save_post', $save, 20, 2 );
		try {
			$this->lifecycle->with_language(
				'en',
				static fn(): int => self::factory()->post->create(
					array( 'post_title' => 'Outer after failure' )
				)
			);
		} finally {
			remove_filter( 'wp_insert_post_data', $lower, 20 );
			remove_action( 'save_post', $save, 20 );
		}

		self::assertSame( 'fr', $observed['Nested after failure'] ?? null );
		self::assertSame( 'en', $observed['Outer after failure'] ?? null );
	}

	public function test_revisions_and_autosaves_inherit_language_but_never_membership(): void {
		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );

		$revision_id = wp_save_post_revision( $post_id );
		self::assertIsInt( $revision_id );
		$autosave_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $post_id,
				'post_name'   => $post_id . '-autosave-v1',
			)
		);

		foreach ( array( $revision_id, $autosave_id ) as $derived_id ) {
			self::assertSame( 'en', $this->language( $derived_id ) );
			self::assertNull( $this->repository->find_by_object( $derived_id ) );
		}
	}

	public function test_language_changer_checks_capability_and_invokes_remapping_seams(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$calls   = array();
		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			$this->pending,
			static function ( int $id, string $old, string $new ) use ( &$calls ): void {
				$calls[] = array( 'terms', $id, $old, $new );
			},
			static function ( int $id, string $old, string $new ) use ( &$calls ): void {
				$calls[] = array( 'comments', $id, $old, $new );
			}
		);

		$result = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $result );
		self::assertInstanceOf( Translation_Map::class, $result->map() );
		self::assertFalse( $result->remapping_complete() );
		self::assertSame( 'fr', $this->language( $post_id ) );
		self::assertSame( array(), $calls );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		self::assertSame(
			array(
				array( 'terms', $post_id, 'en', 'fr' ),
				array( 'comments', $post_id, 'en', 'fr' ),
			),
			$calls
		);

		wp_set_current_user( 0 );
		try {
			$changer->change( $post_id, 'de' );
			self::fail( 'The application command must reject a user without edit access.' );
		} catch ( Throwable $error ) {
			$denied = Post_Language_Change_Error_Mapper::map( $error );
		}
		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_forbidden', $denied->get_error_code() );
		self::assertSame( 'fr', $this->language( $post_id ) );
	}

	public function test_language_change_durably_remaps_page_attachment_and_featured_image_references(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array(
			'post'       => 'linked',
			'page'       => 'linked',
			'attachment' => 'linked',
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$page_parents = $this->linked_post_pair( 'page' );
		$images       = $this->linked_post_pair( 'attachment' );
		$page         = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_language( $page, 'en' );
		$this->translations->attach( $page, 'en' );
		wp_update_post(
			array(
				'ID'          => $page,
				'post_parent' => $page_parents['en'],
			)
		);
		update_post_meta( $page, '_thumbnail_id', $images['en'] );

		$attachment = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->set_language( $attachment, 'en' );
		$this->translations->attach( $attachment, 'en' );
		wp_update_post(
			array(
				'ID'          => $attachment,
				'post_parent' => $page_parents['en'],
			)
		);
		self::assertSame( $page_parents['en'], get_post( $page )->post_parent );
		self::assertSame( $page_parents['fr'], $this->translations->get_translation( $page_parents['en'], 'fr' ) );

		$page_changer       = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		$attachment_changer = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		$page_changer->change( $page, 'fr' );
		$attachment_changer->change( $attachment, 'fr' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );

		self::assertSame( $page_parents['fr'], get_post( $page )->post_parent );
		self::assertSame( $images['fr'], (int) get_post_meta( $page, '_thumbnail_id', true ) );
		self::assertSame( $page_parents['fr'], get_post( $attachment )->post_parent );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $page_changer )->has_pending( $page ) );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $attachment_changer )->has_pending( $attachment ) );
	}

	public function test_language_change_durably_clears_references_without_an_available_target(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array(
			'post'       => 'linked',
			'page'       => 'linked',
			'attachment' => 'linked',
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$image  = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$page   = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);
		foreach ( array( $parent, $image, $page ) as $post_id ) {
			$this->set_language( $post_id, 'en' );
			$this->translations->attach( $post_id, 'en' );
		}
		wp_update_post( array( 'ID' => $page, 'post_parent' => $parent ) );
		update_post_meta( $page, '_thumbnail_id', $image );

		$changer = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		$changer->change( $page, 'fr' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );

		self::assertSame( 0, get_post( $page )->post_parent );
		self::assertSame( '', get_post_meta( $page, '_thumbnail_id', true ) );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $page ) );
	}

	public function test_language_change_retains_ordinary_featured_image_when_attachments_are_not_linked(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array( 'page' => 'linked' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$image = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_language( $page, 'en' );
		$this->translations->attach( $page, 'en' );
		update_post_meta( $page, '_thumbnail_id', $image );

		$changer = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		$changer->change( $page, 'fr' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );

		self::assertSame( $image, (int) get_post_meta( $page, '_thumbnail_id', true ) );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $page ) );
	}

	public function test_failed_featured_image_clear_stays_pending_and_retries(): void {
		global $wpdb;

		$settings                    = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'] = array(
			'page'       => 'linked',
			'attachment' => 'linked',
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$image = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->set_language( $image, 'en' );
		$this->set_language( $page, 'en' );
		$this->translations->attach( $image, 'en' );
		$this->translations->attach( $page, 'en' );
		update_post_meta( $page, '_thumbnail_id', $image );
		$reject_delete = static fn( mixed $check, int $object_id, string $meta_key ): mixed =>
			$page === $object_id && '_thumbnail_id' === $meta_key ? false : $check;
		add_filter( 'delete_post_metadata', $reject_delete, 10, 3 );

		$changer = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		$changer->change( $page, 'fr' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			self::assertSame( $image, (int) get_post_meta( $page, '_thumbnail_id', true ) );
			self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $page ) );
			remove_filter( 'delete_post_metadata', $reject_delete, 10 );
			$retried = Explicit_Dependency_Test_Factory::remapping_runner( $changer )->retry( $page );
			self::assertTrue( $retried->remapping_complete() );
			self::assertSame( '', get_post_meta( $page, '_thumbnail_id', true ) );
		} finally {
			remove_filter( 'delete_post_metadata', $reject_delete, 10 );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_language_change_uses_locked_old_language_and_retries_failed_remapping_truthfully(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$armed    = false;
		$advanced = false;
		$table    = $wpdb->prefix . 'pwmlang_post_translations';
		$repo     = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( &$armed, &$advanced, $wpdb, $table, $post_id ): void {
				if ( ! $armed || $advanced || 'group_locked' !== $checkpoint ) {
					return;
				}
				$advanced = true;
				$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
				$wpdb->update( $table, array( 'language' => 'de' ), array( 'post_id' => $post_id ) );
				clean_post_cache( $post_id );
			}
		);
		$service  = Translation_Service_Test_Factory::posts(
			$repo,
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$service->attach( $post_id, 'en' );
		$armed    = true;
		$calls    = array();
		$attempts = 0;
		$changer  = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$service,
			$this->pending,
			static function ( int $id, string $old, string $new ) use ( &$calls, &$attempts ): void {
				$calls[] = array( $id, $old, $new );
				++$attempts;
				if ( 1 === $attempts ) {
					throw new RuntimeException( 'synthetic remapping interruption' );
				}
			}
		);

		$changed = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $changed );
		self::assertSame( 'de', $changed->old_language() );
		self::assertSame( 'fr', $changed->new_language() );
		self::assertFalse( $changed->remapping_complete() );
		self::assertSame( 'fr', $this->language( $post_id ) );
		self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		self::assertSame( array(), $calls );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
			$retried = Explicit_Dependency_Test_Factory::remapping_runner( $changer )->retry( $post_id );
			self::assertInstanceOf( Post_Language_Change_Result::class, $retried );
			self::assertTrue( $retried->remapping_complete() );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
			self::assertSame(
				array(
					array( $post_id, 'de', 'fr' ),
					array( $post_id, 'de', 'fr' ),
				),
				$calls
			);
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_remapping_runs_only_after_confirmed_outer_commit_and_is_discarded_on_rollback(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$remaps  = 0;
		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			$this->pending,
			static function () use ( &$remaps ): void {
				++$remaps;
			}
		);

		$wpdb->query( 'START TRANSACTION' );
		$rolled_back = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $rolled_back );
		self::assertFalse( $rolled_back->remapping_complete() );
		self::assertSame( 0, $remaps );
		self::assertSame( 'fr', $this->language( $post_id ), 'The owner may see its uncommitted language.' );
		self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		$wpdb->query( 'ROLLBACK' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		wp_cache_delete( $post_id, 'post_meta' );
		self::assertSame( 0, $remaps );
		self::assertSame( 'en', $this->language( $post_id ) );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );

		$wpdb->query( 'START TRANSACTION' );
		$committed = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $committed );
		self::assertFalse( $committed->remapping_complete() );
		self::assertSame( 0, $remaps );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( 1, $remaps );
		self::assertSame( 'fr', $this->language( $post_id ) );
		self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_throwing_language_observers_never_misreport_immediate_or_deferred_durability(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		$throw = static function (): void {
			throw new RuntimeException( 'synthetic lifecycle observer failure' );
		};
		$changer = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
		add_action( 'pwmlang_language_changed', $throw, 10, 4 );

		try {
			$immediate = $changer->change( $post_id, 'fr' );
			self::assertInstanceOf( Post_Language_Change_Result::class, $immediate );
			self::assertTrue( $immediate->remapping_complete() );
			self::assertSame( 'fr', $this->language( $post_id ) );

			$wpdb->query( 'START TRANSACTION' );
			$deferred = $changer->change( $post_id, 'de' );
			self::assertInstanceOf( Post_Language_Change_Result::class, $deferred );
			$later = false;
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
				$wpdb,
				'after-throwing-language-listener',
				static function () use ( &$later ): void {
					$later = true;
				}
			);
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertTrue( $later );
			self::assertSame( 'de', $this->language( $post_id ) );
		} finally {
			remove_action( 'pwmlang_language_changed', $throw, 10 );
			if ( ( new \PressWOW\MultiLanguage\Database\Transaction( $wpdb ) )->is_active() ) {
				$wpdb->query( 'ROLLBACK' );
				\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_same_target_change_resumes_the_existing_operation_without_replacing_it(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$attempts = 0;
		$changer  = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			$this->pending,
			static function () use ( &$attempts ): void {
				++$attempts;
				if ( 1 === $attempts ) {
					throw new RuntimeException( 'synthetic first remapping interruption' );
				}
			}
		);

		$first = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $first );
		self::assertFalse( $first->remapping_complete() );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		wp_cache_delete( $post_id, 'post_meta' );
		$first_state = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
		self::assertIsArray( $first_state );

		try {
			$resumed = $changer->change( $post_id, 'fr' );
			self::assertInstanceOf( Post_Language_Change_Result::class, $resumed );
			self::assertTrue( $resumed->remapping_complete() );
			self::assertSame( 'fr', $resumed->new_language() );
			self::assertSame( 2, $attempts );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_pending_state_persistence_failure_rolls_back_language_and_membership_atomically(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			new Pending_Remapping_Migrator(
				$wpdb,
				static function (): void {
					throw new RuntimeException( 'synthetic pending-state persistence failure' );
				}
			),
			static function (): void {},
			null,
			$wpdb
		);

		try {
			try {
				$changer->change( $post_id, 'fr' );
				self::fail( 'Pending-state persistence failure must abort the language change.' );
			} catch ( Throwable $error ) {
				$result = Post_Language_Change_Error_Mapper::map( $error );
			}
			self::assertWPError( $result );
			self::assertSame( 'pwmlang_language_change_failed', $result->get_error_code() );
			self::assertSame( 'en', $this->language( $post_id ) );
			self::assertSame( 'en', $this->repository->find_by_object( $post_id )['language'] ?? null );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_concurrent_changers_never_replace_an_unresolved_different_intent(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );
		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$user_id = get_current_user_id();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

		$ready_file    = tempnam( sys_get_temp_dir(), 'pwmlang-changer-ready-' );
		$first_result  = tempnam( sys_get_temp_dir(), 'pwmlang-changer-first-' );
		$second_result = tempnam( sys_get_temp_dir(), 'pwmlang-changer-second-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $first_result );
		self::assertIsString( $second_result );
		unlink( $ready_file );
		unlink( $first_result );
		unlink( $second_result );

		$first  = null;
		$second = null;
		try {
			$first = $this->start_changer_worker(
				$post_id,
				$user_id,
				'fr',
				true,
				$ready_file,
				$first_result
			);
			$this->wait_for_worker_file( $ready_file, $first );
			$second = $this->start_changer_worker(
				$post_id,
				$user_id,
				'de',
				false,
				$ready_file,
				$second_result
			);
			$this->wait_for_worker_file( $first_result, $first );
			$this->wait_for_worker_file( $second_result, $second );
			$first_outcome  = json_decode( (string) file_get_contents( $first_result ), true, 512, JSON_THROW_ON_ERROR );
			$second_outcome = json_decode( (string) file_get_contents( $second_result ), true, 512, JSON_THROW_ON_ERROR );

			self::assertArrayNotHasKey( 'exception', $first_outcome, wp_json_encode( $first_outcome ) );
			self::assertSame( 'fr', $first_outcome['new_language'] ?? null, wp_json_encode( $first_outcome ) );
			self::assertFalse( $first_outcome['remapping_complete'] ?? true, wp_json_encode( $first_outcome ) );
			self::assertArrayNotHasKey( 'exception', $second_outcome, wp_json_encode( $second_outcome ) );
			self::assertSame( 'pwmlang_language_conflict', $second_outcome['error_code'] ?? null, wp_json_encode( $second_outcome ) );
			self::assertSame( 409, $second_outcome['status'] ?? null, wp_json_encode( $second_outcome ) );
			wp_cache_delete( $post_id, 'post_meta' );
			$pending = get_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, true );
			self::assertIsArray( $pending );
			self::assertSame( 'fr', $pending['new_language'] ?? null );
			self::assertSame( 'fr', $this->language( $post_id ) );
			self::assertSame( 'fr', $this->repository->find_by_object( $post_id )['language'] ?? null );
		} finally {
			foreach ( array( $first, $second ) as $process ) {
				if ( is_resource( $process ) ) {
					proc_terminate( $process );
					proc_close( $process );
				}
			}
			foreach ( array( $ready_file, $first_result, $second_result ) as $file ) {
				if ( is_string( $file ) && file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_concurrent_resume_workers_execute_one_pending_operation_under_a_post_lease(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$pending = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			$this->pending,
			static function (): void {
				throw new RuntimeException( 'leave operation pending for concurrent resume' );
			}
		);
		$created = $pending->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $created );
		self::assertFalse( $created->remapping_complete() );
		$user_id = get_current_user_id();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

		$ready_file    = tempnam( sys_get_temp_dir(), 'pwmlang-resume-ready-' );
		$call_file     = tempnam( sys_get_temp_dir(), 'pwmlang-resume-calls-' );
		$first_result  = tempnam( sys_get_temp_dir(), 'pwmlang-resume-first-' );
		$second_result = tempnam( sys_get_temp_dir(), 'pwmlang-resume-second-' );
		foreach ( array( $ready_file, $call_file, $first_result, $second_result ) as $file ) {
			self::assertIsString( $file );
			unlink( $file );
		}

		$first  = null;
		$second = null;
		try {
			$first = $this->start_resume_worker(
				$post_id,
				$user_id,
				true,
				$ready_file,
				$first_result,
				$call_file
			);
			$this->wait_for_worker_file( $ready_file, $first );
			$second = $this->start_resume_worker(
				$post_id,
				$user_id,
				false,
				$ready_file,
				$second_result,
				$call_file
			);
			$this->wait_for_worker_file( $first_result, $first );
			$this->wait_for_worker_file( $second_result, $second );
			$first_outcome  = json_decode( (string) file_get_contents( $first_result ), true, 512, JSON_THROW_ON_ERROR );
			$second_outcome = json_decode( (string) file_get_contents( $second_result ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'exception', $first_outcome, wp_json_encode( $first_outcome ) );
			self::assertArrayNotHasKey( 'exception', $second_outcome, wp_json_encode( $second_outcome ) );
			$calls = file_exists( $call_file )
				? array_values( array_filter( file( $call_file, FILE_IGNORE_NEW_LINES ) ?: array() ) )
				: array();
			self::assertCount( 1, $calls, 'Only the lease owner may execute the pending remapper.' );
			wp_cache_delete( $post_id, 'post_meta' );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $pending )->has_pending( $post_id ) );
			self::assertSame( 'fr', $this->language( $post_id ) );
			self::assertSame( 'fr', $this->repository->find_by_object( $post_id )['language'] ?? null );
		} finally {
			foreach ( array( $first, $second ) as $process ) {
				if ( is_resource( $process ) ) {
					proc_terminate( $process );
					proc_close( $process );
				}
			}
			foreach ( array( $ready_file, $call_file, $first_result, $second_result ) as $file ) {
				if ( is_string( $file ) && file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_durable_pending_intent_repairs_a_nontransactional_partial_language_change(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$armed   = false;
		$failed  = false;
		$repo    = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( &$armed, &$failed ): void {
				if ( $armed && ! $failed && 'membership_language_updated' === $checkpoint ) {
					$failed = true;
					throw new RuntimeException( 'synthetic crash after membership update' );
				}
			},
			static fn(): bool => false
		);
		$service = Translation_Service_Test_Factory::posts(
			$repo,
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$service->attach( $post_id, 'en' );
		$armed        = true;
		$remap_calls  = 0;
		$changer      = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$service,
			$this->pending,
			static function () use ( &$remap_calls ): void {
				++$remap_calls;
			}
		);

		try {
			$changer->change( $post_id, 'fr' );
			self::fail( 'The uncertain transaction must not report a completed change.' );
		} catch ( Throwable $error ) {
			$interrupted = Post_Language_Change_Error_Mapper::map( $error );
		}
		self::assertWPError( $interrupted );
		self::assertSame( 'en', $this->language( $post_id ) );
		self::assertSame( 'fr', $repo->find_by_object( $post_id )['language'] ?? null );
		self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		self::assertSame( 0, $remap_calls );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$repaired = Explicit_Dependency_Test_Factory::remapping_runner( $changer )->retry( $post_id );
			self::assertInstanceOf( Post_Language_Change_Result::class, $repaired );
			self::assertTrue( $repaired->remapping_complete() );
			self::assertSame( 'fr', $this->language( $post_id ) );
			self::assertSame( 'fr', $repo->find_by_object( $post_id )['language'] ?? null );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
			self::assertSame( 1, $remap_calls );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_retry_repairs_an_ungrouped_partial_language_change_before_remapping(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$armed   = true;
		$failed  = false;
		$repo    = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( &$armed, &$failed ): void {
				if ( $armed && ! $failed && 'membership_language_updated' === $checkpoint ) {
					$failed = true;
					throw new RuntimeException( 'synthetic ungrouped crash before direct update' );
				}
			},
			static fn(): bool => false
		);
		$service = Translation_Service_Test_Factory::posts(
			$repo,
			$this->languages->catalog,
			$this->languages->availability,
			new Cache_Versions(),
			$wpdb
		);
		$calls   = 0;
		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$service,
			$this->pending,
			static function () use ( &$calls ): void {
				++$calls;
			}
		);

		try {
			$changer->change( $post_id, 'fr' );
			self::fail( 'The uncertain transaction must not report a completed change.' );
		} catch ( Throwable $error ) {
			$interrupted = Post_Language_Change_Error_Mapper::map( $error );
		}
		self::assertWPError( $interrupted );
		self::assertSame( 'en', $this->language( $post_id ) );
		self::assertNull( $repo->find_by_object( $post_id ) );
		self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$retried = Explicit_Dependency_Test_Factory::remapping_runner( $changer )->retry( $post_id );
			self::assertInstanceOf( Post_Language_Change_Result::class, $retried );
			self::assertTrue( $retried->remapping_complete() );
			self::assertSame( 'fr', $this->language( $post_id ) );
			self::assertNull( $repo->find_by_object( $post_id ) );
			self::assertSame( 1, $calls );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_failed_pending_completion_delete_remains_retryable(): void {
		global $wpdb;

		$post_id = $this->lifecycle->with_language(
			'en',
			static fn(): int => self::factory()->post->create()
		);
		$this->translations->attach( $post_id, 'en' );
		$changer = Explicit_Dependency_Test_Factory::post_changer(
			$this->types,
			$this->translations,
			new Pending_Remapping_Migrator(
				$wpdb,
				null,
				static fn(): bool => false
			),
			static function (): void {},
			null,
			$wpdb
		);

		$changed = $changer->change( $post_id, 'fr' );
		self::assertInstanceOf( Post_Language_Change_Result::class, $changed );
		self::assertFalse( $changed->remapping_complete() );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			self::assertTrue( Explicit_Dependency_Test_Factory::remapping_runner( $changer )->has_pending( $post_id ) );
			$retrier = Explicit_Dependency_Test_Factory::post_changer( $this->types, $this->translations, $this->pending );
			$retried = Explicit_Dependency_Test_Factory::remapping_runner( $retrier )->retry( $post_id );
			self::assertInstanceOf( Post_Language_Change_Result::class, $retried );
			self::assertTrue( $retried->remapping_complete() );
			self::assertFalse( Explicit_Dependency_Test_Factory::remapping_runner( $retrier )->has_pending( $post_id ) );
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_permanent_deletion_removes_only_deleted_membership_and_never_sibling_content(): void {
		$de = $this->lifecycle->with_language( 'de', static fn(): int => self::factory()->post->create() );
		$en = $this->lifecycle->with_language( 'en', static fn(): int => self::factory()->post->create() );
		$this->translations->attach( $de, 'de' );
		$this->translations->attach( $en, 'en', $de );

		self::assertNotNull( wp_delete_post( $en, true ) );
		self::assertNull( get_post( $en ) );
		self::assertNotNull( get_post( $de ) );
		self::assertNull( $this->repository->find_by_object( $en ) );
		self::assertNotNull( $this->repository->find_by_object( $de ) );
		self::assertSame( array( 'de' => $de ), $this->translations->get_map( $de )->translations() );
	}

	private function language( int $post_id ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id )
		);

		return is_string( $value ) ? $value : null;
	}

	/** @return array{en:int,fr:int} */
	private function linked_post_pair( string $post_type ): array {
		$english = self::factory()->post->create( array( 'post_type' => $post_type ) );
		$french  = self::factory()->post->create( array( 'post_type' => $post_type ) );
		$this->set_language( $english, 'en' );
		$this->set_language( $french, 'fr' );
		$this->translations->attach( $english, 'en' );
		$this->translations->attach( $french, 'fr', $english );

		return array(
			'en' => $english,
			'fr' => $french,
		);
	}

	private function set_language( int $post_id, string $language ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * @return resource
	 */
	private function start_changer_worker(
		int $post_id,
		int $user_id,
		string $language,
		bool $hold,
		string $ready_file,
		string $result_file
	) {
		global $wpdb;

		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-post-language-changer-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			(string) $user_id,
			(string) $post_id,
			$language,
			$hold ? '1' : '0',
			$ready_file,
			$result_file,
		);
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );

		return $process;
	}

	/**
	 * @param resource $process Worker process.
	 */
	private function wait_for_worker_file( string $file, $process ): void {
		$deadline = microtime( true ) + 10.0;
		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				break;
			}
			usleep( 20000 );
		}

		self::assertFileExists( $file, 'The concurrent changer worker did not produce its expected handshake.' );
	}

	/**
	 * @return resource
	 */
	private function start_resume_worker(
		int $post_id,
		int $user_id,
		bool $hold,
		string $ready_file,
		string $result_file,
		string $call_file
	) {
		global $wpdb;

		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-post-language-changer-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			(string) $user_id,
			(string) $post_id,
			'fr',
			$hold ? '1' : '0',
			$ready_file,
			$result_file,
			'retry',
			$call_file,
		);
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );

		return $process;
	}
}
