<?php
/**
 * Representative production-scale query and batch evidence.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job_Runner;

final class Scale_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Linked_Mode_Runtime $activator;
	private Job_Runner $runner;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'en', 'de' ), default: 'en' );
		$jobs            = Job_Store_Test_Factory::create();
		$this->activator = Test_Service_Factory::linked_activator( Test_Service_Factory::languages(), $jobs );
		$this->runner    = new Job_Runner( $jobs, Test_Service_Factory::database() );
		$this->runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
	}

	public function test_ten_thousand_posts_with_representative_groups_terms_and_comments_stay_bounded(): void {
		global $wpdb;

		$this->seed_posts( 1200001, 10000 );
		$job_id  = $this->activator->activate_post_type( 'post' );
		$batches = 0;
		$queries = $wpdb->num_queries;
		$this->with_filter(
			'pwmlang_batch_size',
			static fn(): int => 250,
			function () use ( $job_id, &$batches ): void {
				do {
					$result = $this->runner->run( $job_id );
					++$batches;
				} while ( ! $result->is_terminal() );
			}
		);
		$batch_queries = $wpdb->num_queries - $queries;

		self::assertGreaterThanOrEqual( 40, $batches );
		self::assertLessThanOrEqual( 42, $batches, 'Ten thousand rows plus the bounded core fixture tail must not add unbounded scans.' );
		self::assertSame( 10000, $this->count_rows( $wpdb->posts, "ID BETWEEN 1200001 AND 1210000 AND language = 'en'" ) );
		self::assertLessThan( 51000, $batch_queries, 'Selection, authoritative race checks, updates, and cache invalidation must remain within five queries per object plus terminal overhead.' );

		$this->seed_representative_relationships();
		self::assertSame( 1000, $this->count_rows( $wpdb->prefix . 'pwmlang_post_translations', 'post_id BETWEEN 1200001 AND 1201000' ) );
		self::assertSame( 200, $this->count_rows( $wpdb->prefix . 'pwmlang_term_translations', 'term_id BETWEEN 1300001 AND 1300200' ) );
		self::assertSame( 500, $this->count_rows( $wpdb->comments, 'comment_ID BETWEEN 1400001 AND 1400500' ) );

		$indexes = array(
			array( $wpdb->posts, 'pwmlang_type_language_status_date', array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ) ),
			array( $wpdb->terms, 'pwmlang_language_slug', array( 'language', 'slug' ) ),
			array( $wpdb->comments, 'pwmlang_language_approved_date', array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ) ),
			array( $wpdb->prefix . 'pwmlang_post_translations', 'group_id', array( 'group_id' ) ),
			array( $wpdb->prefix . 'pwmlang_term_translations', 'taxonomy_language', array( 'taxonomy', 'language' ) ),
		);
		foreach ( $indexes as list( $table, $index_name, $expected_columns ) ) {
			$this->assert_composite_index( $table, $index_name, $expected_columns );
		}
	}

	private function seed_posts( int $first_id, int $count ): void {
		global $wpdb;

		$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
		$now    = esc_sql( current_time( 'mysql' ) );
		$last   = $first_id + $count - 1;
		$seq    = 'ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed test-only set fixture.
		$wpdb->query(
			"INSERT INTO {$wpdb->posts}
			(ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count, language)
			SELECT {$first_id} + {$seq}, 1, '{$now}', '{$now}', '', 'Scale fixture', '', 'publish', 'closed', 'closed', '', CONCAT('scale-post-', {$seq}), '', '', '{$now}', '{$now}', '', 0, '', 0, 'post', '', 0, NULL
			FROM {$digits} ones CROSS JOIN {$digits} tens CROSS JOIN {$digits} hundreds CROSS JOIN {$digits} thousands
			WHERE {$first_id} + {$seq} <= {$last}"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function seed_representative_relationships(): void {
		global $wpdb;

		$now              = current_time( 'mysql' );
		$post_memberships = array();
		$terms            = array();
		$term_taxonomies  = array();
		$term_memberships = array();
		$comments         = array();

		for ( $offset = 0; $offset < 1000; ++$offset ) {
			$post_id            = 1200001 + $offset;
			$group              = intdiv( $offset, 2 ) + 1;
			$language           = 0 === $offset % 2 ? 'en' : 'de';
			$post_memberships[] = $wpdb->prepare( '(%s, %d, %s, %s)', sprintf( '23%06d-0000-4000-8000-%012d', $group, $group ), $post_id, $language, $now );
			if ( $offset < 200 ) {
				$term_id            = 1300001 + $offset;
				$terms[]            = $wpdb->prepare( '(%d, %s, %s, 0, %s)', $term_id, 'Scale term ' . $offset, 'scale-term-' . $offset, $language );
				$term_taxonomies[]  = $wpdb->prepare( '(%d, %d, %s, %s, 0, 0)', $term_id, $term_id, 'category', '' );
				$term_memberships[] = $wpdb->prepare( '(%s, %d, %d, %s, %s, %s)', sprintf( '24%06d-0000-4000-8000-%012d', $group, $group ), $term_id, $term_id, 'category', $language, $now );
			}
			if ( $offset < 500 ) {
				$comments[] = $wpdb->prepare( '(%d, %d, %s, %s, %s, %s, %s, %s, %s)', 1400001 + $offset, $post_id, 'Scale commenter', 'scale@example.test', 'Scale comment', '1', $now, $now, $language );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk test fixture write.
		$wpdb->query( "UPDATE {$wpdb->posts} SET language = CASE WHEN 0 = (ID - 1200001) % 2 THEN 'en' ELSE 'de' END WHERE ID BETWEEN 1200001 AND 1201000" );
		$this->insert_chunks( "INSERT INTO {$wpdb->prefix}pwmlang_post_translations (group_id, post_id, language, created_at) VALUES ", $post_memberships );
		$this->insert_chunks( "INSERT INTO {$wpdb->terms} (term_id, name, slug, term_group, language) VALUES ", $terms );
		$this->insert_chunks( "INSERT INTO {$wpdb->term_taxonomy} (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES ", $term_taxonomies );
		$this->insert_chunks( "INSERT INTO {$wpdb->prefix}pwmlang_term_translations (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at) VALUES ", $term_memberships );
		$this->insert_chunks( "INSERT INTO {$wpdb->comments} (comment_ID, comment_post_ID, comment_author, comment_author_email, comment_content, comment_approved, comment_date, comment_date_gmt, language) VALUES ", $comments );
	}

	/** @param array<int, string> $tuples */
	private function insert_chunks( string $prefix_sql, array $tuples, int $chunk_size = 250 ): void {
		global $wpdb;

		foreach ( array_chunk( $tuples, $chunk_size ) as $rows ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bulk test fixture writes; every tuple is prepared.
			$wpdb->query( $prefix_sql . implode( ', ', $rows ) );
		}
	}

	private function count_rows( string $table, string $where ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed test-only count check.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
	}

	/** @param array<int, string> $expected_columns */
	private function assert_composite_index( string $table, string $index_name, array $expected_columns ): void {
		global $wpdb;

		$query = $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index_name );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		self::assertIsArray( $rows );
		$columns = array();
		foreach ( $rows as $row ) {
			$columns[ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}
		ksort( $columns );
		self::assertSame( $expected_columns, array_values( $columns ), "Unexpected column order for {$table}.{$index_name}." );
	}
}
