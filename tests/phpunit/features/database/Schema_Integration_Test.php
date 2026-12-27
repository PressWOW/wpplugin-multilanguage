<?php
/**
 * Database schema integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Group_Membership_Store;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Comment_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/**
 * Verifies schema installation against WordPress's real test database.
 */
final class Schema_Integration_Test extends WP_UnitTestCase {

	/**
	 * Install a clean schema for every test.
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( 'pwmlang_settings' );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
	}

	/**
	 * Discard callbacks belonging to the rolled-back PHPUnit transaction.
	 */
	public function tear_down(): void {
		global $wpdb;

		try {
			parent::tear_down();
		} finally {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		}
	}

	/**
	 * Core columns and query indexes match the reviewed schema.
	 */
	public function test_activation_installs_exact_core_extensions(): void {
		global $wpdb;

		$expected = array(
			$wpdb->posts    => array(
				'index'   => 'pwmlang_type_language_status_date',
				'columns' => array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ),
			),
			$wpdb->terms    => array(
				'index'   => 'pwmlang_language_slug',
				'columns' => array( 'language', 'slug' ),
			),
			$wpdb->comments => array(
				'index'   => 'pwmlang_language_approved_date',
				'columns' => array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ),
			),
		);

		foreach ( $expected as $table => $contract ) {
			$columns = $this->columns( $table );
			$indexes = $this->indexes( $table );

			self::assertArrayHasKey( 'language', $columns );
			self::assertSame( 'char(2)', strtolower( $columns['language']->Type ) );
			self::assertSame( 'YES', $columns['language']->Null );
			self::assertSame( 'ascii_bin', strtolower( $columns['language']->Collation ) );
			self::assertArrayHasKey( $contract['index'], $indexes );
			self::assertSame( $contract['columns'], $indexes[ $contract['index'] ] );
		}

		self::assertArrayHasKey( 'pwmlang_language', $this->indexes( $wpdb->posts ) );
	}

	/**
	 * Both normalized membership schemas contain their final constraints.
	 */
	public function test_activation_installs_exact_membership_tables(): void {
		global $wpdb;

		$tables = array(
			$wpdb->prefix . 'pwmlang_post_translations' => array(
				'object'  => 'post_id',
				'indexes' => array( 'PRIMARY', 'post_id', 'group_language', 'group_id', 'language_post' ),
			),
			$wpdb->prefix . 'pwmlang_term_translations' => array(
				'object'  => 'term_taxonomy_id',
				'indexes' => array( 'PRIMARY', 'term_taxonomy_id', 'group_language', 'group_id', 'taxonomy_language', 'term_id' ),
			),
		);

		foreach ( $tables as $table => $contract ) {
			$columns = $this->columns( $table );
			$indexes = $this->indexes( $table );

			self::assertSame( 'char(36)', strtolower( $columns['group_id']->Type ) );
			self::assertSame( 'NO', $columns['group_id']->Null );
			self::assertSame( 'ascii_bin', strtolower( $columns['group_id']->Collation ) );
			self::assertSame( 'char(2)', strtolower( $columns['language']->Type ) );
			self::assertSame( 'NO', $columns['language']->Null );
			self::assertSame( 'ascii_bin', strtolower( $columns['language']->Collation ) );
			self::assertSame( $contract['indexes'], array_keys( $indexes ) );
			self::assertSame( array( 'group_id', 'language' ), $indexes['group_language'] );
			self::assertSame( array( $contract['object'] ), $indexes[ $contract['object'] ] );

			$metadata = $this->index_metadata( $table );
			self::assertTrue( $metadata['PRIMARY']['unique'] );
			self::assertTrue( $metadata[ $contract['object'] ]['unique'] );
			self::assertTrue( $metadata['group_language']['unique'] );
			foreach ( array_diff( $contract['indexes'], array( 'PRIMARY', $contract['object'], 'group_language' ) ) as $index ) {
				self::assertFalse( $metadata[ $index ]['unique'] );
			}
		}

		$reference_table   = $wpdb->prefix . 'pwmlang_attachment_file_references';
		$reference_columns = $this->columns( $reference_table );
		$reference_indexes = $this->indexes( $reference_table );
		self::assertSame( array( 'attachment_id', 'path_hash', 'path' ), array_keys( $reference_columns ) );
		self::assertSame( 'char(64)', strtolower( $reference_columns['path_hash']->Type ) );
		self::assertSame( 'ascii_bin', strtolower( $reference_columns['path_hash']->Collation ) );
		self::assertSame( array( 'attachment_id', 'path_hash' ), $reference_indexes['PRIMARY'] );
		self::assertSame( array( 'path_hash' ), $reference_indexes['path_hash'] );
	}

	public function test_foundation_readers_preserve_sentinels_batches_and_taxonomy_boundaries(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$term    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$comment = self::factory()->comment->create_and_get( array( 'comment_post_ID' => $post_id ) );
		self::assertInstanceOf( WP_Term::class, $term );
		self::assertInstanceOf( WP_Comment::class, $comment );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $term->term_id ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'it' ), array( 'comment_ID' => $comment->comment_ID ) );

		$posts    = new Post_Language_Reader( $wpdb );
		$terms    = new Term_Language_Reader( $wpdb );
		$comments = new Comment_Language_Reader( $wpdb );
		self::assertSame( 'de', $posts->language( $post_id ) );
		self::assertSame(
			array(
				$post_id   => 'de',
				987654321 => '',
			),
			$posts->languages( array( 0, $post_id, $post_id, 987654321 ) )
		);
		self::assertSame( '', $posts->language( 0 ) );
		self::assertSame( 'fr', $terms->language( (int) $term->term_id ) );
		self::assertSame(
			array(
				(int) $term->term_id => 'fr',
				987654321           => '',
			),
			$terms->languages( array( $term->term_id, 987654321 ) )
		);
		self::assertSame( 'it', $comments->language( (int) $comment->comment_ID ) );
		self::assertSame(
			array(
				(int) $comment->comment_ID => 'it',
				987654321                 => '',
			),
			$comments->languages( array( $comment->comment_ID, 987654321 ) )
		);

		$identities = new Term_Identity_Reader( $wpdb );
		self::assertSame( (int) $term->term_taxonomy_id, $identities->taxonomy_id( (int) $term->term_id, 'category' ) );
		self::assertSame( 0, $identities->taxonomy_id( (int) $term->term_id, 'post_tag' ) );
		self::assertSame( (int) $term->term_id, $identities->term_id( (int) $term->term_taxonomy_id, 'category' ) );
		self::assertSame( 0, $identities->term_id( (int) $term->term_taxonomy_id, 'post_tag' ) );
	}

	public function test_translation_group_read_model_separates_post_and_public_term_maps(): void {
		global $wpdb;

		$post_source = self::factory()->post->create();
		$post_target = self::factory()->post->create();
		$post_group  = wp_generate_uuid4();
		$post_table  = $wpdb->prefix . 'pwmlang_post_translations';
		foreach (
			array(
				'de' => $post_source,
				'fr' => $post_target,
			) as $language => $post_id
		) {
			$wpdb->insert(
				$post_table,
				array(
					'group_id'   => $post_group,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}

		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term_source );
		self::assertInstanceOf( WP_Term::class, $term_target );
		$term_group = wp_generate_uuid4();
		$term_table = $wpdb->prefix . 'pwmlang_term_translations';
		foreach (
			array(
				'de' => $term_source,
				'fr' => $term_target,
			) as $language => $term
		) {
			$wpdb->insert(
				$term_table,
				array(
					'group_id'         => $term_group,
					'term_taxonomy_id' => $term->term_taxonomy_id,
					'term_id'          => $term->term_id,
					'taxonomy'         => 'category',
					'language'         => $language,
					'created_at'       => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		}

		$identities = new Term_Identity_Reader( $wpdb );
		$read_model = new Translation_Group_Read_Model(
			$wpdb,
			new Language_Availability( Explicit_Dependency_Test_Factory::settings( $wpdb ) ),
			$identities
		);
		self::assertSame(
			array(
				'de' => $post_source,
				'fr' => $post_target,
			),
			$read_model->post_translations( $post_source )
		);
		$post_map = array(
			'de' => $post_source,
			'fr' => $post_target,
		);
		self::assertSame(
			array(
				$post_source => $post_map,
				$post_target => $post_map,
				987654321    => array(),
			),
			$read_model->post_translation_maps( array( $post_source, $post_target, 987654321 ) )
		);
		self::assertSame(
			array(
				'de' => (int) $term_source->term_id,
				'fr' => (int) $term_target->term_id,
			),
			$read_model->term_translations( (int) $term_source->term_taxonomy_id )
		);
		$term_map = array(
			'de' => (int) $term_source->term_id,
			'fr' => (int) $term_target->term_id,
		);
		self::assertSame(
			array(
				(int) $term_source->term_taxonomy_id => $term_map,
				(int) $term_target->term_taxonomy_id => $term_map,
				987654321                           => array(),
			),
			$read_model->term_translation_maps(
				array( $term_source->term_taxonomy_id, $term_target->term_taxonomy_id, 987654321 )
			)
		);
	}

	public function test_language_availability_distinguishes_public_storage_alias_and_retired_codes(): void {
		global $wpdb;

		update_option(
			Settings_Repository::OPTION,
			array(
				'languages'              => array(
					'en' => array( 'active' => true ),
					'de' => array( 'active' => false ),
				),
				'default_language'       => 'en',
				'language_mutations'     => array(
					'en' => Language_Mutation::code_change( 'fr' )->to_array(),
				),
				'retired_language_codes' => array( 'it' ),
			),
			false
		);
		$availability = new Language_Availability( Explicit_Dependency_Test_Factory::settings( $wpdb ) );

		self::assertTrue( $availability->is_publicly_readable( 'en' ) );
		self::assertFalse( $availability->is_publicly_readable( 'de' ) );
		self::assertFalse( $availability->is_publicly_readable( 'fr' ) );
		self::assertFalse( $availability->is_publicly_readable( 'it' ) );
		self::assertTrue( $availability->is_registered_storage_readable( 'en' ) );
		self::assertTrue( $availability->is_registered_storage_readable( 'de' ) );
		self::assertTrue( $availability->is_registered_storage_readable( 'fr' ) );
		self::assertFalse( $availability->is_registered_storage_readable( 'it' ) );
		self::assertTrue( $availability->is_retired( 'it' ) );
		self::assertSame( 'en', $availability->canonical_code( 'fr' ) );
		self::assertSame( array( 'en', 'fr' ), $availability->storage_codes( 'en' ) );
		self::assertSame(
			array(
				'en' => 7,
				'de' => 8,
			),
			$availability->canonicalize_map(
				array(
					'fr' => 7,
					'de' => 8,
				)
			)
		);
		self::assertTrue( $availability->accepts_content_writes( 'en' ) );
		self::assertFalse( $availability->accepts_content_writes( 'de' ) );
	}

	/**
	 * The shared store reads and locks both repository row shapes.
	 */
	public function test_shared_membership_store_supports_post_and_term_tables(): void {
		global $wpdb;

		$post_id    = self::factory()->post->create();
		$post_group = ( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_id, 'de' );
		$post_store = Explicit_Dependency_Test_Factory::group_store(
			$wpdb,
			$wpdb->prefix . 'pwmlang_post_translations',
			'post_id',
			'post_id'
		);

		self::assertSame( $post_group, $post_store->find_by_object( $post_id )['group_id'] );
		self::assertSame(
			$post_id,
			(int) $post_store->find_by_object_for_update( $post_id, 'post lock failed' )['post_id']
		);
		self::assertSame( $post_id, (int) $post_store->find_group_for_update( $post_group, 'group lock failed' )[0]['post_id'] );

		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$term    = get_term( $term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $term );
		$term_group = ( Explicit_Dependency_Test_Factory::terms( $wpdb ) )->insert_member(
			(int) $term->term_taxonomy_id,
			$term_id,
			'category',
			'en'
		);
		$term_store = Explicit_Dependency_Test_Factory::group_store(
			$wpdb,
			$wpdb->prefix . 'pwmlang_term_translations',
			'term_taxonomy_id',
			'term_taxonomy_id'
		);
		$term_row   = $term_store->find_by_object_for_update(
			(int) $term->term_taxonomy_id,
			'term lock failed'
		);

		self::assertSame( $term_group, $term_row['group_id'] );
		self::assertSame( 'category', $term_row['taxonomy'] );
		self::assertSame( $term_id, (int) $term_store->lock_destination( $term_group, 'en', 0 )['term_id'] );
	}

	/**
	 * The shared store owns bounded allocation, checkpoints, conflicts, locks, and invalidation.
	 */
	public function test_shared_membership_store_coordinates_low_level_machinery(): void {
		global $wpdb;

		$uuid        = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$checkpoints = array();
		$store       = Explicit_Dependency_Test_Factory::group_store(
			$wpdb,
			$wpdb->prefix . 'pwmlang_post_translations',
			'post_id',
			'post_id',
			static fn(): string => $uuid,
			static function ( string $name ) use ( &$checkpoints ): void {
				$checkpoints[] = $name;
			}
		);
		$attempts    = 0;
		$outcome     = $store->allocate_group(
			null,
			static function (
				string $candidate,
				bool $must_be_new_group,
				bool $require_exact_group
			) use (
				&$attempts,
				$uuid
			): ?Repository_Mutation {
				self::assertSame( $uuid, $candidate );
				self::assertTrue( $must_be_new_group );
				self::assertFalse( $require_exact_group );
				++$attempts;

				return 5 === $attempts ? Repository_Mutation::none() : null;
			},
			'explicit failed',
			'exhausted'
		);

		self::assertInstanceOf( Repository_Mutation::class, $outcome );
		self::assertSame( 5, $attempts );
		self::assertSame( 'locked', $store->with_group_lock( $uuid, static fn(): string => 'locked' ) );

		$store->checkpoint( 'membership_inserted' );
		self::assertSame( array( 'membership_inserted' ), $checkpoints );

		$cleaned = array();
		$before  = ( new Cache_Versions() )->get( 'posts' );
		$store->invalidate(
			array( 7, 7, 8 ),
			'posts',
			static function ( int $post_id ) use ( &$cleaned ): void {
				$cleaned[] = $post_id;
			}
		);
		self::assertSame( array( 7, 8 ), $cleaned );
		self::assertSame( $before + 1, ( new Cache_Versions() )->get( 'posts' ) );

		try {
			$store->query_or_conflict( 'INSERT INTO missing_pwmlang_table VALUES (1)', 'shared write failed' );
			self::fail( 'An invalid prepared write must raise a repository conflict.' );
		} catch ( Repository_Conflict $error ) {
			self::assertSame( 'shared write failed', $error->getMessage() );
		}
	}

	/**
	 * The shared store owns identical membership compare-and-write mechanics.
	 */
	public function test_shared_membership_store_coordinates_membership_transitions(): void {
		global $wpdb;

		$group_id   = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$source_id  = self::factory()->post->create();
		$target_id  = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $source_id, 'de', $group_id );
		$repository->insert_member( $target_id, 'en', $group_id );
		$checkpoints = array();
		$store       = Explicit_Dependency_Test_Factory::group_store(
			$wpdb,
			$wpdb->prefix . 'pwmlang_post_translations',
			'post_id',
			'post_id',
			null,
			static function ( string $name ) use ( &$checkpoints ): void {
				$checkpoints[] = $name;
			}
		);

		self::assertSame(
			$group_id,
			$store->lock_expected_group( $source_id, $group_id, 'lock failed', 'group changed' )['group_id']
		);
		try {
			$store->prepare_replacement(
				$source_id,
				$group_id,
				false,
				$group_id,
				'en',
				false,
				'source changed',
				'source missing',
				'destination changed'
			);
			self::fail( 'An occupied destination must still require confirmation.' );
		} catch ( Repository_Conflict $error ) {
			self::assertTrue( $error->is_occupied_language() );
		}

		$replacement = $store->prepare_replacement(
			$source_id,
			$group_id,
			false,
			$group_id,
			'en',
			true,
			'source changed',
			'source missing',
			'destination changed'
		);
		self::assertTrue( $replacement['moved'] );
		self::assertSame( $target_id, (int) $replacement['destination']['post_id'] );
		$store->move_membership( $source_id, $group_id, 'en' );
		self::assertNotNull( $store->find_final_membership( $source_id, $group_id, 'en' ) );
		self::assertNull( $store->find_final_membership( $source_id, $group_id, 'fr' ) );

		$store->change_membership_language( $source_id, 'fr' );
		self::assertSame( 'fr', $store->find_by_object( $source_id )['language'] );
		self::assertSame(
			'fr',
			$store->lock_expected_group( $source_id, $group_id, 'lock failed', 'group changed' )['language']
		);
		self::assertSame( 1, $store->delete_membership( $source_id ) );
		self::assertNull( $store->find_by_object( $source_id ) );
		self::assertSame(
			array(
				'destination_locked',
				'destination_locked',
				'destination_released',
				'membership_language_updated',
				'membership_deleted',
			),
			$checkpoints
		);
	}

	/**
	 * Repeated activation is inert after the version matches.
	 */
	public function test_repeated_activation_is_idempotent_and_does_not_create_content_state(): void {
		global $wpdb;

		$schema_queries = array();
		$collector      = static function ( string $query ) use ( &$schema_queries ): string {
			if ( preg_match( '/^(?:ALTER|CREATE|DROP)\s+/i', ltrim( $query ) ) ) {
				$schema_queries[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collector );
		pwmlang_activate();
		remove_filter( 'query', $collector );

		self::assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		self::assertSame( array(), $schema_queries );
		self::assertFalse( get_option( 'pwmlang_settings', false ) );
		self::assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_post_translations" ) );
		self::assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_term_translations" ) );
	}

	/**
	 * Lifecycle shutdown and uninstall preserve installed data.
	 */
	public function test_deactivation_and_uninstall_preserve_schema_and_data(): void {
		global $wpdb;

		$post_id    = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$group_id   = $repository->insert_member( $post_id, 'de' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		update_option( 'pwmlang_settings', array( 'sentinel' => true ), false );

		pwmlang_deactivate();
		define( 'WP_UNINSTALL_PLUGIN', true );
		require dirname( __DIR__, 4 ) . '/uninstall.php';

		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) );
		self::assertArrayHasKey( 'language', $this->columns( $wpdb->posts ) );
		self::assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		self::assertSame( $group_id, $repository->find_by_object( $post_id )['group_id'] );
		self::assertSame( array( 'sentinel' => true ), get_option( 'pwmlang_settings' ) );
	}

	/**
	 * Post memberships use independent collision-checked UUIDs and remain repairable.
	 */
	public function test_post_repository_enforces_normalized_group_invariants(): void {
		global $wpdb;

		$first_uuid  = '10000000-0000-4000-8000-000000000001';
		$second_uuid = '10000000-0000-4000-8000-000000000002';
		$post_one    = self::factory()->post->create();
		$post_two    = self::factory()->post->create();
		$first       = Explicit_Dependency_Test_Factory::posts( $wpdb, static fn(): string => $first_uuid );

		self::assertSame( $first_uuid, $first->insert_member( $post_one, 'de' ) );
		self::assertSame( $first_uuid, $first->insert_member( $post_one, 'de' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr' ), array( 'ID' => $post_one ) );
		self::assertSame( $first_uuid, $first->insert_member( $post_one, 'de' ) );
		self::assertSame( 'de', $this->direct_post_language( $post_one ) );

		$attempts = array( $first_uuid, $second_uuid );
		$second   = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			static function () use ( &$attempts ): string {
				return (string) array_shift( $attempts );
			}
		);

		self::assertSame( $second_uuid, $second->insert_member( $post_two, 'en' ) );
		self::assertSame( 'en', $this->direct_post_language( $post_two ) );
		self::assertCount( 1, $second->find_group( $second_uuid ) );
		self::assertNotSame( array(), $first->remove_member_with_outcome( $post_one )->unlinked );
		self::assertSame( array(), $first->find_group( $first_uuid ) );
		self::assertSame( $second_uuid, $second->find_by_object( $post_two )['group_id'] );

		$post_three = self::factory()->post->create();
		$second->insert_member( $post_three, 'de', $second_uuid );
		$second->replace_member( $second_uuid, $post_three, 'fr' );
		self::assertSame( 'fr', $this->direct_post_language( $post_three ) );
		$second->change_language( $post_three, 'it' );
		self::assertSame( 'it', $this->direct_post_language( $post_three ) );
		self::assertSame( 'it', $second->find_by_object( $post_three )['language'] );
		self::assertNotSame( array(), $second->remove_member_with_outcome( $post_three )->unlinked );
	}

	/**
	 * Replacement retries converge after each non-transactional partial state.
	 */
	public function test_post_replacement_is_retry_convergent_without_destination_first_deletion(): void {
		global $wpdb;

		$group_id   = '30000000-0000-4000-8000-000000000001';
		$source_id  = self::factory()->post->create();
		$target_id  = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );

		$repository->insert_member( $target_id, 'en', $group_id );
		$failed = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ): void {
				if ( 'destination_released' === $checkpoint ) {
					throw new RuntimeException( 'Injected interruption.' );
				}
			}
		);

		try {
			$failed->replace_member( $group_id, $source_id, 'en' );
			self::fail( 'The injected interruption should escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected interruption.', $error->getMessage() );
		}

		self::assertNotNull( $repository->find_by_object( $source_id ), 'Source must be durable before destination release.' );
		self::assertNull( $repository->find_by_object( $target_id ) );

		$repository->replace_member( $group_id, $source_id, 'en' );
		self::assertSame( $source_id, (int) $repository->find_group( $group_id )[0]['post_id'] );
		self::assertSame( 'en', $this->direct_post_language( $source_id ) );
	}

	/**
	 * Declining an occupied post slot leaves an ungrouped source untouched.
	 */
	public function test_unconfirmed_post_replacement_does_not_prepare_ungrouped_source(): void {
		global $wpdb;

		$group_id   = '30000000-0000-4000-8000-000000000010';
		$source_id  = self::factory()->post->create();
		$target_id  = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $target_id, 'en', $group_id );

		try {
			$repository->replace_member( $group_id, $source_id, 'en', false );
			self::fail( 'An occupied post language requires explicit replacement confirmation.' );
		} catch ( Repository_Conflict $error ) {
			self::assertTrue( $error->is_occupied_language() );
		}

		self::assertNull( $repository->find_by_object( $source_id ) );
		self::assertNull( $this->direct_post_language( $source_id ) );
		self::assertSame( $target_id, (int) $repository->find_group( $group_id )[0]['post_id'] );
	}

	/**
	 * A concurrent post move cannot stale the replacement's unlink facts.
	 */
	public function test_post_replacement_locks_selected_destination_membership(): void {
		global $wpdb;

		$group_id  = '30000000-0000-4000-8000-000000000011';
		$source_id = self::factory()->post->create();
		$target_id = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $target_id, 'en', $group_id );

		$outcome = $this->replace_while_concurrently_moving_destination(
			'post',
			$target_id,
			static function ( Closure $checkpoint ) use ( $wpdb, $group_id, $source_id ) {
				return ( Explicit_Dependency_Test_Factory::posts( $wpdb, null, $checkpoint ) )
					->replace_member( $group_id, $source_id, 'en' );
			}
		);

		self::assertSame( 0, $outcome['worker']['affected_rows'], wp_json_encode( $outcome ) );
		self::assertSame( $target_id, $outcome['unlinked_object_id'] );
	}

	/**
	 * Post replacement cannot publish an unlink fact when its exact delete loses a race.
	 */
	public function test_post_replacement_verifies_selected_destination_delete(): void {
		global $wpdb;

		$group_id  = '30000000-0000-4000-8000-000000000012';
		$source_id = self::factory()->post->create();
		$target_id = self::factory()->post->create();
		$table     = $wpdb->prefix . 'pwmlang_post_translations';
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $target_id, 'en', $group_id );
		$repository = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $target_id ): void {
				if ( 'destination_locked' === $checkpoint ) {
					$wpdb->delete( $table, array( 'post_id' => $target_id ) );
				}
			}
		);

		$this->expectException( Repository_Conflict::class );
		$repository->replace_member( $group_id, $source_id, 'en' );
	}

	/**
	 * An unconfirmed post replacement loses cleanly to a serialized language change.
	 */
	public function test_unconfirmed_post_replacement_loser_remains_untouched(): void {
		global $wpdb;

		$group_id   = '30000000-0000-4000-8000-000000000013';
		$member_id  = self::factory()->post->create();
		$source_id  = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $member_id, 'de', $group_id );

		$this->race_language_change_against_unconfirmed_replace(
			'post',
			$member_id,
			static fn() => $repository->replace_member( $group_id, $source_id, 'en', false )
		);

		self::assertNull( $repository->find_by_object( $source_id ) );
		self::assertNull( $this->direct_post_language( $source_id ) );
	}

	/**
	 * A source unlink wins before an anchored post attach without resurrecting its group.
	 */
	public function test_post_attach_loses_cleanly_when_selected_source_is_unlinked(): void {
		global $wpdb;

		$source     = self::factory()->post->create();
		$target     = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $source, 'de' );

		$this->race_source_removal_against_anchored_write(
			'post',
			$source,
			false,
			static fn() => $repository->insert_member_from_source_with_outcome( $target, 'en', $source )
		);

		self::assertNull( $repository->find_by_object( $target ) );
		self::assertNull( $this->direct_post_language( $target ) );
	}

	/**
	 * A source deletion wins before an anchored post replacement without targeting its stale group.
	 */
	public function test_post_replace_loses_cleanly_when_selected_source_is_deleted(): void {
		global $wpdb;

		$source     = self::factory()->post->create();
		$target     = self::factory()->post->create();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $source, 'de' );

		$this->race_source_removal_against_anchored_write(
			'post',
			$source,
			true,
			static fn() => $repository->replace_member_from_source( $source, $target, 'en', false )
		);

		self::assertNull( $repository->find_by_object( $target ) );
		self::assertNull( $this->direct_post_language( $target ) );
	}

	/**
	 * Replacement never reports success after its final membership is unlinked.
	 */
	public function test_post_replacement_verifies_its_final_membership(): void {
		global $wpdb;

		$group_id  = '30000000-0000-4000-8000-000000000002';
		$source_id = self::factory()->post->create();
		$target_id = self::factory()->post->create();
		$table     = $wpdb->prefix . 'pwmlang_post_translations';
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $target_id, 'en', $group_id );
		$repository = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $source_id ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->delete( $table, array( 'post_id' => $source_id ) );
				}
			}
		);

		$this->expectException( Repository_Conflict::class );
		$repository->replace_member( $group_id, $source_id, 'en' );
	}

	/**
	 * Mutations invalidate translation-map versions and revisions remain ungrouped.
	 */
	public function test_post_mutations_bump_cache_versions_and_exclude_revisions(): void {
		global $wpdb;

		$versions   = new Cache_Versions();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$post_id    = self::factory()->post->create();
		$before     = $versions->get( 'posts' );

		$repository->insert_member( $post_id, 'de' );
		self::assertSame( $before, $versions->get( 'posts' ) );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );

		$revision_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $post_id,
			)
		);

		$this->expectException( DomainException::class );
		$repository->insert_member( $revision_id, 'de' );
	}

	/**
	 * Generated collisions and explicit first groups use bounded named locks.
	 */
	public function test_group_allocation_is_named_lock_serialized_and_retries_generated_collisions(): void {
		global $wpdb;

		$first_uuid  = '40000000-0000-4000-8000-000000000001';
		$second_uuid = '40000000-0000-4000-8000-000000000002';
		$first_post  = self::factory()->post->create();
		$second_post = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb, static fn(): string => $first_uuid ) )
			->insert_member( $first_post, 'de' );
		$attempts  = array( $first_uuid, $second_uuid );
		$allocated = ( Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			static function () use ( &$attempts ): string {
				return (string) array_shift( $attempts );
			}
		) )->insert_member( $second_post, 'en' );

		self::assertSame( $second_uuid, $allocated );
		self::assertSame(
			$second_uuid,
			( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->find_by_object( $second_post )['group_id']
		);
	}

	/**
	 * Term groups preserve the term-taxonomy boundary.
	 */
	public function test_term_repository_rejects_cross_taxonomy_groups(): void {
		global $wpdb;

		$uuid          = '20000000-0000-4000-8000-000000000001';
		$category      = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$post_tag      = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$category_ttid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$category->term_id,
				'category'
			)
		);
		$post_tag_ttid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$post_tag->term_id,
				'post_tag'
			)
		);
		$repository    = Explicit_Dependency_Test_Factory::terms( $wpdb, static fn(): string => $uuid );

		self::assertSame(
			$uuid,
			$repository->insert_member( $category_ttid, $category->term_id, 'category', 'de' )
		);
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $category->term_id ) );
		self::assertSame(
			$uuid,
			$repository->insert_member( $category_ttid, $category->term_id, 'category', 'de', $uuid )
		);
		self::assertSame(
			'de',
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $category->term_id )
			)
		);
		$repository->change_language( $category_ttid, 'fr' );
		self::assertSame( 'fr', $repository->find_by_object( $category_ttid )['language'] );

		$this->expectException( Repository_Conflict::class );
		$repository->insert_member( $post_tag_ttid, $post_tag->term_id, 'post_tag', 'en', $uuid );
	}

	/**
	 * Term replacement also keeps a durable source before releasing its destination.
	 */
	public function test_term_replacement_is_retry_convergent(): void {
		global $wpdb;

		$group_id   = '50000000-0000-4000-8000-000000000001';
		$source     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$source->term_id,
				'category'
			)
		);
		$target_tt  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$target->term_id,
				'category'
			)
		);
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $target_tt, $target->term_id, 'category', 'en', $group_id );
		$failed = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ): void {
				if ( 'destination_released' === $checkpoint ) {
					throw new RuntimeException( 'Injected term interruption.' );
				}
			}
		);

		try {
			$failed->replace_member( $group_id, $source_tt, $source->term_id, 'category', 'en' );
			self::fail( 'The injected term interruption should escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected term interruption.', $error->getMessage() );
		}

		self::assertNotNull( $repository->find_by_object( $source_tt ) );
		self::assertNull( $repository->find_by_object( $target_tt ) );
		$repository->replace_member( $group_id, $source_tt, $source->term_id, 'category', 'en' );
		self::assertSame( $source_tt, (int) $repository->find_group( $group_id )[0]['term_taxonomy_id'] );
	}

	/**
	 * Declining an occupied term slot leaves an ungrouped source untouched.
	 */
	public function test_unconfirmed_term_replacement_does_not_prepare_ungrouped_source(): void {
		global $wpdb;

		$group_id  = '50000000-0000-4000-8000-000000000010';
		$source    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt = $this->term_taxonomy_id( $target->term_id, 'category' );
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $target_tt, $target->term_id, 'category', 'en', $group_id );

		try {
			$repository->replace_member(
				$group_id,
				$source_tt,
				$source->term_id,
				'category',
				'en',
				false
			);
			self::fail( 'An occupied term language requires explicit replacement confirmation.' );
		} catch ( Repository_Conflict $error ) {
			self::assertTrue( $error->is_occupied_language() );
		}

		self::assertNull( $repository->find_by_object( $source_tt ) );
		self::assertNull(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $source->term_id )
			)
		);
		self::assertSame( $target_tt, (int) $repository->find_group( $group_id )[0]['term_taxonomy_id'] );
	}

	/**
	 * A concurrent term move cannot stale the replacement's unlink facts.
	 */
	public function test_term_replacement_locks_selected_destination_membership(): void {
		global $wpdb;

		$group_id  = '50000000-0000-4000-8000-000000000011';
		$source    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$companion = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt = $this->term_taxonomy_id( $target->term_id, 'category' );
		$companion_tt = $this->term_taxonomy_id( $companion->term_id, 'category' );
		$repository   = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $companion_tt, $companion->term_id, 'category', 'de', $group_id );
		$repository->insert_member( $target_tt, $target->term_id, 'category', 'en', $group_id );

		$outcome = $this->replace_while_concurrently_moving_destination(
			'term',
			$target_tt,
			static function ( Closure $checkpoint ) use (
				$wpdb,
				$group_id,
				$source_tt,
				$source
			) {
				return ( Explicit_Dependency_Test_Factory::terms( $wpdb, null, $checkpoint ) )
					->replace_member(
						$group_id,
						$source_tt,
						$source->term_id,
						'category',
						'en'
					);
			}
		);

		self::assertSame( 0, $outcome['worker']['affected_rows'], wp_json_encode( $outcome ) );
		self::assertSame( $target_tt, $outcome['unlinked_object_id'] );
	}

	/**
	 * Term replacement cannot publish an unlink fact when its exact delete loses a race.
	 */
	public function test_term_replacement_verifies_selected_destination_delete(): void {
		global $wpdb;

		$group_id  = '50000000-0000-4000-8000-000000000012';
		$source    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt = $this->term_taxonomy_id( $target->term_id, 'category' );
		$table     = $wpdb->prefix . 'pwmlang_term_translations';
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $target_tt, $target->term_id, 'category', 'en', $group_id );
		$repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $target_tt ): void {
				if ( 'destination_locked' === $checkpoint ) {
					$wpdb->delete( $table, array( 'term_taxonomy_id' => $target_tt ) );
				}
			}
		);

		$this->expectException( Repository_Conflict::class );
		$repository->replace_member(
			$group_id,
			$source_tt,
			$source->term_id,
			'category',
			'en'
		);
	}

	/**
	 * An unconfirmed term replacement loses cleanly to a serialized language change.
	 */
	public function test_unconfirmed_term_replacement_loser_remains_untouched(): void {
		global $wpdb;

		$group_id   = '50000000-0000-4000-8000-000000000013';
		$member     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$member_tt  = $this->term_taxonomy_id( $member->term_id, 'category' );
		$source_tt  = $this->term_taxonomy_id( $source->term_id, 'category' );
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $member_tt, $member->term_id, 'category', 'de', $group_id );

		$this->race_language_change_against_unconfirmed_replace(
			'term',
			$member_tt,
			static fn() => $repository->replace_member(
				$group_id,
				$source_tt,
				$source->term_id,
				'category',
				'en',
				false
			)
		);

		self::assertNull( $repository->find_by_object( $source_tt ) );
		self::assertNull(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $source->term_id )
			)
		);
	}

	/**
	 * A source unlink wins before an anchored term attach without resurrecting its group.
	 */
	public function test_term_attach_loses_cleanly_when_selected_source_is_unlinked(): void {
		global $wpdb;

		$source     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt  = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt  = $this->term_taxonomy_id( $target->term_id, 'category' );
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $source_tt, $source->term_id, 'category', 'de' );

		$this->race_source_removal_against_anchored_write(
			'term',
			$source_tt,
			false,
			static fn() => $repository->insert_member_from_source_with_outcome(
				$target_tt,
				$target->term_id,
				'category',
				'en',
				$source_tt
			)
		);

		self::assertNull( $repository->find_by_object( $target_tt ) );
		self::assertNull(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $target->term_id )
			)
		);
	}

	/**
	 * A source deletion wins before an anchored term replacement without targeting its stale group.
	 */
	public function test_term_replace_loses_cleanly_when_selected_source_is_deleted(): void {
		global $wpdb;

		$source     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt  = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt  = $this->term_taxonomy_id( $target->term_id, 'category' );
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $source_tt, $source->term_id, 'category', 'de' );

		$this->race_source_removal_against_anchored_write(
			'term',
			$source_tt,
			true,
			static fn() => $repository->replace_member_from_source(
				$source_tt,
				$target_tt,
				$target->term_id,
				'category',
				'en',
				false
			)
		);

		self::assertNull( $repository->find_by_object( $target_tt ) );
		self::assertNull(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $target->term_id )
			)
		);
	}

	/**
	 * Term replacement verifies normalized and authoritative final state.
	 */
	public function test_term_replacement_verifies_its_final_membership(): void {
		global $wpdb;

		$group_id  = '50000000-0000-4000-8000-000000000002';
		$source    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt = $this->term_taxonomy_id( $source->term_id, 'category' );
		$target_tt = $this->term_taxonomy_id( $target->term_id, 'category' );
		$table     = $wpdb->prefix . 'pwmlang_term_translations';
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $target_tt, $target->term_id, 'category', 'en', $group_id );
		$repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $source_tt ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->delete( $table, array( 'term_taxonomy_id' => $source_tt ) );
				}
			}
		);

		$this->expectException( Repository_Conflict::class );
		$repository->replace_member( $group_id, $source_tt, $source->term_id, 'category', 'en' );
	}

	/**
	 * Replacement verifies each direct core language after normalized writes.
	 */
	public function test_replacement_verifies_authoritative_core_languages(): void {
		global $wpdb;

		$post_group  = '50000000-0000-4000-8000-000000000003';
		$post_source = self::factory()->post->create();
		$post_target = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_target, 'en', $post_group );
		$post_repository = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $post_source ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->update( $wpdb->posts, array( 'language' => 'fr' ), array( 'ID' => $post_source ) );
				}
			}
		);

		try {
			$post_repository->replace_member( $post_group, $post_source, 'en' );
			self::fail( 'Post replacement must reject a divergent direct language.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}

		$term_group  = '50000000-0000-4000-8000-000000000004';
		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$source_tt   = $this->term_taxonomy_id( $term_source->term_id, 'category' );
		$target_tt   = $this->term_taxonomy_id( $term_target->term_id, 'category' );
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $target_tt, $term_target->term_id, 'category', 'en', $term_group );
		$term_repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $term_source ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $term_source->term_id ) );
				}
			}
		);

		try {
			$term_repository->replace_member(
				$term_group,
				$source_tt,
				$term_source->term_id,
				'category',
				'en'
			);
			self::fail( 'Term replacement must reject a divergent direct language.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}
	}

	/**
	 * A cross-taxonomy replacement fails before mutating its source.
	 */
	public function test_cross_taxonomy_replace_leaves_source_unchanged(): void {
		global $wpdb;

		$group_id    = '60000000-0000-4000-8000-000000000001';
		$category    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$post_tag    = self::factory()->term->create_and_get( array( 'taxonomy' => 'post_tag' ) );
		$category_tt = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$category->term_id,
				'category'
			)
		);
		$post_tag_tt = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$post_tag->term_id,
				'post_tag'
			)
		);
		$repository  = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$repository->insert_member( $category_tt, $category->term_id, 'category', 'de', $group_id );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $post_tag->term_id ) );

		try {
			$repository->replace_member( $group_id, $post_tag_tt, $post_tag->term_id, 'post_tag', 'en' );
			self::fail( 'Cross-taxonomy replacement must fail.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'taxonomies', $error->getMessage() );
		}

		self::assertNull( $repository->find_by_object( $post_tag_tt ) );
		self::assertSame(
			'fr',
			$wpdb->get_var(
				$wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $post_tag->term_id )
			)
		);
	}

	/**
	 * Removal re-reads a locked membership and survives an already-deleted core row.
	 */
	public function test_term_remove_handles_race_and_missing_core_row(): void {
		global $wpdb;

		$term       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$ttid       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$term->term_id,
				'category'
			)
		);
		$table      = $wpdb->prefix . 'pwmlang_term_translations';
		$injected   = false;
		$repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $ttid, $term, &$injected ): void {
				if ( 'before_remove_membership_lock' !== $checkpoint || $injected ) {
					return;
				}
				$injected = true;

				$wpdb->insert(
					$table,
					array(
						'group_id'         => '70000000-0000-4000-8000-000000000001',
						'term_taxonomy_id' => $ttid,
						'term_id'          => $term->term_id,
						'taxonomy'         => 'category',
						'language'         => 'de',
						'created_at'       => current_time( 'mysql', true ),
					)
				);
			}
		);
		$versions   = new Cache_Versions();
		$before     = $versions->get( 'terms' );

		self::assertNotSame( array(), $repository->remove_member_with_outcome( $ttid )->unlinked );
		self::assertSame( $before, $versions->get( 'terms' ) );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame( array(), $repository->remove_member_with_outcome( $ttid )->unlinked );

		$repository->insert_member( $ttid, $term->term_id, 'category', 'de' );
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => $ttid ) );
		$before_delete = $versions->get( 'terms' );
		self::assertNotSame( array(), $repository->remove_member_with_outcome( $ttid )->unlinked );
		self::assertSame( $before_delete, $versions->get( 'terms' ) );
	}

	/**
	 * Every durable mutation phase publishes one domain bump.
	 */
	public function test_each_repository_mutation_bumps_its_cache_domain_once(): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		try {
			$post_versions = new Cache_Versions();
			$post_repo     = Explicit_Dependency_Test_Factory::posts( $wpdb );
			$post_target   = self::factory()->post->create();
			$post_source   = self::factory()->post->create();
			$post_delete   = self::factory()->post->create();

			$before     = $post_versions->get( 'posts' );
			$post_group = $post_repo->insert_member( $post_target, 'de' );
			self::assertSame( $before + 1, $post_versions->get( 'posts' ) );
			$before = $post_versions->get( 'posts' );
			$cleaned_posts = array();
			$post_cleaner  = static function ( int $post_id ) use ( &$cleaned_posts ): void {
				$cleaned_posts[] = $post_id;
			};
			add_action( 'clean_post_cache', $post_cleaner, 10, 1 );
			try {
				$post_repo->replace_member( $post_group, $post_source, 'de' );
			} finally {
				remove_action( 'clean_post_cache', $post_cleaner, 10 );
			}
			self::assertSame( $before + 2, $post_versions->get( 'posts' ) );
			sort( $cleaned_posts );
			$expected_posts = array( $post_target, $post_source, $post_source );
			sort( $expected_posts );
			self::assertSame( $expected_posts, $cleaned_posts );
			$before = $post_versions->get( 'posts' );
			$post_repo->change_language( $post_source, 'fr' );
			self::assertSame( $before + 1, $post_versions->get( 'posts' ) );
			$before = $post_versions->get( 'posts' );
			self::assertNotSame( array(), $post_repo->remove_member_with_outcome( $post_source )->unlinked );
			self::assertSame( $before + 1, $post_versions->get( 'posts' ) );
			$post_repo->insert_member( $post_delete, 'de' );
			$before = $post_versions->get( 'posts' );
			self::assertNotSame( array(), $post_repo->remove_member_with_outcome( $post_delete )->unlinked );
			self::assertSame( $before + 1, $post_versions->get( 'posts' ) );

			$term_versions = new Cache_Versions();
			$term_repo     = Explicit_Dependency_Test_Factory::terms( $wpdb );
			$term_target   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$term_source   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$term_delete   = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$target_tt     = $this->term_taxonomy_id( $term_target->term_id, 'category' );
			$source_tt     = $this->term_taxonomy_id( $term_source->term_id, 'category' );
			$delete_tt     = $this->term_taxonomy_id( $term_delete->term_id, 'category' );

			$before     = $term_versions->get( 'terms' );
			$term_group = $term_repo->insert_member( $target_tt, $term_target->term_id, 'category', 'de' );
			self::assertSame( $before + 1, $term_versions->get( 'terms' ) );
			$before = $term_versions->get( 'terms' );
			$cleaned_terms = array();
			$term_cleaner  = static function ( array $term_ids ) use ( &$cleaned_terms ): void {
				array_push( $cleaned_terms, ...$term_ids );
			};
			add_action( 'clean_term_cache', $term_cleaner, 10, 1 );
			try {
				$term_repo->replace_member( $term_group, $source_tt, $term_source->term_id, 'category', 'de' );
			} finally {
				remove_action( 'clean_term_cache', $term_cleaner, 10 );
			}
			self::assertSame( $before + 2, $term_versions->get( 'terms' ) );
			sort( $cleaned_terms );
			$expected_terms = array( $term_target->term_id, $term_source->term_id, $term_source->term_id );
			sort( $expected_terms );
			self::assertSame( $expected_terms, $cleaned_terms );
			$before = $term_versions->get( 'terms' );
			$term_repo->change_language( $source_tt, 'fr' );
			self::assertSame( $before + 1, $term_versions->get( 'terms' ) );
			$before = $term_versions->get( 'terms' );
			self::assertNotSame( array(), $term_repo->remove_member_with_outcome( $source_tt )->unlinked );
			self::assertSame( $before + 1, $term_versions->get( 'terms' ) );
			$term_repo->insert_member( $delete_tt, $term_delete->term_id, 'category', 'de' );
			$before = $term_versions->get( 'terms' );
			self::assertNotSame( array(), $term_repo->remove_member_with_outcome( $delete_tt )->unlinked );
			self::assertSame( $before + 1, $term_versions->get( 'terms' ) );
		} finally {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
			foreach ( array( $post_target ?? 0, $post_source ?? 0, $post_delete ?? 0 ) as $post_id ) {
				if ( 0 < $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
			foreach ( array( $term_target ?? null, $term_source ?? null, $term_delete ?? null ) as $term ) {
				if ( $term instanceof WP_Term ) {
					wp_delete_term( $term->term_id, 'category' );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/**
	 * Invalidation is deferred until caller-owned work commits and is deduplicated.
	 */
	public function test_cache_invalidation_waits_for_durable_commit_and_bumps_once(): void {
		global $wpdb;

		$post_versions = new Cache_Versions();
		$post_repo     = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$post_target   = self::factory()->post->create();
		$post_source   = self::factory()->post->create();
		$post_group    = $post_repo->insert_member( $post_target, 'de' );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'START TRANSACTION' );
		$before        = $post_versions->get( 'posts' );
		$post_repo->replace_member( $post_group, $post_source, 'de' );
		self::assertSame( $before, $post_versions->get( 'posts' ) );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );

		self::assertSame( $before + 2, $post_versions->get( 'posts' ) );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		$wpdb->delete( $wpdb->prefix . 'pwmlang_post_translations', array( 'post_id' => $post_target ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $post_target ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $post_source ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * A failed repository operation publishes no cache invalidation.
	 */
	public function test_failed_repository_operation_does_not_invalidate_cache(): void {
		global $wpdb;

		$group_id  = '90000000-0000-4000-8000-000000000001';
		$source_id = self::factory()->post->create();
		$target_id = self::factory()->post->create();
		$table     = $wpdb->prefix . 'pwmlang_post_translations';
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $target_id, 'en', $group_id );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		$versions = new Cache_Versions();
		$before   = $versions->get( 'posts' );
		$failed   = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $source_id ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->delete( $table, array( 'post_id' => $source_id ) );
				}
			}
		);

		try {
			$failed->replace_member( $group_id, $source_id, 'en' );
			self::fail( 'The final verification must reject the injected unlink.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}

		self::assertSame( $before, $versions->get( 'posts' ) );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
	}

	/**
	 * Caller rollback discards publications and releases every deferred lock.
	 */
	public function test_caller_rollback_discards_cache_publication_and_deferred_locks(): void {
		global $wpdb;

		$versions   = new Cache_Versions();
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$post_id    = self::factory()->post->create();
		$group_id   = '90000000-0000-4000-8000-000000000002';
		$lock_name  = PressWOW\MultiLanguage\Database\Group_Lock::name( $group_id );
		$before     = $versions->get( 'posts' );

		$repository->insert_member( $post_id, 'de', $group_id );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertGreaterThan( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );

		$wpdb->query( 'ROLLBACK' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		self::assertSame( $before, $versions->get( 'posts' ) );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		self::assertSame(
			1,
			(int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock_name ) )
		);
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_owned_transaction_flushes_commit_callbacks_and_discards_rollback_callbacks(): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$transaction = new Transaction( $wpdb, array( $wpdb->posts ) );
		$events      = array();
		$transaction->run(
			static function () use ( $wpdb, &$events ): void {
				\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
					$wpdb,
					'owned-success',
					static function () use ( &$events ): void {
						$events[] = 'committed';
					}
				);
			}
		);
		self::assertSame( array( 'committed' ), $events );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );

		try {
			$transaction->run(
				static function () use ( $wpdb, &$events ): void {
					\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
						$wpdb,
						'owned-rollback',
						static function () use ( &$events ): void {
							$events[] = 'rolled-back';
						}
					);
					throw new RuntimeException( 'synthetic rollback' );
				}
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'synthetic rollback', $error->getMessage() );
		}
		self::assertSame( array( 'committed' ), $events );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Caller-owned source preparation remains invalidatable after later failure.
	 */
	public function test_caller_owned_partial_source_preparation_is_flushed_for_posts_and_terms(): void {
		global $wpdb;

		$post_group  = '91000000-0000-4000-8000-000000000001';
		$post_target = self::factory()->post->create();
		$post_source = self::factory()->post->create();
		$post_repo   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$post_repo->insert_member( $post_target, 'en', $post_group );

		$term_group  = '91000000-0000-4000-8000-000000000002';
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_tt   = $this->term_taxonomy_id( $term_target->term_id, 'category' );
		$source_tt   = $this->term_taxonomy_id( $term_source->term_id, 'category' );
		$term_repo   = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$term_repo->insert_member( $target_tt, $term_target->term_id, 'category', 'en', $term_group );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		$post_versions = new Cache_Versions();
		$term_versions = new Cache_Versions();
		$posts_before  = $post_versions->get( 'posts' );
		$terms_before  = $term_versions->get( 'terms' );
		$checkpoint    = static function ( string $name ): void {
			if ( 'destination_released' === $name ) {
				throw new RuntimeException( 'Stop after durable destination release.' );
			}
		};

		try {
			( Explicit_Dependency_Test_Factory::posts( $wpdb, null, $checkpoint ) )
				->replace_member( $post_group, $post_source, 'en' );
			self::fail( 'Post replacement must stop at the injected checkpoint.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Stop after durable destination release.', $error->getMessage() );
		}
		try {
			( Explicit_Dependency_Test_Factory::terms( $wpdb, null, $checkpoint ) )
				->replace_member( $term_group, $source_tt, $term_source->term_id, 'category', 'en' );
			self::fail( 'Term replacement must stop at the injected checkpoint.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Stop after durable destination release.', $error->getMessage() );
		}

		self::assertSame( $posts_before, $post_versions->get( 'posts' ) );
		self::assertSame( $terms_before, $term_versions->get( 'terms' ) );
		self::assertGreaterThanOrEqual( 2, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $wpdb ) );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		self::assertSame( $posts_before + 2, $post_versions->get( 'posts' ) );
		self::assertSame( $terms_before + 2, $term_versions->get( 'terms' ) );

		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		foreach ( array( $post_target, $post_source ) as $post_id ) {
			$wpdb->delete( $wpdb->posts, array( 'ID' => $post_id ) );
		}
		foreach ( array( $term_target->term_id, $term_source->term_id ) as $term_id ) {
			$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $term_id ) );
			$wpdb->delete( $wpdb->terms, array( 'term_id' => $term_id ) );
		}
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Nontransactional partial source preparation invalidates immediately.
	 */
	public function test_nontransactional_partial_source_preparation_invalidates_posts_and_terms(): void {
		global $wpdb;

		$post_group  = '92000000-0000-4000-8000-000000000001';
		$post_target = self::factory()->post->create();
		$post_source = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_target, 'en', $post_group );

		$term_group  = '92000000-0000-4000-8000-000000000002';
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$target_tt   = $this->term_taxonomy_id( $term_target->term_id, 'category' );
		$source_tt   = $this->term_taxonomy_id( $term_source->term_id, 'category' );
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $target_tt, $term_target->term_id, 'category', 'en', $term_group );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		$post_versions = new Cache_Versions();
		$term_versions = new Cache_Versions();
		$posts_before  = $post_versions->get( 'posts' );
		$terms_before  = $term_versions->get( 'terms' );
		$checkpoint    = static function ( string $name ): void {
			if ( 'destination_released' === $name ) {
				throw new RuntimeException( 'Nontransactional destination released.' );
			}
		};
		$unsupported   = static fn(): bool => false;

		try {
			( Explicit_Dependency_Test_Factory::posts( $wpdb, null, $checkpoint, $unsupported ) )
				->replace_member( $post_group, $post_source, 'en' );
			self::fail( 'Post replacement must stop at the injected checkpoint.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Nontransactional destination released.', $error->getMessage() );
		}
		try {
			( Explicit_Dependency_Test_Factory::terms( $wpdb, null, $checkpoint, $unsupported ) )
				->replace_member( $term_group, $source_tt, $term_source->term_id, 'category', 'en' );
			self::fail( 'Term replacement must stop at the injected checkpoint.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Nontransactional destination released.', $error->getMessage() );
		}

		self::assertSame( $posts_before + 2, $post_versions->get( 'posts' ) );
		self::assertSame( $terms_before + 2, $term_versions->get( 'terms' ) );
	}

	/**
	 * Exact-member fast paths invalidate when final verification is interrupted.
	 */
	public function test_nontransactional_fast_path_verification_failure_invalidates_posts_and_terms(): void {
		global $wpdb;

		$post_group = '92500000-0000-4000-8000-000000000001';
		$post_id    = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_id, 'en', $post_group );

		$term_group = '92500000-0000-4000-8000-000000000002';
		$term       = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_tt    = $this->term_taxonomy_id( $term->term_id, 'category' );
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $term_tt, $term->term_id, 'category', 'en', $term_group );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		$post_versions = new Cache_Versions();
		$term_versions = new Cache_Versions();
		$posts_before  = $post_versions->get( 'posts' );
		$terms_before  = $term_versions->get( 'terms' );
		$unsupported   = static fn(): bool => false;
		$post_failure  = static function ( string $name ) use ( $wpdb, $post_id ): void {
			if ( 'before_replace_verify' === $name ) {
				$wpdb->update( $wpdb->posts, array( 'language' => 'fr' ), array( 'ID' => $post_id ) );
			}
		};
		$term_failure  = static function ( string $name ) use ( $wpdb, $term ): void {
			if ( 'before_replace_verify' === $name ) {
				$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $term->term_id ) );
			}
		};

		try {
			( Explicit_Dependency_Test_Factory::posts( $wpdb, null, $post_failure, $unsupported ) )
				->replace_member( $post_group, $post_id, 'en' );
			self::fail( 'Post fast-path verification must reject the injected divergence.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}
		try {
			( Explicit_Dependency_Test_Factory::terms( $wpdb, null, $term_failure, $unsupported ) )
				->replace_member( $term_group, $term_tt, $term->term_id, 'category', 'en' );
			self::fail( 'Term fast-path verification must reject the injected divergence.' );
		} catch ( Repository_Conflict $error ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}

		self::assertSame( $posts_before + 1, $post_versions->get( 'posts' ) );
		self::assertSame( $terms_before + 1, $term_versions->get( 'terms' ) );
	}

	/**
	 * Insert, remove, and change interruptions retain conservative invalidation.
	 */
	public function test_nontransactional_partial_mutation_paths_invalidate_posts_and_terms(): void {
		global $wpdb;

		$unsupported   = static fn(): bool => false;
		$post_versions = new Cache_Versions();
		$term_versions = new Cache_Versions();
		$post_insert   = self::factory()->post->create();
		$before        = $post_versions->get( 'posts' );

		try {
			( Explicit_Dependency_Test_Factory::posts(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_inserted' === $name ) {
						throw new RuntimeException( 'Post membership inserted.' );
					}
				},
				$unsupported
			) )->insert_member( $post_insert, 'de' );
			self::fail( 'Post insertion must stop after membership persistence.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Post membership inserted.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $post_versions->get( 'posts' ) );

		$before = $post_versions->get( 'posts' );
		try {
			( Explicit_Dependency_Test_Factory::posts(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_deleted' === $name ) {
						throw new RuntimeException( 'Post membership deleted.' );
					}
				},
				$unsupported
			) )->remove_member_with_outcome( $post_insert );
			self::fail( 'Post removal must stop after membership deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Post membership deleted.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $post_versions->get( 'posts' ) );

		$post_change = self::factory()->post->create();
		( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_change, 'de' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		$before = $post_versions->get( 'posts' );
		try {
			( Explicit_Dependency_Test_Factory::posts(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_language_updated' === $name ) {
						throw new RuntimeException( 'Post membership language updated.' );
					}
				},
				$unsupported
			) )->change_language( $post_change, 'fr' );
			self::fail( 'Post language change must stop after membership update.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Post membership language updated.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $post_versions->get( 'posts' ) );

		$term_insert = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$insert_tt   = $this->term_taxonomy_id( $term_insert->term_id, 'category' );
		$before      = $term_versions->get( 'terms' );
		try {
			( Explicit_Dependency_Test_Factory::terms(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_inserted' === $name ) {
						throw new RuntimeException( 'Term membership inserted.' );
					}
				},
				$unsupported
			) )->insert_member( $insert_tt, $term_insert->term_id, 'category', 'de' );
			self::fail( 'Term insertion must stop after membership persistence.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Term membership inserted.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $term_versions->get( 'terms' ) );

		$before = $term_versions->get( 'terms' );
		try {
			( Explicit_Dependency_Test_Factory::terms(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_deleted' === $name ) {
						throw new RuntimeException( 'Term membership deleted.' );
					}
				},
				$unsupported
			) )->remove_member_with_outcome( $insert_tt );
			self::fail( 'Term removal must stop after membership deletion.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Term membership deleted.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $term_versions->get( 'terms' ) );

		$term_change = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$change_tt   = $this->term_taxonomy_id( $term_change->term_id, 'category' );
		( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
			->insert_member( $change_tt, $term_change->term_id, 'category', 'de' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		$before = $term_versions->get( 'terms' );
		try {
			( Explicit_Dependency_Test_Factory::terms(
				$wpdb,
				null,
				static function ( string $name ): void {
					if ( 'membership_language_updated' === $name ) {
						throw new RuntimeException( 'Term membership language updated.' );
					}
				},
				$unsupported
			) )->change_language( $change_tt, 'fr' );
			self::fail( 'Term language change must stop after membership update.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Term membership language updated.', $error->getMessage() );
		}
		self::assertSame( $before + 1, $term_versions->get( 'terms' ) );
	}

	/**
	 * Repository-owned source transactions publish only their committed phase.
	 */
	public function test_repository_owned_partial_source_preparation_invalidates_posts_and_terms(): void {
		global $wpdb;

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );

		try {
			$post_group  = '93000000-0000-4000-8000-000000000001';
			$post_target = self::factory()->post->create();
			$post_source = self::factory()->post->create();
			( Explicit_Dependency_Test_Factory::posts( $wpdb ) )->insert_member( $post_target, 'en', $post_group );

			$term_group  = '93000000-0000-4000-8000-000000000002';
			$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
			$target_tt   = $this->term_taxonomy_id( $term_target->term_id, 'category' );
			$source_tt   = $this->term_taxonomy_id( $term_source->term_id, 'category' );
			( Explicit_Dependency_Test_Factory::terms( $wpdb ) )
				->insert_member( $target_tt, $term_target->term_id, 'category', 'en', $term_group );

			$post_versions = new Cache_Versions();
			$term_versions = new Cache_Versions();
			$posts_before  = $post_versions->get( 'posts' );
			$terms_before  = $term_versions->get( 'terms' );
			$checkpoint    = static function ( string $name ): void {
				if ( 'destination_released' === $name ) {
					throw new RuntimeException( 'Owned destination rolled back.' );
				}
			};

			try {
				( Explicit_Dependency_Test_Factory::posts( $wpdb, null, $checkpoint ) )
					->replace_member( $post_group, $post_source, 'en' );
				self::fail( 'Post replacement must stop at the injected checkpoint.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Owned destination rolled back.', $error->getMessage() );
			}
			try {
				( Explicit_Dependency_Test_Factory::terms( $wpdb, null, $checkpoint ) )
					->replace_member( $term_group, $source_tt, $term_source->term_id, 'category', 'en' );
				self::fail( 'Term replacement must stop at the injected checkpoint.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Owned destination rolled back.', $error->getMessage() );
			}

			self::assertSame( $posts_before + 1, $post_versions->get( 'posts' ) );
			self::assertSame( $terms_before + 1, $term_versions->get( 'terms' ) );
		} finally {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
			foreach ( array( $post_target ?? 0, $post_source ?? 0 ) as $post_id ) {
				if ( 0 < $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
			foreach ( array( $term_target ?? null, $term_source ?? null ) as $term ) {
				if ( $term instanceof WP_Term ) {
					wp_delete_term( $term->term_id, 'category' );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/**
	 * Deferred epochs are isolated by wpdb connection and explicit completion.
	 */
	public function test_deferred_completion_is_connection_and_epoch_scoped(): void {
		global $wpdb;

		$second = $this->new_wpdb_connection();
		$wpdb->query( 'COMMIT' );
		$first_commits  = 0;
		$first_cleanups = 0;
		$second_commits = 0;
		$second_cleanups = 0;

		try {
			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'START TRANSACTION' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$wpdb,
				'cache:posts',
				static function () use ( &$first_commits ): void {
					++$first_commits;
				},
				static function () use ( &$first_cleanups ): void {
					++$first_cleanups;
				}
			);
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$second,
				'cache:posts',
				static function () use ( &$second_commits ): void {
					++$second_commits;
				},
				static function () use ( &$second_cleanups ): void {
					++$second_cleanups;
				}
			);

			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame( 1, $first_commits );
			self::assertSame( 1, $first_cleanups );
			self::assertSame( 0, $second_commits );
			self::assertSame( 0, $second_cleanups );
			self::assertSame( 1, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $second ) );

			$second->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $second );
			self::assertSame( 0, $second_commits );
			self::assertSame( 1, $second_cleanups );

			$wpdb->query( 'START TRANSACTION' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$wpdb,
				'cache:posts',
				static function () use ( &$first_commits ): void {
					++$first_commits;
				},
				static function () use ( &$first_cleanups ): void {
					++$first_cleanups;
				}
			);
			$wpdb->query( 'ROLLBACK' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( 1, $first_commits );
			self::assertSame( 2, $first_cleanups );

			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'START TRANSACTION' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$wpdb,
				'shutdown:posts',
				static function () use ( &$first_commits ): void {
					++$first_commits;
				},
				static function () use ( &$first_cleanups ): void {
					++$first_cleanups;
				}
			);
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$wpdb,
				'shutdown:posts',
				static function () use ( &$first_commits ): void {
					$first_commits += 100;
				}
			);
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
				$second,
				'shutdown:terms',
				static function () use ( &$second_commits ): void {
					++$second_commits;
				},
				static function () use ( &$second_cleanups ): void {
					++$second_cleanups;
				}
			);
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
			self::assertSame( 2, $first_commits );
			self::assertSame( 3, $first_cleanups );
			self::assertSame( 1, $second_commits );
			self::assertSame( 2, $second_cleanups );
			self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
			self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $second ) );
		} finally {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $second );
			$wpdb->query( 'ROLLBACK' );
			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'ROLLBACK' );
			$second->close();
		}
	}

	public function test_deferred_commit_failure_blocks_later_publications_but_runs_every_cleanup(): void {
		global $wpdb;

		$published = array();
		$cleaned   = array();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'state',
			static function () use ( &$published ): void {
				$published[] = 'state';
				throw new RuntimeException( 'state persistence failed' );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'state';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'event',
			static function () use ( &$published ): void {
				$published[] = 'event';
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'event';
			}
		);

		$wpdb->query( 'COMMIT' );
		try {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::fail( 'The first failed commit callback must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'state persistence failed', $error->getMessage() );
		}

		self::assertSame( array( 'state' ), $published );
		self::assertSame( array( 'state', 'event' ), $cleaned );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_semantic_commit_failure_still_runs_later_mandatory_callbacks_and_every_cleanup(): void {
		global $wpdb;

		$published = array();
		$cleaned   = array();
		$cache_key = 'pwmlang_deferred_cache_' . wp_generate_uuid4();
		delete_option( $cache_key );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
			$wpdb,
			'cache-a',
			static function () use ( &$published ): void {
				$published[] = 'cache-a';
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'cache-a';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'semantic-a',
			static function () use ( &$published ): void {
				$published[] = 'semantic-a';
				throw new RuntimeException( 'listener failed' );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'semantic-a';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
			$wpdb,
			'cache-b',
			static function () use ( &$published, $cache_key ): void {
				$published[] = 'cache-b';
				update_option( $cache_key, 'visible', false );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'cache-b';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'semantic-b',
			static function () use ( &$published ): void {
				$published[] = 'semantic-b';
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'semantic-b';
			}
		);

		$wpdb->query( 'COMMIT' );
		try {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::fail( 'The failed semantic callback must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'listener failed', $error->getMessage() );
		}

		self::assertSame( array( 'cache-a', 'semantic-a', 'cache-b' ), $published );
		self::assertSame( 'visible', get_option( $cache_key ) );
		self::assertSame( array( 'cache-a', 'semantic-a', 'cache-b', 'semantic-b' ), $cleaned );
		self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		delete_option( $cache_key );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_confirmed_durability_runs_after_semantic_failure_and_suppresses_later_event(): void {
		global $wpdb;

		$durability_key = 'pwmlang_durability_' . wp_generate_uuid4();
		$events         = array();
		$cleaned        = array();
		delete_option( $durability_key );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'semantic-listener',
			static function () use ( &$events ): void {
				$events[] = 'listener';
				throw new RuntimeException( 'listener failed' );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'listener';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_durability_after_commit(
			$wpdb,
			'durable-state',
			static function () use ( $durability_key ): void {
				update_option( $durability_key, 'persisted', false );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'durability';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'later-event',
			static function () use ( &$events ): void {
				$events[] = 'later';
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'later';
			}
		);

		$wpdb->query( 'COMMIT' );
		try {
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::fail( 'The failed semantic callback must be reported.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'listener failed', $error->getMessage() );
		}

		self::assertSame( 'persisted', get_option( $durability_key ) );
		self::assertSame( array( 'listener' ), $events );
		self::assertSame( array( 'listener', 'durability', 'later' ), $cleaned );
		delete_option( $durability_key );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_unknown_outcome_discards_durability_and_semantics_but_runs_unknown_safe_cache(): void {
		global $wpdb;

		$durability_key = 'pwmlang_unknown_durability_' . wp_generate_uuid4();
		$cache_key      = 'pwmlang_unknown_cache_' . wp_generate_uuid4();
		$events         = array();
		$cleaned        = array();
		delete_option( $durability_key );
		delete_option( $cache_key );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_durability_after_commit(
			$wpdb,
			'durable-state',
			static function () use ( $durability_key ): void {
				update_option( $durability_key, 'wrong', false );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'durability';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
			$wpdb,
			'cache',
			static function () use ( $cache_key ): void {
				update_option( $cache_key, 'visible', false );
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'cache';
			}
		);
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
			$wpdb,
			'event',
			static function () use ( &$events ): void {
				$events[] = 'wrong';
			},
			static function () use ( &$cleaned ): void {
				$cleaned[] = 'event';
			}
		);

		\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
		$wpdb->query( 'ROLLBACK' );

		self::assertFalse( get_option( $durability_key, false ) );
		self::assertSame( 'visible', get_option( $cache_key ) );
		self::assertSame( array(), $events );
		self::assertSame( array( 'durability', 'cache', 'event' ), $cleaned );
		delete_option( $durability_key );
		delete_option( $cache_key );
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * A second connection waits for an uncommitted group and sees its taxonomy.
	 */
	public function test_uncommitted_group_is_visible_to_serialized_second_connection(): void {
		global $wpdb;

		self::assertTrue( class_exists( mysqli::class ), 'The integration image must provide mysqli.' );
		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );

		$group_id    = '80000000-0000-4000-8000-000000000001';
		$table       = $wpdb->prefix . 'pwmlang_term_translations';
		$term_id     = 900000001;
		$ttid        = 900000001;
		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-concurrency-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );
		$connection = $this->new_mysqli_connection();
		$lock_name  = PressWOW\MultiLanguage\Database\Group_Lock::name( $group_id );
		$process    = null;

		try {
			// This test owns and cleans its independent rows; release WP_UnitTestCase's
			// gap locks before establishing the two explicit transactions.
			$wpdb->query( 'COMMIT' );
			$connection->query( "DELETE FROM {$table} WHERE group_id = '{$group_id}'" );
			$connection->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = {$ttid}" );
			$connection->query( "DELETE FROM {$wpdb->terms} WHERE term_id = {$term_id}" );
			$connection->query(
				"INSERT INTO {$wpdb->terms} (term_id, name, slug, term_group, language)
				VALUES ({$term_id}, 'Concurrency source', 'pwmlang-concurrency-source', 0, NULL)"
			);
			$connection->query(
				"INSERT INTO {$wpdb->term_taxonomy}
				(term_taxonomy_id, term_id, taxonomy, description, parent, count)
				VALUES ({$ttid}, {$term_id}, 'post_tag', '', 0, 0)"
			);
			$connection->query( 'START TRANSACTION' );
			$statement = $connection->prepare( 'SELECT GET_LOCK(?, 2)' );
			$statement->bind_param( 's', $lock_name );
			$statement->execute();
			$statement->close();
			$connection->query(
				"INSERT INTO {$table}
				(group_id, term_taxonomy_id, term_id, taxonomy, language, created_at)
				VALUES ('{$group_id}', 900000002, 900000002, 'category', 'de', UTC_TIMESTAMP())"
			);
			$command = array(
				...pwmlang_php_worker_prefix(),
				dirname( __DIR__, 3 ) . '/helpers/concurrent-term-group-worker.php',
				ABSPATH,
				dirname( __DIR__, 4 ),
				DB_HOST,
				DB_USER,
				DB_PASSWORD,
				DB_NAME,
				$wpdb->prefix,
				$group_id,
				(string) $ttid,
				$ready_file,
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

			$this->wait_for_file( $ready_file, $process, $pipes );
			$ready = json_decode( (string) file_get_contents( $ready_file ), true, 512, JSON_THROW_ON_ERROR );
			$this->wait_for_process_state( $connection, (int) $ready['connection_id'], 'User lock' );
			self::assertFileDoesNotExist( $result_file, 'A worker waiting on the named lock cannot have a result yet.' );
			$connection->query( 'COMMIT' );
			$statement = $connection->prepare( 'SELECT RELEASE_LOCK(?)' );
			$statement->bind_param( 's', $lock_name );
			$statement->execute();
			$statement->close();
			$this->wait_for_process( $process, $pipes );
			$process = null;

			$outcome = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertTrue( $outcome['conflict'], wp_json_encode( $outcome ) );
			self::assertSame( 'category', $outcome['rows'][0]['taxonomy'] );
			self::assertSame(
				1,
				(int) $connection->query( "SELECT COUNT(*) AS total FROM {$table} WHERE group_id = '{$group_id}'" )
					->fetch_assoc()['total']
			);
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			$connection->query( 'ROLLBACK' );
			$connection->query( "DELETE FROM {$table} WHERE group_id = '{$group_id}'" );
			$connection->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = {$ttid}" );
			$connection->query( "DELETE FROM {$wpdb->terms} WHERE term_id = {$term_id}" );
			$connection->close();
			if ( file_exists( $ready_file ) ) {
				unlink( $ready_file );
			}
			if ( file_exists( $result_file ) ) {
				unlink( $result_file );
			}
		}
	}

	/**
	 * Incompatible generic core columns fail without claiming the schema version.
	 */
	public function test_incompatible_preexisting_core_language_column_fails_safely(): void {
		global $wpdb;

		delete_option( Schema::VERSION_OPTION );
		$wpdb->query( "ALTER TABLE {$wpdb->comments} MODIFY language VARCHAR(8) NULL" );
		$caught = false;

		try {
			( Explicit_Dependency_Test_Factory::schema( $wpdb ) )->install();
		} catch ( RuntimeException $error ) {
			$caught = true;
			self::assertFalse( get_option( Schema::VERSION_OPTION, false ) );
			self::assertStringContainsString( 'incompatible', $error->getMessage() );
		} finally {
			$wpdb->query(
				"ALTER TABLE {$wpdb->comments}
				MODIFY language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL"
			);
			delete_option( Schema::VERSION_OPTION );
			( Explicit_Dependency_Test_Factory::schema( $wpdb ) )->install();
		}

		self::assertTrue( $caught );
	}

	/**
	 * A non-null direct language default is incompatible and is never versioned.
	 */
	public function test_preexisting_core_language_default_must_be_null(): void {
		global $wpdb;

		delete_option( Schema::VERSION_OPTION );
		$wpdb->query(
			"ALTER TABLE {$wpdb->comments}
			MODIFY language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT 'en'"
		);
		$caught = false;

		try {
			( Explicit_Dependency_Test_Factory::schema( $wpdb ) )->install();
		} catch ( RuntimeException $error ) {
			$caught = true;
			self::assertFalse( get_option( Schema::VERSION_OPTION, false ) );
			self::assertStringContainsString( 'incompatible', $error->getMessage() );
		} finally {
			$wpdb->query(
				"ALTER TABLE {$wpdb->comments}
				MODIFY language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL"
			);
			delete_option( Schema::VERSION_OPTION );
			( Explicit_Dependency_Test_Factory::schema( $wpdb ) )->install();
		}

		self::assertTrue( $caught );
	}

	/**
	 * Wrong plugin-prefixed index definitions are repaired before versioning.
	 */
	public function test_wrong_plugin_index_is_rebuilt_exactly(): void {
		global $wpdb;

		delete_option( Schema::VERSION_OPTION );
		$wpdb->query( "ALTER TABLE {$wpdb->posts} DROP INDEX pwmlang_language" );
		$wpdb->query( "ALTER TABLE {$wpdb->posts} ADD UNIQUE INDEX pwmlang_language (language, ID)" );

		( Explicit_Dependency_Test_Factory::schema( $wpdb ) )->install();

		$metadata = $this->index_metadata( $wpdb->posts );
		self::assertSame( array( 'language' ), $metadata['pwmlang_language']['columns'] );
		self::assertFalse( $metadata['pwmlang_language']['unique'] );
		self::assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
	}

	/**
	 * Transaction control failures are surfaced rather than treated as rollback guarantees.
	 */
	public function test_transaction_control_query_failures_are_explicit(): void {
		global $wpdb;

		$transaction = new Transaction(
			$wpdb,
			array( $wpdb->posts ),
			static fn(): bool => false
		);
		$filter      = static function ( string $query ): string {
			return 'START TRANSACTION' === $query ? 'INVALID START TRANSACTION' : $query;
		};
		add_filter( 'query', $filter );

		try {
			$this->expectException( RuntimeException::class );
			$transaction->run( static fn(): string => 'unreachable' );
		} finally {
			remove_filter( 'query', $filter );
		}
	}

	/**
	 * Commit failure is reported and does not silently claim persistence.
	 */
	public function test_transaction_commit_failure_is_explicit(): void {
		global $wpdb;

		$transaction = new Transaction( $wpdb, array( $wpdb->posts ), static fn(): bool => false );
		$filter      = static function ( string $query ): string {
			return 'COMMIT' === $query ? 'INVALID COMMIT' : $query;
		};
		add_filter( 'query', $filter );

		try {
			$transaction->run( static fn(): string => 'completed-operation' );
			self::fail( 'A failed commit must not be reported as success.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'commit', $error->getMessage() );
		} finally {
			remove_filter( 'query', $filter );
			$wpdb->query( 'ROLLBACK' );
		}
	}

	/**
	 * Rollback failure preserves the original error as unknown persisted state.
	 */
	public function test_transaction_rollback_failure_is_explicit(): void {
		global $wpdb;

		$transaction = new Transaction( $wpdb, array( $wpdb->posts ), static fn(): bool => false );
		$events      = array();
		$filter      = static function ( string $query ): string {
			return 'ROLLBACK' === $query ? 'INVALID ROLLBACK' : $query;
		};
		add_filter( 'query', $filter );

		try {
			$transaction->run(
				static function () use ( $wpdb, &$events ): void {
					\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_after_transaction(
						$wpdb,
						'unknown-cache',
						static function () use ( &$events ): void {
							$events[] = 'cache';
						}
					);
					\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_durability_after_commit(
						$wpdb,
						'unknown-durability',
						static function () use ( &$events ): void {
							$events[] = 'durability';
						}
					);
					\PressWOW\MultiLanguage\Database\After_Commit_Publications::defer_semantic_after_commit(
						$wpdb,
						'unknown-semantic',
						static function () use ( &$events ): void {
							$events[] = 'semantic';
						}
					);
					throw new DomainException( 'Original operation failure.' );
				}
			);
			self::fail( 'A failed rollback must not be reported as success.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'rollback', $error->getMessage() );
			self::assertInstanceOf( DomainException::class, $error->getPrevious() );
			self::assertSame( 3, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
		} finally {
			remove_filter( 'query', $filter );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
			self::assertSame( array( 'cache' ), $events );
			self::assertSame( 0, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_deferred( $wpdb ) );
			$wpdb->query( 'ROLLBACK' );
		}
	}

	/**
	 * Return columns keyed by field.
	 *
	 * @param string $table Fixed installed table name.
	 * @return array<string, object>
	 */
	private function columns( string $table ): array {
		global $wpdb;

		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", OBJECT_K );
		self::assertIsArray( $columns );

		return $columns;
	}

	/**
	 * Return ordered index columns keyed by index name.
	 *
	 * @param string $table Fixed installed table name.
	 * @return array<string, array<int, string>>
	 */
	private function indexes( string $table ): array {
		global $wpdb;

		$rows    = $wpdb->get_results( "SHOW INDEX FROM `{$table}`" );
		$indexes = array();

		foreach ( $rows as $row ) {
			$indexes[ $row->Key_name ][ (int) $row->Seq_in_index ] = $row->Column_name;
		}

		foreach ( $indexes as &$index_columns ) {
			ksort( $index_columns );
			$index_columns = array_values( $index_columns );
		}
		unset( $index_columns );

		return $indexes;
	}

	/**
	 * Return index columns and uniqueness keyed by index name.
	 *
	 * @param string $table Fixed installed table.
	 * @return array<string, array{columns: array<int, string>, unique: bool}>
	 */
	private function index_metadata( string $table ): array {
		global $wpdb;

		$rows     = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$metadata = array();

		foreach ( $rows as $row ) {
			$name = (string) $row['Key_name'];
			$metadata[ $name ]['columns'][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
			$metadata[ $name ]['unique']                                = 0 === (int) $row['Non_unique'];
		}

		foreach ( $metadata as &$index ) {
			ksort( $index['columns'] );
			$index['columns'] = array_values( $index['columns'] );
		}
		unset( $index );

		return $metadata;
	}

	/**
	 * Resolve one term-taxonomy identifier.
	 */
	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$term_id,
				$taxonomy
			)
		);
	}

	/**
	 * Read a post language without consulting a pre-commit object cache.
	 */
	private function direct_post_language( int $post_id ): ?string {
		global $wpdb;

		$language = $wpdb->get_var(
			$wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $post_id )
		);

		return is_string( $language ) ? $language : null;
	}

	/**
	 * Open a database connection independent from WordPress's test transaction.
	 */
	private function new_mysqli_connection(): mysqli {
		$host = DB_HOST;
		$port = 3306;

		if ( preg_match( '/^(.+):([0-9]+)$/', DB_HOST, $matches ) ) {
			$host = $matches[1];
			$port = (int) $matches[2];
		}

		$connection = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port );
		$connection->query( 'SET SESSION innodb_lock_wait_timeout = 3' );

		return $connection;
	}

	/**
	 * Open an independent WordPress database connection.
	 */
	private function new_wpdb_connection(): wpdb {
		global $wpdb;

		$connection = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( $wpdb->prefix );

		return $connection;
	}

	/**
	 * Let a second connection own the group while changing its language slot.
	 */
	private function race_language_change_against_unconfirmed_replace(
		string $object_type,
		int $object_id,
		callable $replace
	): void {
		global $wpdb;

		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-language-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-language-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-language-change-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$object_type,
			(string) $object_id,
			'en',
			$ready_file,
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
			$this->wait_for_file( $ready_file, $process, $pipes );
			try {
				$replace();
				self::fail( 'The serialized language change must occupy the unconfirmed destination slot.' );
			} catch ( Repository_Conflict $error ) {
				self::assertTrue( $error->is_occupied_language() );
			}
			$this->wait_for_process( $process, $pipes );
			$process = null;
			$outcome = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertTrue( $outcome['changed'], wp_json_encode( $outcome ) );
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
		}
	}

	/**
	 * Let a second connection remove the selected source before an anchored write.
	 */
	private function race_source_removal_against_anchored_write(
		string $object_type,
		int $source_object_id,
		bool $delete_core,
		callable $write
	): void {
		global $wpdb;

		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-source-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-source-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-source-removal-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$object_type,
			(string) $source_object_id,
			$delete_core ? '1' : '0',
			$ready_file,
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
			$this->wait_for_file( $ready_file, $process, $pipes );
			try {
				$write();
				self::fail( 'An anchored write must reject a source removed by the serialized winner.' );
			} catch ( Repository_Conflict $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
			$this->wait_for_process( $process, $pipes );
			$process = null;
			$outcome = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertTrue( $outcome['removed'], wp_json_encode( $outcome ) );
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'SET autocommit = 0' );
		}
	}

	/**
	 * Race one replacement against a direct move on a second database connection.
	 *
	 * @param callable(Closure): \PressWOW\MultiLanguage\Database\Repository_Mutation $replace Replacement callback.
	 * @return array{worker: array<string, mixed>, unlinked_object_id: int}
	 */
	private function replace_while_concurrently_moving_destination(
		string $object_type,
		int $destination_object_id,
		callable $replace
	): array {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );

		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-move-ready-' );
		$signal_file = tempnam( sys_get_temp_dir(), 'pwmlang-move-signal-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-move-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $signal_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $signal_file );
		unlink( $result_file );

		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-membership-move-worker.php',
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$object_type,
			(string) $destination_object_id,
			'90000000-0000-4000-8000-000000000001',
			$ready_file,
			$signal_file,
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
			$this->wait_for_file( $ready_file, $process, $pipes );
			$mutation = $replace(
				static function ( string $checkpoint ) use ( $signal_file, $result_file ): void {
					if ( 'destination_locked' !== $checkpoint ) {
						return;
					}

					file_put_contents( $signal_file, 'move' );
					$deadline = microtime( true ) + 0.5;
					while ( ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
						usleep( 20000 );
					}
				}
			);
			$this->wait_for_process( $process, $pipes );
			$process = null;
			$worker  = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $worker, wp_json_encode( $worker ) );
			self::assertCount( 1, $mutation->unlinked );

			return array(
				'worker'             => $worker,
				'unlinked_object_id' => $mutation->unlinked[0]['object_id'],
			);
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $signal_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
		}
	}

	/**
	 * Wait at most five seconds for the concurrency worker.
	 *
	 * @param resource                       $process Worker process.
	 * @param array<int, resource>           $pipes   Worker streams.
	 */
	private function wait_for_process( $process, array $pipes ): void {
		$deadline = microtime( true ) + 5.0;
		$status   = proc_get_status( $process );

		while ( $status['running'] && microtime( true ) < $deadline ) {
			usleep( 50000 );
			$status = proc_get_status( $process );
		}

		if ( $status['running'] ) {
			proc_terminate( $process, 9 );
			proc_close( $process );
			self::fail( 'The concurrent database worker exceeded its five-second deadline.' );
		}

		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
		self::assertSame( 0, $status['exitcode'], "Worker failed.\n{$stdout}\n{$stderr}" );
	}

	/**
	 * Wait for the worker's explicit ready handshake.
	 *
	 * @param resource             $process Worker process.
	 * @param array<int, resource> $pipes   Worker streams.
	 */
	private function wait_for_file( string $file, $process, array $pipes ): void {
		$deadline = microtime( true ) + 5.0;

		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			if ( ! proc_get_status( $process )['running'] ) {
				$stdout = stream_get_contents( $pipes[1] );
				$stderr = stream_get_contents( $pipes[2] );
				self::fail( "Worker exited before readiness.\n{$stdout}\n{$stderr}" );
			}
			usleep( 20000 );
		}

		self::assertFileExists( $file, 'Worker readiness exceeded its five-second deadline.' );
	}

	/**
	 * Wait until MySQL confirms that the worker is blocked on the named lock.
	 */
	private function wait_for_process_state( mysqli $connection, int $connection_id, string $expected_state ): void {
		$deadline = microtime( true ) + 5.0;
		$state    = null;

		while ( $expected_state !== $state && microtime( true ) < $deadline ) {
			$result = $connection->query(
				"SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = {$connection_id}"
			);
			$row    = $result->fetch_assoc();
			$state  = $row['STATE'] ?? null;
			usleep( 20000 );
		}

		self::assertSame( $expected_state, $state, 'MySQL never observed the worker waiting on the named lock.' );
	}
}
