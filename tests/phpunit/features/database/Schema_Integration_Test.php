<?php
/**
 * Database schema and repository integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Comment_Language_Reader;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Language_Availability;

final class Schema_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
	}

	public function test_activation_installs_exact_core_extensions(): void {
		global $wpdb;
		$expected = array(
			$wpdb->posts    => array( 'pwmlang_type_language_status_date', array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ) ),
			$wpdb->terms    => array( 'pwmlang_language_slug', array( 'language', 'slug' ) ),
			$wpdb->comments => array( 'pwmlang_language_approved_date', array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ) ),
		);
		foreach ( $expected as $table => list( $index, $cols ) ) {
			$columns = $this->columns( $table );
			self::assertArrayHasKey( 'language', $columns );
			self::assertSame( array( 'char(2)', 'YES', 'ascii_bin' ), array( strtolower( $columns['language']->Type ), $columns['language']->Null, strtolower( $columns['language']->Collation ) ) );
			self::assertSame( $cols, $this->index_metadata( $table )[ $index ]['columns'] ?? null );
		}
		self::assertArrayHasKey( 'pwmlang_language', $this->index_metadata( $wpdb->posts ) );
	}

	public function test_activation_installs_exact_membership_tables(): void {
		global $wpdb;
		$tables = array(
			$wpdb->prefix . 'pwmlang_post_translations' => array( 'post_id', array( 'PRIMARY', 'post_id', 'group_language', 'group_id', 'language_post' ) ),
			$wpdb->prefix . 'pwmlang_term_translations' => array( 'term_taxonomy_id', array( 'PRIMARY', 'term_taxonomy_id', 'group_language', 'group_id', 'taxonomy_language', 'term_id' ) ),
		);
		foreach ( $tables as $table => list( $object_col, $expected_indexes ) ) {
			$columns  = $this->columns( $table );
			$metadata = $this->index_metadata( $table );
			self::assertSame( array( 'char(36)', 'NO', 'ascii_bin' ), array( strtolower( $columns['group_id']->Type ), $columns['group_id']->Null, strtolower( $columns['group_id']->Collation ) ) );
			self::assertSame( array( 'char(2)', 'NO', 'ascii_bin' ), array( strtolower( $columns['language']->Type ), $columns['language']->Null, strtolower( $columns['language']->Collation ) ) );
			self::assertSame( $expected_indexes, array_keys( $metadata ) );
			self::assertSame( array( array( 'group_id', 'language' ), array( $object_col ) ), array( $metadata['group_language']['columns'], $metadata[ $object_col ]['columns'] ) );
			foreach ( $expected_indexes as $index ) {
				self::assertSame( in_array( $index, array( 'PRIMARY', $object_col, 'group_language' ), true ), $metadata[ $index ]['unique'] );
			}
		}

		$ref_table   = $wpdb->prefix . 'pwmlang_attachment_file_references';
		$ref_columns = $this->columns( $ref_table );
		$ref_meta    = $this->index_metadata( $ref_table );
		self::assertSame( array( 'attachment_id', 'path_hash', 'path' ), array_keys( $ref_columns ) );
		self::assertSame( array( 'char(64)', 'ascii_bin' ), array( strtolower( $ref_columns['path_hash']->Type ), strtolower( $ref_columns['path_hash']->Collation ) ) );
		self::assertSame( array( array( 'attachment_id', 'path_hash' ), array( 'path_hash' ) ), array( $ref_meta['PRIMARY']['columns'], $ref_meta['path_hash']['columns'] ) );
	}

	public function test_foundation_readers_preserve_sentinels_batches_and_taxonomy_boundaries(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$term    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$comment = self::factory()->comment->create_and_get( array( 'comment_post_ID' => $post_id ) );
		self::assertInstanceOf( WP_Term::class, $term );
		self::assertInstanceOf( WP_Comment::class, $comment );
		$this->set_post_language( $post_id, 'de' );
		$this->set_term_language( $term->term_id, 'category', 'fr' );
		$wpdb->update( $wpdb->comments, array( 'language' => 'it' ), array( 'comment_ID' => $comment->comment_ID ) );

		$readers = array(
			array( new Post_Language_Reader( $wpdb ), $post_id, 'de', array( 0, $post_id, $post_id, 987654321 ) ),
			array( new Term_Language_Reader( $wpdb ), (int) $term->term_id, 'fr', array( $term->term_id, 987654321 ) ),
			array( new Comment_Language_Reader( $wpdb ), (int) $comment->comment_ID, 'it', array( $comment->comment_ID, 987654321 ) ),
		);
		self::assertSame( '', $readers[0][0]->language( 0 ) );
		foreach ( $readers as list( $reader, $id, $expected, $batch ) ) {
			self::assertSame( $expected, $reader->language( $id ) );
			self::assertSame( array_combine( array( $id, 987654321 ), array( $expected, '' ) ), $reader->languages( $batch ) );
		}

		$identities = new Term_Identity_Reader( $wpdb );
		self::assertSame( array( (int) $term->term_taxonomy_id, 0, (int) $term->term_id, 0 ), array( $identities->taxonomy_id( (int) $term->term_id, 'category' ), $identities->taxonomy_id( (int) $term->term_id, 'post_tag' ), $identities->term_id( (int) $term->term_taxonomy_id, 'category' ), $identities->term_id( (int) $term->term_taxonomy_id, 'post_tag' ) ) );
	}

	public function test_translation_group_read_model_separates_post_and_public_term_maps(): void {
		global $wpdb;
		$post_source = self::factory()->post->create();
		$post_target = self::factory()->post->create();
		$post_map    = array_combine( array( 'de', 'fr' ), array( $post_source, $post_target ) );
		$this->seed_post_group( $post_map );

		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term_source );
		self::assertInstanceOf( WP_Term::class, $term_target );
		$term_map = array_combine( array( 'de', 'fr' ), array( (int) $term_source->term_id, (int) $term_target->term_id ) );
		$this->seed_term_group( 'category', $term_map );

		$read_model = new Translation_Group_Read_Model( $wpdb, new Language_Availability( Explicit_Dependency_Test_Factory::settings( $wpdb ) ), new Term_Identity_Reader( $wpdb ) );
		self::assertSame( $post_map, $read_model->post_translations( $post_source ) );
		self::assertSame( array_combine( array( $post_source, $post_target, 987654321 ), array( $post_map, $post_map, array() ) ), $read_model->post_translation_maps( array( $post_source, $post_target, 987654321 ) ) );
		self::assertSame( $term_map, $read_model->term_translations( (int) $term_source->term_taxonomy_id ) );
		self::assertSame( array_combine( array( (int) $term_source->term_taxonomy_id, (int) $term_target->term_taxonomy_id, 987654321 ), array( $term_map, $term_map, array() ) ), $read_model->term_translation_maps( array( $term_source->term_taxonomy_id, $term_target->term_taxonomy_id, 987654321 ) ) );
	}

	public function test_shared_membership_store_supports_post_and_term_tables(): void {
		global $wpdb;
		$post_id    = self::factory()->post->create();
		$post_group = Explicit_Dependency_Test_Factory::posts( $wpdb )->insert_member( $post_id, 'de' );
		$post_store = Explicit_Dependency_Test_Factory::group_store( $wpdb, $this->translation_table( 'post' ), 'post_id', 'post_id' );
		self::assertSame( $post_group, $post_store->find_by_object( $post_id )['group_id'] );
		self::assertSame( $post_id, (int) $post_store->find_by_object_for_update( $post_id, 'post lock failed' )['post_id'] );
		self::assertSame( $post_id, (int) $post_store->find_group_for_update( $post_group, 'group lock failed' )[0]['post_id'] );

		$term       = $this->create_object( 'term' );
		$term_group = Explicit_Dependency_Test_Factory::terms( $wpdb )->insert_member( $term['object_id'], $term['resource_id'], 'category', 'en' );
		$term_store = Explicit_Dependency_Test_Factory::group_store( $wpdb, $this->translation_table( 'term' ), 'term_taxonomy_id', 'term_taxonomy_id' );
		$term_row   = $term_store->find_by_object_for_update( $term['object_id'], 'term lock failed' );
		self::assertSame( array( $term_group, 'category' ), array( $term_row['group_id'], $term_row['taxonomy'] ) );
		self::assertSame( $term['resource_id'], (int) $term_store->lock_destination( $term_group, 'en', 0 )['term_id'] );
	}

	public function test_shared_membership_store_coordinates_low_level_machinery(): void {
		global $wpdb;
		$uuid        = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$checkpoints = array();
		$store       = Explicit_Dependency_Test_Factory::group_store( $wpdb, $this->translation_table( 'post' ), 'post_id', 'post_id', static fn(): string => $uuid, $this->record_arg( $checkpoints ) );
		$attempts    = 0;
		$outcome     = $store->allocate_group(
			null,
			static function ( string $candidate, bool $must_be_new, bool $require_exact ) use ( &$attempts, $uuid ): ?Repository_Mutation {
				self::assertSame( array( $uuid, true, false ), array( $candidate, $must_be_new, $require_exact ) );

				return 5 === ++$attempts ? Repository_Mutation::none() : null;
			},
			'explicit failed',
			'exhausted'
		);
		self::assertInstanceOf( Repository_Mutation::class, $outcome );
		self::assertSame( array( 5, 'locked' ), array( $attempts, $store->with_group_lock( $uuid, static fn(): string => 'locked' ) ) );
		$store->checkpoint( 'membership_inserted' );
		self::assertSame( array( 'membership_inserted' ), $checkpoints );

		$cleaned = array();
		$record  = $this->record_arg( $cleaned );
		$this->assert_bumps_domain( 'posts', 1, static fn() => $store->invalidate( array( 7, 7, 8 ), 'posts', $record ) );
		self::assertSame( array( 7, 8 ), $cleaned );
		self::assertSame( 'shared write failed', $this->catch_throwable( Repository_Conflict::class, static fn() => $store->query_or_conflict( 'INSERT INTO missing_pwmlang_table VALUES (1)', 'shared write failed' ) )->getMessage() );
	}

	public function test_shared_membership_store_coordinates_membership_transitions(): void {
		global $wpdb;
		$group_id    = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$source_id   = self::factory()->post->create();
		$target_id   = self::factory()->post->create();
		$table       = $this->translation_table( 'post' );
		$transaction = new Transaction( $wpdb, array( $wpdb->posts, $table ) );
		$repository  = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$repository->insert_member( $source_id, 'de', $group_id );
		$repository->insert_member( $target_id, 'en', $group_id );
		$checkpoints = array();
		$store       = Explicit_Dependency_Test_Factory::group_store( $wpdb, $table, 'post_id', 'post_id', null, $this->record_arg( $checkpoints ) );
		$noop        = static fn(): Repository_Mutation => Repository_Mutation::none();

		self::assertSame( $group_id, $store->lock_expected_group( $source_id, $group_id, 'lock failed', 'group changed' )['group_id'] );
		self::assertTrue( $this->catch_throwable( Repository_Conflict::class, static fn() => $store->replace( $transaction, $source_id, $source_id, null, $group_id, 'en', false, null, $noop ) )->is_occupied_language() );

		$replacement = $store->replace( $transaction, $source_id, $source_id, null, $group_id, 'en', true, null, $noop );
		self::assertSame( array( $source_id, 'en', null ), array( $replacement->current['object_id'] ?? null, $store->find_by_object( $source_id )['language'] ?? null, $store->find_by_object( $target_id ) ) );

		$store->change_language( $transaction, $source_id, $source_id, null, 'fr' );
		self::assertSame( array( 'fr', 'fr' ), array( $store->find_by_object( $source_id )['language'] ?? null, $store->lock_expected_group( $source_id, $group_id, 'lock failed', 'group changed' )['language'] ) );

		self::assertNotSame( array(), $store->remove( $transaction, $source_id )->unlinked );
		self::assertNull( $store->find_by_object( $source_id ) );
		self::assertSame( array( 'source_ready', 'destination_locked', 'destination_released', 'before_replace_verify', 'group_locked', 'membership_language_updated', 'group_locked', 'membership_deleted' ), $checkpoints );
	}

	public function test_repeated_activation_is_idempotent_and_does_not_create_content_state(): void {
		global $wpdb;
		$schema_queries = array();
		$this->with_filter(
			'query',
			static function ( string $query ) use ( &$schema_queries ): string {
				if ( preg_match( '/^(?:ALTER|CREATE|DROP)\s+/i', ltrim( $query ) ) ) {
					$schema_queries[] = $query;
				}

				return $query;
			},
			static fn() => pwmlang_activate()
		);
		self::assertSame( array( Schema::VERSION, array(), false, 0, 0 ), array( get_option( Schema::VERSION_OPTION ), $schema_queries, get_option( 'pwmlang_settings', false ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_post_translations" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_term_translations" ) ) );
	}

	public function test_deactivation_and_uninstall_preserve_schema_and_data(): void {
		global $wpdb;
		$post       = $this->create_object( 'post' );
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$group_id   = $repository->insert_member( $post['object_id'], 'de' );
		$this->set_post_language( $post['object_id'], 'de' );
		update_option( 'pwmlang_settings', array( 'sentinel' => true ), false );

		pwmlang_deactivate();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core WordPress uninstall sentinel.
			define( 'WP_UNINSTALL_PLUGIN', true );
		}
		require dirname( __DIR__, 4 ) . '/uninstall.php';

		self::assertArrayHasKey( 'language', $this->columns( $wpdb->posts ) );
		self::assertSame( array( 'de', Schema::VERSION, $group_id, array( 'sentinel' => true ) ), array( $this->direct_object_language( 'post', $post ), get_option( Schema::VERSION_OPTION ), $repository->find_by_object( $post['object_id'] )['group_id'], get_option( 'pwmlang_settings' ) ) );
	}

	public function test_post_repository_enforces_normalized_group_invariants(): void {
		global $wpdb;
		$first_uuid  = '10000000-0000-4000-8000-000000000001';
		$second_uuid = '10000000-0000-4000-8000-000000000002';
		$post_one    = $this->create_object( 'post' );
		$post_two    = $this->create_object( 'post' );
		$first       = Explicit_Dependency_Test_Factory::posts( $wpdb, static fn(): string => $first_uuid );

		self::assertSame( $first_uuid, $first->insert_member( $post_one['object_id'], 'de' ) );
		self::assertSame( $first_uuid, $first->insert_member( $post_one['object_id'], 'de' ) );
		$this->update_direct_object_language( 'post', $post_one, 'fr' );
		self::assertSame( $first_uuid, $first->insert_member( $post_one['object_id'], 'de' ) );
		self::assertSame( 'de', $this->direct_object_language( 'post', $post_one ) );

		$attempts = array( $first_uuid, $second_uuid );
		$second   = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			static function () use ( &$attempts ): string {
				return (string) array_shift( $attempts );
			}
		);
		self::assertSame( $second_uuid, $second->insert_member( $post_two['object_id'], 'en' ) );
		self::assertSame( 'en', $this->direct_object_language( 'post', $post_two ) );
		self::assertCount( 1, $second->find_group( $second_uuid ) );
		self::assertNotSame( array(), $first->remove_member_with_outcome( $post_one['object_id'] )->unlinked );
		self::assertSame( array( array(), $second_uuid ), array( $first->find_group( $first_uuid ), $second->find_by_object( $post_two['object_id'] )['group_id'] ) );

		$post_three = $this->create_object( 'post' );
		$second->insert_member( $post_three['object_id'], 'de', $second_uuid );
		$second->replace_member( $second_uuid, $post_three['object_id'], 'fr' );
		self::assertSame( 'fr', $this->direct_object_language( 'post', $post_three ) );
		$second->change_language( $post_three['object_id'], 'it' );
		self::assertSame( array( 'it', 'it' ), array( $this->direct_object_language( 'post', $post_three ), $second->find_by_object( $post_three['object_id'] )['language'] ) );
		self::assertNotSame( array(), $second->remove_member_with_outcome( $post_three['object_id'] )->unlinked );
	}

	public function test_post_mutations_bump_cache_versions_and_exclude_revisions(): void {
		global $wpdb;
		$repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$post_id    = self::factory()->post->create();
		$this->assert_bumps_domain( 'posts', 0, static fn() => $repository->insert_member( $post_id, 'de' ) );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );

		$this->expectException( DomainException::class );
		$repository->insert_member( self::factory()->post->create( array_combine( array( 'post_type', 'post_parent' ), array( 'revision', $post_id ) ) ), 'de' );
	}

	public function test_term_repository_rejects_cross_taxonomy_groups_and_replaces(): void {
		global $wpdb;
		$uuid       = '20000000-0000-4000-8000-000000000001';
		$category   = $this->create_object( 'term', 'category' );
		$post_tag   = $this->create_object( 'term', 'post_tag' );
		$repository = Explicit_Dependency_Test_Factory::terms( $wpdb, static fn(): string => $uuid );

		self::assertSame( $uuid, $this->insert_member( 'term', $repository, $category, 'de' ) );
		$this->update_direct_object_language( 'term', $category, 'fr' );
		self::assertSame( $uuid, $this->insert_member( 'term', $repository, $category, 'de', $uuid ) );
		self::assertSame( 'de', $this->direct_object_language( 'term', $category ) );
		$repository->change_language( $category['object_id'], 'fr' );
		self::assertSame( 'fr', $repository->find_by_object( $category['object_id'] )['language'] );

		$this->catch_throwable( Repository_Conflict::class, fn() => $this->insert_member( 'term', $repository, $post_tag, 'en', $uuid ) );
		$this->update_direct_object_language( 'term', $post_tag, 'fr' );
		self::assertStringContainsString( 'taxonomies', $this->catch_throwable( Repository_Conflict::class, fn() => $this->replace_member( 'term', $repository, $uuid, $post_tag, 'en' ) )->getMessage() );
		self::assertSame( array( null, 'fr' ), array( $repository->find_by_object( $post_tag['object_id'] ), $this->direct_object_language( 'term', $post_tag ) ) );
	}

	public function test_term_remove_handles_race_and_missing_core_row(): void {
		global $wpdb;
		$term       = $this->create_object( 'term', 'category' );
		$table      = $this->translation_table( 'term' );
		$injected   = false;
		$repository = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $term, &$injected ): void {
				if ( 'before_remove_membership_lock' === $checkpoint && ! $injected ) {
					$injected = true;
					$wpdb->insert( $table, array_combine( array( 'group_id', 'term_taxonomy_id', 'term_id', 'taxonomy', 'language', 'created_at' ), array( '70000000-0000-4000-8000-000000000001', $term['object_id'], $term['resource_id'], 'category', 'de', current_time( 'mysql', true ) ) ) );
				}
			}
		);

		$this->assert_bumps_domain( 'terms', 0, static fn() => self::assertNotSame( array(), $repository->remove_member_with_outcome( $term['object_id'] )->unlinked ) );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertSame( array(), $repository->remove_member_with_outcome( $term['object_id'] )->unlinked );

		$this->insert_member( 'term', $repository, $term, 'de' );
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => $term['object_id'] ) );
		$this->assert_bumps_domain( 'terms', 0, static fn() => self::assertNotSame( array(), $repository->remove_member_with_outcome( $term['object_id'] )->unlinked ) );
	}

	/** @dataProvider object_kinds */
	public function test_replacement_is_retry_convergent_without_destination_first_deletion( string $kind ): void {
		$pair       = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '0001' ) );
		$repository = $this->repository( $kind );
		self::assertSame( 'Injected interruption.', $this->catch_throwable( RuntimeException::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $this->fail_at( 'destination_released', 'Injected interruption.' ) ), $pair['group_id'], $pair['source'], 'en' ) )->getMessage() );
		self::assertNotNull( $repository->find_by_object( $pair['source']['object_id'] ), 'Source must be durable before destination release.' );
		self::assertNull( $repository->find_by_object( $pair['target']['object_id'] ) );

		$this->replace_member( $kind, $repository, $pair['group_id'], $pair['source'], 'en' );
		self::assertSame( array( $pair['source']['object_id'], 'en' ), array( (int) $repository->find_group( $pair['group_id'] )[0][ $this->object_column( $kind ) ], $this->direct_object_language( $kind, $pair['source'] ) ) );
	}

	/** @dataProvider object_kinds */
	public function test_unconfirmed_replacement_does_not_prepare_ungrouped_source( string $kind ): void {
		$pair       = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '0010' ) );
		$repository = $this->repository( $kind );
		self::assertTrue( $this->catch_throwable( Repository_Conflict::class, fn() => $this->replace_member( $kind, $repository, $pair['group_id'], $pair['source'], 'en', false ) )->is_occupied_language() );
		self::assertSame( array( null, null, $pair['target']['object_id'] ), array( $repository->find_by_object( $pair['source']['object_id'] ), $this->direct_object_language( $kind, $pair['source'] ), (int) $repository->find_group( $pair['group_id'] )[0][ $this->object_column( $kind ) ] ) );
	}

	/** @dataProvider object_kinds */
	public function test_replacement_locks_selected_destination_membership( string $kind ): void {
		$pair    = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '0011' ) );
		$created = array( $pair['source'], $pair['target'] );
		if ( 'term' === $kind ) {
			$companion = $this->create_object( $kind );
			$created[] = $companion;
			$this->insert_member( $kind, $this->repository( $kind ), $companion, 'de', $pair['group_id'] );
		}

		$outcome = $this->replace_while_concurrently_moving_destination( $kind, $pair['target']['object_id'], $created, fn( Closure $checkpoint ): Repository_Mutation => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $checkpoint ), $pair['group_id'], $pair['source'], 'en' ) );
		self::assertSame( 0, $outcome['worker']['affected_rows'], wp_json_encode( $outcome ) );
		self::assertSame( $pair['target']['object_id'], $outcome['unlinked_object_id'] );
	}

	/** @dataProvider replacement_verification_fault_cases */
	public function test_replacement_verifies_destination_final_membership_and_direct_language( string $kind, string $fault ): void {
		global $wpdb;
		$pair       = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '0012' ) );
		$table      = $this->translation_table( $kind );
		$column     = $this->object_column( $kind );
		$checkpoint = function ( string $name ) use ( $wpdb, $table, $column, $kind, $pair, $fault ): void {
			if ( 'destination_delete' === $fault && 'destination_locked' === $name ) {
				$wpdb->delete( $table, array( $column => $pair['target']['object_id'] ) );
			} elseif ( 'final_membership' === $fault && 'before_replace_verify' === $name ) {
				$wpdb->delete( $table, array( $column => $pair['source']['object_id'] ) );
			} elseif ( 'direct_language' === $fault && 'before_replace_verify' === $name ) {
				$this->update_direct_object_language( $kind, $pair['source'], 'fr' );
			}
		};
		$error      = $this->catch_throwable( Repository_Conflict::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $checkpoint ), $pair['group_id'], $pair['source'], 'en' ) );
		if ( 'direct_language' === $fault ) {
			self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		}
	}

	/** @return array<string, array{string, string}> */
	public function replacement_verification_fault_cases(): array {
		$cases = array();
		foreach ( array( 'post', 'term' ) as $kind ) {
			foreach ( array( 'destination_delete', 'final_membership', 'direct_language' ) as $fault ) {
				$cases[ $kind . ' / ' . $fault ] = array( $kind, $fault );
			}
		}

		return $cases;
	}

	/** @dataProvider locked_group_race_cases */
	public function test_locked_group_race_loser_fails_cleanly_without_mutating_caller_object( string $kind, string $scenario, string $worker_script, string $worker_arg, string $outcome_flag, bool $expect_occupied ): void {
		$group_id   = $this->kind_uuid( $kind, '0013' );
		$seeded     = $this->create_object( $kind );
		$caller     = $this->create_object( $kind );
		$repository = $this->repository( $kind );
		$this->insert_member( $kind, $repository, $seeded, 'de', 'unconfirmed_replace' === $scenario ? $group_id : null );
		$loser = match ( $scenario ) {
			'unconfirmed_replace' => fn(): Repository_Mutation => $this->replace_member( $kind, $repository, $group_id, $caller, 'en', false ),
			'attach_unlinked'     => fn(): Repository_Mutation => $this->insert_member_from_source( $kind, $repository, $caller, 'en', $seeded ),
			'replace_deleted'     => fn(): Repository_Mutation => $this->replace_member_from_source( $kind, $repository, $seeded, $caller, 'en', false ),
		};

		$this->run_worker_race(
			$worker_script,
			$kind,
			array( $seeded, $caller ),
			2,
			fn( array $files ): array => array_merge( $this->worker_wp_args(), array( $kind, $seeded['object_id'], $worker_arg, $files[0], $files[1] ) ),
			function ( array $worker, array $files ) use ( $loser, $expect_occupied, $outcome_flag, $kind, $repository, $caller ): void {
				$this->wait_for_file( $files[0], 5.0 );
				$error = $this->catch_throwable( Repository_Conflict::class, $loser );
				self::assertTrue( $expect_occupied ? $error->is_occupied_language() : '' !== $error->getMessage() );
				$outcome = $this->finish_worker_json( $worker, $files[1] );
				self::assertTrue( $outcome[ $outcome_flag ] ?? false, wp_json_encode( $outcome ) );
				self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcome ) );
				self::assertSame( array( null, null ), array( $repository->find_by_object( $caller['object_id'] ), $this->direct_object_language( $kind, $caller ) ) );
			}
		);
	}

	/** @return array<string, array{string, string, string, string, string, bool}> */
	public function locked_group_race_cases(): array {
		$scenarios = array(
			'unconfirmed_replace' => array( 'concurrent-language-change-worker.php', 'en', 'changed', true ),
			'attach_unlinked'     => array( 'concurrent-source-removal-worker.php', '0', 'removed', false ),
			'replace_deleted'     => array( 'concurrent-source-removal-worker.php', '1', 'removed', false ),
		);
		$cases     = array();
		foreach ( array( 'post', 'term' ) as $kind ) {
			foreach ( $scenarios as $name => $spec ) {
				$cases[ $kind . ' / ' . $name ] = array_merge( array( $kind, $name ), $spec );
			}
		}

		return $cases;
	}

	/** @dataProvider object_kinds */
	public function test_each_repository_mutation_bumps_its_cache_domain_once( string $kind ): void {
		$created = array();
		$this->without_test_transaction(
			function () use ( $kind, &$created ): void {
				$domain  = $this->cache_domain( $kind );
				$repo    = $this->repository( $kind );
				$target  = $this->create_object( $kind );
				$source  = $this->create_object( $kind );
				$delete  = $this->create_object( $kind );
				$created = array( $target, $source, $delete );

				$group   = $this->assert_bumps_domain( $domain, 1, fn(): string => $this->insert_member( $kind, $repo, $target, 'de' ) );
				$events  = $this->assert_bumps_domain( $domain, 2, fn(): array => $this->record_actions( array( 'post' === $kind ? 'clean_post_cache' : 'clean_term_cache' ), fn(): Repository_Mutation => $this->replace_member( $kind, $repo, $group, $source, 'de' ) ) );
				$cleaned = array();
				foreach ( $events as $event ) {
					if ( 'post' === $kind ) {
						$cleaned[] = (int) $event['args'][0];
					} elseif ( is_array( $event['args'][0] ?? null ) ) {
						array_push( $cleaned, ...$event['args'][0] );
					}
				}
				sort( $cleaned );
				$expected = array( $target['resource_id'], $source['resource_id'], $source['resource_id'] );
				sort( $expected );
				self::assertSame( $expected, $cleaned );

				$this->assert_bumps_domain( $domain, 1, static fn() => $repo->change_language( $source['object_id'], 'fr' ) );
				$this->assert_bumps_domain( $domain, 1, static fn() => self::assertNotSame( array(), $repo->remove_member_with_outcome( $source['object_id'] )->unlinked ) );
				$this->insert_member( $kind, $repo, $delete, 'de' );
				$this->assert_bumps_domain( $domain, 1, static fn() => self::assertNotSame( array(), $repo->remove_member_with_outcome( $delete['object_id'] )->unlinked ) );
			},
			function () use ( $kind, &$created ): void {
				$this->delete_objects( $kind, $created );
			}
		);
	}

	public function test_cache_invalidation_waits_for_durable_commit_and_bumps_once(): void {
		global $wpdb;
		$target = $this->create_object( 'post' );
		$source = $this->create_object( 'post' );
		$repo   = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$group  = $repo->insert_member( $target['object_id'], 'de' );

		$this->without_test_transaction(
			function () use ( $wpdb, $repo, $group, $source ): void {
				$versions = new Cache_Versions();
				$wpdb->query( 'START TRANSACTION' );
				$before = $versions->get( 'posts' );
				$repo->replace_member( $group, $source['object_id'], 'de' );
				self::assertSame( $before, $versions->get( 'posts' ) );
				self::assertGreaterThan( 0, After_Commit_Publications::pending_deferred( $wpdb ) );
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::flush_deferred( $wpdb );
				self::assertSame( array( $before + 2, 0 ), array( $versions->get( 'posts' ), After_Commit_Publications::pending_deferred( $wpdb ) ) );
			},
			fn() => $this->delete_objects( 'post', array( $target, $source ) )
		);
	}

	public function test_failed_repository_operation_does_not_invalidate_cache(): void {
		global $wpdb;
		$group_id  = '90000000-0000-4000-8000-000000000001';
		$source_id = self::factory()->post->create();
		$table     = $this->translation_table( 'post' );
		Explicit_Dependency_Test_Factory::posts( $wpdb )->insert_member( self::factory()->post->create(), 'en', $group_id );
		After_Commit_Publications::discard_deferred( $wpdb );
		$failed = Explicit_Dependency_Test_Factory::posts(
			$wpdb,
			null,
			static function ( string $checkpoint ) use ( $wpdb, $table, $source_id ): void {
				if ( 'before_replace_verify' === $checkpoint ) {
					$wpdb->delete( $table, array( 'post_id' => $source_id ) );
				}
			}
		);
		$error  = $this->assert_bumps_domain( 'posts', 0, fn() => $this->catch_throwable( Repository_Conflict::class, static fn() => $failed->replace_member( $group_id, $source_id, 'en' ) ) );
		self::assertStringContainsString( 'retry', strtolower( $error->getMessage() ) );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
	}

	public function test_caller_rollback_discards_cache_publication_and_deferred_locks(): void {
		global $wpdb;
		$group_id = '90000000-0000-4000-8000-000000000002';
		$before   = ( new Cache_Versions() )->get( 'posts' );
		Explicit_Dependency_Test_Factory::posts( $wpdb )->insert_member( self::factory()->post->create(), 'de', $group_id );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
		self::assertGreaterThan( 0, After_Commit_Publications::pending_deferred( $wpdb ) );
		$wpdb->query( 'ROLLBACK' );
		After_Commit_Publications::discard_deferred( $wpdb );
		self::assertSame( array( $before, 0, 1 ), array( ( new Cache_Versions() )->get( 'posts' ), After_Commit_Publications::pending_deferred( $wpdb ), (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', Group_Lock::name( $group_id ) ) ) ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	public function test_owned_transaction_flushes_commit_callbacks_and_discards_rollback_callbacks(): void {
		global $wpdb;
		$this->without_test_transaction(
			function () use ( $wpdb ): void {
				$transaction = new Transaction( $wpdb, array( $wpdb->posts ) );
				$events      = array();
				$transaction->run(
					function () use ( $wpdb, &$events ): void {
						After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'owned-success', $this->append_label( $events, 'committed' ) );
					}
				);
				self::assertSame( array( array( 'committed' ), 0 ), array( $events, After_Commit_Publications::pending_deferred( $wpdb ) ) );

				$failing = function () use ( $wpdb, &$events ): void {
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'owned-rollback', $this->append_label( $events, 'rolled-back' ) );
					throw new RuntimeException( 'synthetic rollback' );
				};
				self::assertSame( 'synthetic rollback', $this->catch_throwable( RuntimeException::class, static fn() => $transaction->run( $failing ) )->getMessage() );
				self::assertSame( array( array( 'committed' ), 0 ), array( $events, After_Commit_Publications::pending_deferred( $wpdb ) ) );
			}
		);
	}

	/** @dataProvider object_kinds */
	public function test_caller_owned_partial_source_preparation_is_flushed( string $kind ): void {
		global $wpdb;
		$pair = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '9101' ) );
		After_Commit_Publications::discard_deferred( $wpdb );
		$domain = $this->cache_domain( $kind );
		$before = ( new Cache_Versions() )->get( $domain );
		self::assertSame( 'Stop after durable destination release.', $this->assert_bumps_domain( $domain, 0, fn() => $this->catch_throwable( RuntimeException::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $this->fail_at( 'destination_released', 'Stop after durable destination release.' ) ), $pair['group_id'], $pair['source'], 'en' ) ) )->getMessage() );
		self::assertGreaterThanOrEqual( 1, After_Commit_Publications::pending_publications( $wpdb ) );
		try {
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame( $before + 2, ( new Cache_Versions() )->get( $domain ) );
		} finally {
			$this->delete_objects( $kind, array( $pair['target'], $pair['source'] ) );
			$wpdb->query( 'COMMIT' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/** @dataProvider object_kinds */
	public function test_nontransactional_partial_failures_invalidate_cache( string $kind ): void {
		global $wpdb;
		$unsupported = static fn(): bool => false;
		$domain      = $this->cache_domain( $kind );
		$pair        = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '9201' ) );
		After_Commit_Publications::discard_deferred( $wpdb );
		self::assertSame( 'Nontransactional destination released.', $this->assert_bumps_domain( $domain, 2, fn() => $this->catch_throwable( RuntimeException::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $this->fail_at( 'destination_released', 'Nontransactional destination released.' ), transaction_support: $unsupported ), $pair['group_id'], $pair['source'], 'en' ) ) )->getMessage() );

		$fast_group = $this->kind_uuid( $kind, '9251' );
		$fixture    = $this->create_object( $kind );
		$this->insert_member( $kind, $this->repository( $kind ), $fixture, 'en', $fast_group );
		After_Commit_Publications::discard_deferred( $wpdb );
		$diverge = function ( string $name ) use ( $kind, $fixture ): void {
			if ( 'before_replace_verify' === $name ) {
				$this->update_direct_object_language( $kind, $fixture, 'fr' );
			}
		};
		self::assertStringContainsString( 'retry', strtolower( $this->assert_bumps_domain( $domain, 1, fn() => $this->catch_throwable( Repository_Conflict::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $diverge, transaction_support: $unsupported ), $fast_group, $fixture, 'en' ) ) )->getMessage() ) );

		$inserted = $this->create_object( $kind );
		$changed  = $this->create_object( $kind );
		$this->insert_member( $kind, $this->repository( $kind ), $changed, 'de' );
		After_Commit_Publications::discard_deferred( $wpdb );
		$paths = array(
			array( 'membership_inserted', 'Membership inserted.', fn( Post_Translation_Repository|Term_Translation_Repository $repo ) => $this->insert_member( $kind, $repo, $inserted, 'de' ) ),
			array( 'membership_deleted', 'Membership deleted.', static fn( Post_Translation_Repository|Term_Translation_Repository $repo ) => $repo->remove_member_with_outcome( $inserted['object_id'] ) ),
			array( 'membership_language_updated', 'Membership language updated.', static fn( Post_Translation_Repository|Term_Translation_Repository $repo ) => $repo->change_language( $changed['object_id'], 'fr' ) ),
		);
		foreach ( $paths as list( $checkpoint, $message, $op ) ) {
			$repo = $this->repository( $kind, checkpoint: $this->fail_at( $checkpoint, $message ), transaction_support: $unsupported );
			self::assertSame( $message, $this->assert_bumps_domain( $domain, 1, fn() => $this->catch_throwable( RuntimeException::class, static fn() => $op( $repo ) ) )->getMessage() );
		}
	}

	/** @dataProvider object_kinds */
	public function test_repository_owned_partial_source_preparation_invalidates( string $kind ): void {
		$created = array();
		$this->without_test_transaction(
			function () use ( $kind, &$created ): void {
				$pair    = $this->create_grouped_pair( $kind, $this->kind_uuid( $kind, '9301' ) );
				$created = array( $pair['target'], $pair['source'] );
				self::assertSame( 'Owned destination rolled back.', $this->assert_bumps_domain( $this->cache_domain( $kind ), 1, fn() => $this->catch_throwable( RuntimeException::class, fn() => $this->replace_member( $kind, $this->repository( $kind, checkpoint: $this->fail_at( 'destination_released', 'Owned destination rolled back.' ) ), $pair['group_id'], $pair['source'], 'en' ) ) )->getMessage() );
			},
			function () use ( $kind, &$created ): void {
				$this->delete_objects( $kind, $created );
			}
		);
	}

	public function test_deferred_completion_is_connection_and_epoch_scoped(): void {
		global $wpdb;
		$second   = $this->new_wpdb_connection();
		$counters = array( 0, 0, 0, 0 );
		$inc      = static function ( int $slot, int $step = 1 ) use ( &$counters ): Closure {
			return static function () use ( &$counters, $slot, $step ): void {
				$counters[ $slot ] += $step;
			};
		};
		$wpdb->query( 'COMMIT' );
		try {
			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'START TRANSACTION' );
			After_Commit_Publications::defer_after_transaction( $wpdb, 'cache:posts', $inc( 0 ), $inc( 1 ) );
			After_Commit_Publications::defer_after_transaction( $second, 'cache:posts', $inc( 2 ), $inc( 3 ) );
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame( array( array( 1, 1, 0, 0 ), 1 ), array( $counters, After_Commit_Publications::pending_deferred( $second ) ) );

			$second->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $second );
			self::assertSame( array( 0, 1 ), array( $counters[2], $counters[3] ) );

			$wpdb->query( 'START TRANSACTION' );
			After_Commit_Publications::defer_after_transaction( $wpdb, 'cache:posts', $inc( 0 ), $inc( 1 ) );
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( array( 1, 2 ), array( $counters[0], $counters[1] ) );

			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'START TRANSACTION' );
			After_Commit_Publications::defer_after_transaction( $wpdb, 'shutdown:posts', $inc( 0 ), $inc( 1 ) );
			After_Commit_Publications::defer_after_transaction( $wpdb, 'shutdown:posts', $inc( 0, 100 ) );
			After_Commit_Publications::defer_after_transaction( $second, 'shutdown:terms', $inc( 2 ), $inc( 3 ) );
			After_Commit_Publications::finish_request();
			self::assertSame( array( array( 2, 3, 1, 2 ), 0, 0 ), array( $counters, After_Commit_Publications::pending_deferred( $wpdb ), After_Commit_Publications::pending_deferred( $second ) ) );
		} finally {
			After_Commit_Publications::discard_deferred( $wpdb );
			After_Commit_Publications::discard_deferred( $second );
			$wpdb->query( 'ROLLBACK' );
			$wpdb->query( 'START TRANSACTION' );
			$second->query( 'ROLLBACK' );
			$second->close();
		}
	}

	/**
	 * @dataProvider deferred_commit_failure_cases
	 * @param array<int, string> $expected_published Expected published labels.
	 * @param array<int, string> $expected_cleaned   Expected cleaned labels.
	 */
	public function test_deferred_commit_failure_preserves_ordering_and_runs_every_cleanup( string $scenario, string $expected_error, array $expected_published, array $expected_cleaned, ?string $expected_option ): void {
		global $wpdb;
		$published = array();
		$cleaned   = array();
		$opt_key   = 'pwmlang_deferred_' . $scenario . '_' . wp_generate_uuid4();
		delete_option( $opt_key );

		$this->with_fresh_transaction(
			function () use ( $wpdb, $scenario, $opt_key, $expected_error, $expected_published, $expected_cleaned, $expected_option, &$published, &$cleaned ): void {
				if ( 'semantic_blocks_later' === $scenario ) {
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'state', $this->fail_and_append( $published, 'state', 'state persistence failed' ), $this->append_label( $cleaned, 'state' ) );
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'event', $this->append_label( $published, 'event' ), $this->append_label( $cleaned, 'event' ) );
				} elseif ( 'semantic_runs_mandatory' === $scenario ) {
					After_Commit_Publications::defer_after_transaction( $wpdb, 'cache-a', $this->append_label( $published, 'cache-a' ), $this->append_label( $cleaned, 'cache-a' ) );
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'semantic-a', $this->fail_and_append( $published, 'semantic-a', 'listener failed' ), $this->append_label( $cleaned, 'semantic-a' ) );
					After_Commit_Publications::defer_after_transaction(
						$wpdb,
						'cache-b',
						static function () use ( &$published, $opt_key ): void {
							$published[] = 'cache-b';
							update_option( $opt_key, 'visible', false );
						},
						$this->append_label( $cleaned, 'cache-b' )
					);
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'semantic-b', $this->append_label( $published, 'semantic-b' ), $this->append_label( $cleaned, 'semantic-b' ) );
				} else {
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'semantic-listener', $this->fail_and_append( $published, 'listener', 'listener failed' ), $this->append_label( $cleaned, 'listener' ) );
					After_Commit_Publications::defer_durability_after_commit( $wpdb, 'durable-state', static fn() => update_option( $opt_key, 'persisted', false ), $this->append_label( $cleaned, 'durability' ) );
					After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'later-event', $this->append_label( $published, 'later' ), $this->append_label( $cleaned, 'later' ) );
				}

				$wpdb->query( 'COMMIT' );
				self::assertSame( $expected_error, $this->catch_throwable( RuntimeException::class, static fn() => After_Commit_Publications::flush_deferred( $wpdb ) )->getMessage() );
				self::assertSame( array( $expected_published, $expected_cleaned, 0 ), array( $published, $cleaned, After_Commit_Publications::pending_deferred( $wpdb ) ) );
				if ( null !== $expected_option ) {
					self::assertSame( $expected_option, get_option( $opt_key ) );
				}
			},
			array( $opt_key )
		);
	}

	/** @return array<string, array{string, string, array<int, string>, array<int, string>, ?string}> */
	public function deferred_commit_failure_cases(): array {
		return array(
			'semantic blocks later'     => array( 'semantic_blocks_later', 'state persistence failed', array( 'state' ), array( 'state', 'event' ), null ),
			'semantic runs mandatory'   => array( 'semantic_runs_mandatory', 'listener failed', array( 'cache-a', 'semantic-a', 'cache-b' ), array( 'cache-a', 'semantic-a', 'cache-b', 'semantic-b' ), 'visible' ),
			'durability after semantic' => array( 'durability_after_semantic', 'listener failed', array( 'listener' ), array( 'listener', 'durability', 'later' ), 'persisted' ),
		);
	}

	public function test_unknown_outcome_discards_durability_and_semantics_but_runs_unknown_safe_cache(): void {
		global $wpdb;
		$durability_key = 'pwmlang_unknown_durability_' . wp_generate_uuid4();
		$cache_key      = 'pwmlang_unknown_cache_' . wp_generate_uuid4();
		$events         = array();
		$cleaned        = array();
		delete_option( $durability_key );
		delete_option( $cache_key );
		$this->with_fresh_transaction(
			function () use ( $wpdb, $durability_key, $cache_key, &$events, &$cleaned ): void {
				After_Commit_Publications::defer_durability_after_commit( $wpdb, 'durable-state', static fn() => update_option( $durability_key, 'wrong', false ), $this->append_label( $cleaned, 'durability' ) );
				After_Commit_Publications::defer_after_transaction( $wpdb, 'cache', static fn() => update_option( $cache_key, 'visible', false ), $this->append_label( $cleaned, 'cache' ) );
				After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'event', $this->append_label( $events, 'wrong' ), $this->append_label( $cleaned, 'event' ) );
				After_Commit_Publications::finish_request();
				$wpdb->query( 'ROLLBACK' );
				self::assertSame( array( false, 'visible', array(), array( 'durability', 'cache', 'event' ) ), array( get_option( $durability_key, false ), get_option( $cache_key ), $events, $cleaned ) );
			},
			array( $durability_key, $cache_key )
		);
	}

	public function test_uncommitted_group_is_visible_to_serialized_second_connection(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Verifies mysqli extension availability for raw lock test.
		self::assertTrue( class_exists( mysqli::class ) && function_exists( 'proc_open' ), 'The integration image must provide mysqli and proc_open.' );

		$group_id   = '80000000-0000-4000-8000-000000000001';
		$table      = $this->translation_table( 'term' );
		$ttid       = 900000001;
		$lock_name  = Group_Lock::name( $group_id );
		$connection = $this->new_mysqli_connection();
		$reset_sql  = static function () use ( $wpdb, $connection, $group_id, $table, $ttid ): void {
			$connection->query( "DELETE FROM {$table} WHERE group_id = '{$group_id}'" );
			$connection->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = {$ttid}" );
			$connection->query( "DELETE FROM {$wpdb->terms} WHERE term_id = {$ttid}" );
		};

		try {
			$this->without_test_transaction(
				function () use ( $wpdb, $connection, $group_id, $table, $ttid, $lock_name, $reset_sql ): void {
					$reset_sql();
					$connection->query( "INSERT INTO {$wpdb->terms} (term_id, name, slug, term_group, language) VALUES ({$ttid}, 'Concurrency source', 'pwmlang-concurrency-source', 0, NULL)" );
					$connection->query( "INSERT INTO {$wpdb->term_taxonomy} (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES ({$ttid}, {$ttid}, 'post_tag', '', 0, 0)" );
					$connection->query( 'START TRANSACTION' );
					$this->mysqli_exec( $connection, 'SELECT GET_LOCK(?, 2)', $lock_name );
					$connection->query( "INSERT INTO {$table} (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at) VALUES ('{$group_id}', 900000002, 900000002, 'category', 'de', UTC_TIMESTAMP())" );

					$this->with_temp_files(
						2,
						function ( string $ready, string $result ) use ( $connection, $group_id, $table, $ttid, $lock_name ): void {
							$worker = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/concurrent-term-group-worker.php', array_merge( $this->worker_wp_args(), array( $group_id, $ttid, $ready, $result ) ) );
							try {
								$this->wait_for_file( $ready, 5.0 );
								$this->wait_for_mysql_lock_waiter( $lock_name, 5.0 );
								self::assertFileDoesNotExist( $result, 'A worker waiting on the named lock cannot have a result yet.' );
								$connection->query( 'COMMIT' );
								$this->mysqli_exec( $connection, 'SELECT RELEASE_LOCK(?)', $lock_name );
								$outcome = $this->finish_worker_json( $worker, $result );
								$worker  = null;
								self::assertTrue( $outcome['conflict'], wp_json_encode( $outcome ) );
								self::assertSame( array( 'category', 1 ), array( $outcome['rows'][0]['taxonomy'], (int) $connection->query( "SELECT COUNT(*) AS total FROM {$table} WHERE group_id = '{$group_id}'" )->fetch_assoc()['total'] ) );
							} finally {
								if ( null !== $worker ) {
									$this->terminate_worker( $worker );
								}
							}
						}
					);
				},
				static function () use ( $connection, $reset_sql ): void {
					$connection->query( 'ROLLBACK' );
					$reset_sql();
				}
			);
		} finally {
			$connection->close();
		}
	}

	/** @dataProvider incompatible_core_column_definitions */
	public function test_incompatible_preexisting_core_language_column_fails_safely( string $column_definition ): void {
		global $wpdb;
		delete_option( Schema::VERSION_OPTION );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Explicit schema compatibility contract test.
		$wpdb->query( "ALTER TABLE {$wpdb->comments} MODIFY language {$column_definition}" );
		try {
			$error = $this->catch_throwable( RuntimeException::class, static fn() => Explicit_Dependency_Test_Factory::schema( $wpdb )->install() );
			self::assertFalse( get_option( Schema::VERSION_OPTION, false ) );
			self::assertStringContainsString( 'incompatible', $error->getMessage() );
		} finally {
			$wpdb->query( "ALTER TABLE {$wpdb->comments} MODIFY language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL" );
			delete_option( Schema::VERSION_OPTION );
			Explicit_Dependency_Test_Factory::schema( $wpdb )->install();
		}
	}

	/** @return array<string, array{string}> */
	public function incompatible_core_column_definitions(): array {
		return array(
			'wrong varchar type' => array( 'VARCHAR(8) NULL' ),
			'non-null default'   => array( "CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT 'en'" ),
		);
	}

	public function test_wrong_plugin_index_is_rebuilt_exactly(): void {
		global $wpdb;
		delete_option( Schema::VERSION_OPTION );
		$wpdb->query( "ALTER TABLE {$wpdb->posts} DROP INDEX pwmlang_language" );
		$wpdb->query( "ALTER TABLE {$wpdb->posts} ADD UNIQUE INDEX pwmlang_language (language, ID)" );
		Explicit_Dependency_Test_Factory::schema( $wpdb )->install();

		$metadata = $this->index_metadata( $wpdb->posts );
		self::assertSame( array( array( 'language' ), false, Schema::VERSION ), array( $metadata['pwmlang_language']['columns'], $metadata['pwmlang_language']['unique'], get_option( Schema::VERSION_OPTION ) ) );
	}

	/** @dataProvider transaction_control_failure_cases */
	public function test_transaction_control_query_failures_are_explicit( string $sql_statement, string $expected_substring ): void {
		global $wpdb;
		$transaction = new Transaction( $wpdb, array( $wpdb->posts ), static fn(): bool => false );
		try {
			$error = $this->catch_throwable( RuntimeException::class, fn() => $this->with_filter( 'query', static fn( string $query ): string => $sql_statement === $query ? 'INVALID ' . $sql_statement : $query, static fn(): string => $transaction->run( static fn(): string => 'completed-operation' ) ) );
			if ( '' !== $expected_substring ) {
				self::assertStringContainsString( $expected_substring, $error->getMessage() );
			}
		} finally {
			if ( 'COMMIT' === $sql_statement ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/** @return array<string, array{string, string}> */
	public function transaction_control_failure_cases(): array {
		return array(
			'start transaction' => array( 'START TRANSACTION', '' ),
			'commit'            => array( 'COMMIT', 'commit' ),
		);
	}

	public function test_transaction_rollback_failure_is_explicit(): void {
		global $wpdb;
		$transaction = new Transaction( $wpdb, array( $wpdb->posts ), static fn(): bool => false );
		$events      = array();
		$body        = function () use ( $wpdb, &$events ): void {
			After_Commit_Publications::defer_after_transaction( $wpdb, 'unknown-cache', $this->append_label( $events, 'cache' ) );
			After_Commit_Publications::defer_durability_after_commit( $wpdb, 'unknown-durability', $this->append_label( $events, 'durability' ) );
			After_Commit_Publications::defer_semantic_after_commit( $wpdb, 'unknown-semantic', $this->append_label( $events, 'semantic' ) );
			throw new DomainException( 'Original operation failure.' );
		};
		try {
			$error = $this->catch_throwable( RuntimeException::class, fn() => $this->with_filter( 'query', static fn( string $query ): string => 'ROLLBACK' === $query ? 'INVALID ROLLBACK' : $query, static fn() => $transaction->run( $body ) ) );
			self::assertStringContainsString( 'rollback', $error->getMessage() );
			self::assertInstanceOf( DomainException::class, $error->getPrevious() );
			self::assertSame( 3, After_Commit_Publications::pending_deferred( $wpdb ) );
		} finally {
			After_Commit_Publications::finish_request();
			self::assertSame( array( array( 'cache' ), 0 ), array( $events, After_Commit_Publications::pending_deferred( $wpdb ) ) );
			$wpdb->query( 'ROLLBACK' );
		}
	}

	/** @return array<string, array{string}> */
	public function object_kinds(): array {
		return array(
			'post' => array( 'post' ),
			'term' => array( 'term' ),
		);
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T> $expected Expected exception class.
	 * @return T
	 */
	private function catch_throwable( string $expected, callable $callback ): Throwable {
		try {
			$callback();
		} catch ( Throwable $error ) {
			self::assertInstanceOf( $expected, $error );

			return $error;
		}
		self::fail( 'Expected exception ' . $expected . ' was not thrown.' );
	}

	/**
	 * @template T
	 * @param callable(): T $operation Operation under test.
	 * @return T
	 */
	private function assert_bumps_domain( string $domain, int $delta, callable $operation ): mixed {
		$versions = new Cache_Versions();
		$before   = $versions->get( $domain );
		$result   = $operation();
		self::assertSame( $before + $delta, $versions->get( $domain ) );

		return $result;
	}

	/** @param array<int, string> $cleanup_options Options to delete in finally. */
	private function with_fresh_transaction( callable $callback, array $cleanup_options = array() ): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$callback();
		} finally {
			array_map( 'delete_option', $cleanup_options );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/** @return array{group_id: string, source: array{object_id: int, resource_id: int, taxonomy: string}, target: array{object_id: int, resource_id: int, taxonomy: string}} */
	private function create_grouped_pair( string $kind, string $group_id, string $target_lang = 'en' ): array {
		$source = $this->create_object( $kind );
		$target = $this->create_object( $kind );
		$this->insert_member( $kind, $this->repository( $kind ), $target, $target_lang, $group_id );

		return compact( 'group_id', 'source', 'target' );
	}

	private function kind_uuid( string $kind, string $tail ): string {
		return ( 'post' === $kind ? '30000000' : '50000000' ) . "-0000-4000-8000-00000000{$tail}";
	}

	private function fail_at( string $target_checkpoint, string $message ): Closure {
		return static function ( string $checkpoint ) use ( $target_checkpoint, $message ): void {
			if ( $target_checkpoint === $checkpoint ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal test checkpoint message.
				throw new RuntimeException( $message );
			}
		};
	}

	/** @param array<int, mixed> $buffer Target buffer. */
	private function record_arg( array &$buffer ): Closure {
		return static function ( mixed $value ) use ( &$buffer ): void {
			$buffer[] = $value;
		};
	}

	/** @param array<int, string> $items Recorded label buffer. */
	private function append_label( array &$items, string $label ): Closure {
		return static function () use ( &$items, $label ): void {
			$items[] = $label;
		};
	}

	/** @param array<int, string> $items Recorded label buffer. */
	private function fail_and_append( array &$items, string $label, string $message ): Closure {
		return static function () use ( &$items, $label, $message ): void {
			$items[] = $label;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal test failure message.
			throw new RuntimeException( $message );
		};
	}

	/** @return array{object_id: int, resource_id: int, taxonomy: string} */
	private function create_object( string $kind, string $taxonomy = 'category' ): array {
		if ( 'post' === $kind ) {
			$post_id = self::factory()->post->create();

			return array_combine( array( 'object_id', 'resource_id', 'taxonomy' ), array( $post_id, $post_id, '' ) );
		}
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
		self::assertInstanceOf( WP_Term::class, $term );

		return array_combine( array( 'object_id', 'resource_id', 'taxonomy' ), array( $this->term_taxonomy_id( $term->term_id, $taxonomy ), (int) $term->term_id, $taxonomy ) );
	}

	/** @param array<int, array{object_id: int, resource_id: int, taxonomy: string}> $fixtures Fixtures to delete. */
	private function delete_objects( string $kind, array $fixtures ): void {
		global $wpdb;
		$table  = $this->translation_table( $kind );
		$column = $this->object_column( $kind );
		foreach ( $fixtures as $fixture ) {
			$wpdb->delete( $table, array( $column => $fixture['object_id'] ) );
			if ( 'post' === $kind ) {
				wp_delete_post( $fixture['resource_id'], true );
			} else {
				wp_delete_term( $fixture['resource_id'], $fixture['taxonomy'] );
				$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $fixture['resource_id'] ) );
				$wpdb->delete( $wpdb->terms, array( 'term_id' => $fixture['resource_id'] ) );
			}
		}
	}

	private function repository( string $kind, ?Closure $uuid_generator = null, ?Closure $checkpoint = null, ?Closure $transaction_support = null ): Post_Translation_Repository|Term_Translation_Repository {
		global $wpdb;
		return 'post' === $kind ? Explicit_Dependency_Test_Factory::posts( $wpdb, $uuid_generator, $checkpoint, $transaction_support ) : Explicit_Dependency_Test_Factory::terms( $wpdb, $uuid_generator, $checkpoint, $transaction_support );
	}

	/** @param array{object_id: int, resource_id: int, taxonomy: string} $fixture Fixture descriptor. */
	private function insert_member( string $kind, Post_Translation_Repository|Term_Translation_Repository $repository, array $fixture, string $language, ?string $group_id = null ): string {
		return 'post' === $kind ? $repository->insert_member( $fixture['object_id'], $language, $group_id ) : $repository->insert_member( $fixture['object_id'], $fixture['resource_id'], $fixture['taxonomy'], $language, $group_id );
	}

	/**
	 * @param array{object_id: int, resource_id: int, taxonomy: string} $fixture Target descriptor.
	 * @param array{object_id: int, resource_id: int, taxonomy: string} $source  Source descriptor.
	 */
	private function insert_member_from_source( string $kind, Post_Translation_Repository|Term_Translation_Repository $repository, array $fixture, string $language, array $source ): Repository_Mutation {
		return 'post' === $kind ? $repository->insert_member_from_source_with_outcome( $fixture['object_id'], $language, $source['object_id'] ) : $repository->insert_member_from_source_with_outcome( $fixture['object_id'], $fixture['resource_id'], $fixture['taxonomy'], $language, $source['object_id'] );
	}

	/** @param array{object_id: int, resource_id: int, taxonomy: string} $fixture Fixture descriptor. */
	private function replace_member( string $kind, Post_Translation_Repository|Term_Translation_Repository $repository, string $group_id, array $fixture, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return 'post' === $kind ? $repository->replace_member( $group_id, $fixture['object_id'], $language, $replace_occupied ) : $repository->replace_member( $group_id, $fixture['object_id'], $fixture['resource_id'], $fixture['taxonomy'], $language, $replace_occupied );
	}

	/**
	 * @param array{object_id: int, resource_id: int, taxonomy: string} $source Source descriptor.
	 * @param array{object_id: int, resource_id: int, taxonomy: string} $target Target descriptor.
	 */
	private function replace_member_from_source( string $kind, Post_Translation_Repository|Term_Translation_Repository $repository, array $source, array $target, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return 'post' === $kind ? $repository->replace_member_from_source( $source['object_id'], $target['object_id'], $language, $replace_occupied ) : $repository->replace_member_from_source( $source['object_id'], $target['object_id'], $target['resource_id'], $target['taxonomy'], $language, $replace_occupied );
	}

	/** @param array{object_id: int, resource_id: int, taxonomy: string} $fixture Fixture descriptor. */
	private function direct_object_language( string $kind, array $fixture ): ?string {
		global $wpdb;
		$language = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE %i = %d', 'post' === $kind ? $wpdb->posts : $wpdb->terms, 'post' === $kind ? 'ID' : 'term_id', $fixture['resource_id'] ) );

		return is_string( $language ) ? $language : null;
	}

	/** @param array{object_id: int, resource_id: int, taxonomy: string} $fixture Fixture descriptor. */
	private function update_direct_object_language( string $kind, array $fixture, string $language ): void {
		global $wpdb;
		$wpdb->update( 'post' === $kind ? $wpdb->posts : $wpdb->terms, array( 'language' => $language ), array( ( 'post' === $kind ? 'ID' : 'term_id' ) => $fixture['resource_id'] ) );
	}

	private function translation_table( string $kind ): string {
		global $wpdb;
		return $wpdb->prefix . ( 'post' === $kind ? 'pwmlang_post_translations' : 'pwmlang_term_translations' );
	}

	private function object_column( string $kind ): string {
		return 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
	}

	private function cache_domain( string $kind ): string {
		return 'post' === $kind ? 'posts' : 'terms';
	}

	/** @return array<string, object> */
	private function columns( string $table ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed installed table name.
		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", OBJECT_K );
		self::assertIsArray( $columns );

		return $columns;
	}

	/** @return array<string, array{columns: array<int, string>, unique: bool}> */
	private function index_metadata( string $table ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed installed table name.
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

	private function new_mysqli_connection(): mysqli {
		$host = preg_match( '/^(.+):([0-9]+)$/', DB_HOST, $matches ) ? $matches[1] : DB_HOST;
		$port = isset( $matches[2] ) ? (int) $matches[2] : 3306;
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Dedicated raw connection for lock visibility test.
		$connection = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port );
		$connection->query( 'SET SESSION innodb_lock_wait_timeout = 3' );

		return $connection;
	}

	private function mysqli_exec( mysqli $connection, string $sql, string $param ): void {
		$stmt = $connection->prepare( $sql );
		$stmt->bind_param( 's', $param );
		$stmt->execute();
		$stmt->close();
	}

	private function new_wpdb_connection(): wpdb {
		global $wpdb;
		$connection = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( $wpdb->prefix );

		return $connection;
	}

	/** @return array<int, string> */
	private function worker_wp_args(): array {
		global $wpdb;
		return array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string} $worker Worker handle.
	 * @return array<string, mixed>
	 */
	private function finish_worker_json( array $worker, string $result_file ): array {
		$finished = $this->finish_worker( $worker, 5.0 );
		self::assertSame( 0, $finished['exit_code'], $finished['stdout'] . $finished['stderr'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads worker IPC result.
		return json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @template T
	 * @param array<int, array{object_id: int, resource_id: int, taxonomy: string}> $created    Fixtures to clean after commit.
	 * @param callable(array<int, string>): array<int, scalar>                      $build_args Builds worker args.
	 * @param callable(array<string, mixed>, array<int, string>): T                 $body       Race body.
	 * @return T
	 */
	private function run_worker_race( string $worker_script, string $object_type, array $created, int $temp_files, callable $build_args, callable $body ): mixed {
		return $this->without_test_transaction(
			fn() => $this->with_temp_files(
				$temp_files,
				function ( array $files ) use ( $worker_script, $build_args, $body ): mixed {
					$worker = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/' . $worker_script, $build_args( $files ) );
					try {
						$result = $body( $worker, $files );
						$worker = null;

						return $result;
					} finally {
						if ( null !== $worker ) {
							$this->terminate_worker( $worker );
						}
					}
				}
			),
			fn() => $this->delete_objects( $object_type, $created )
		);
	}

	/**
	 * @param array<int, array{object_id: int, resource_id: int, taxonomy: string}> $created Fixtures to clean after commit.
	 * @param callable(Closure): Repository_Mutation                                $replace Replacement callback.
	 * @return array{worker: array<string, mixed>, unlinked_object_id: int}
	 */
	private function replace_while_concurrently_moving_destination( string $object_type, int $destination_object_id, array $created, callable $replace ): array {
		global $wpdb;
		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );
		$table = $this->translation_table( $object_type );

		return $this->run_worker_race(
			'concurrent-membership-move-worker.php',
			$object_type,
			$created,
			3,
			static fn( array $files ): array => array( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix, $object_type, $destination_object_id, '90000000-0000-4000-8000-000000000001', $files[0], $files[1], $files[2] ),
			function ( array $worker, array $files ) use ( $table, $replace ): array {
				$this->wait_for_file( $files[0], 5.0 );
				$mutation      = $replace(
					function ( string $checkpoint ) use ( $files, $table ): void {
						if ( 'destination_locked' !== $checkpoint ) {
							return;
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Signals worker to attempt row lock.
						file_put_contents( $files[1], 'move' );
						$this->wait_for_row_lock_waiter_or_file( $table, $files[2], 2.0 );
					}
				);
				$worker_result = $this->finish_worker_json( $worker, $files[2] );
				self::assertArrayNotHasKey( 'error', $worker_result, wp_json_encode( $worker_result ) );
				self::assertCount( 1, $mutation->unlinked );

				return array_combine( array( 'worker', 'unlinked_object_id' ), array( $worker_result, $mutation->unlinked[0]['object_id'] ) );
			}
		);
	}

	private function wait_for_row_lock_waiter_or_file( string $table, string $result_file, float $timeout_seconds ): void {
		global $wpdb;
		$deadline      = microtime( true ) + $timeout_seconds;
		$table_pattern = '%' . $wpdb->esc_like( $table ) . '%';
		while ( microtime( true ) < $deadline ) {
			clearstatcache( true, $result_file );
			if ( file_exists( $result_file ) ) {
				return;
			}
			$query = $wpdb->prepare( "SELECT ID FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = 'Query' AND INFO IS NOT NULL AND INFO LIKE %s AND INFO LIKE %s LIMIT 1", '%FOR UPDATE%', $table_pattern );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( null !== $wpdb->get_var( $query ) ) {
				return;
			}
			usleep( 5000 );
		}
	}
}
