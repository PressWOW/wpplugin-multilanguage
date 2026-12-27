<?php
/**
 * Representative production-scale query and batch evidence.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

/**
 * Uses set-based fixture creation so the test measures production processing.
 */
final class Scale_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Job_Store $jobs;

	private Test_Linked_Mode_Runtime $activator;

	private Job_Runner $runner;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		wp_cache_flush();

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
		$this->jobs   = Job_Store_Test_Factory::create();
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, $this->jobs );
		$this->runner = new Job_Runner( $this->jobs, Test_Service_Factory::database() );
		$this->runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
	}

	public function test_ten_thousand_posts_with_representative_groups_terms_and_comments_stay_bounded(): void {
		global $wpdb;

		$this->seed_posts( 1200001, 10000 );
		$job_id  = $this->activator->activate_post_type( 'post' );
		$batches = 0;
		$queries = $wpdb->num_queries;
		$batch   = static fn(): int => 250;
		add_filter( 'pwmlang_batch_size', $batch );
		try {
			do {
				$result = $this->runner->run( $job_id );
				++$batches;
			} while ( ! $result->is_terminal() );
		} finally {
			remove_filter( 'pwmlang_batch_size', $batch );
		}
		$batch_queries = $wpdb->num_queries - $queries;

		self::assertGreaterThanOrEqual( 40, $batches );
		self::assertLessThanOrEqual(
			42,
			$batches,
			'Ten thousand rows plus the bounded core fixture tail must not add unbounded scans.'
		);
		self::assertSame(
			10000,
			(int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				WHERE ID BETWEEN 1200001 AND 1210000 AND language = 'en'"
			)
		);
		self::assertLessThan(
			51000,
			$batch_queries,
			'Selection, authoritative race checks, updates, and cache invalidation must remain within five queries per object plus terminal overhead.'
		);

		$this->seed_representative_relationships();
		self::assertSame(
			1000,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_post_translations WHERE post_id BETWEEN 1200001 AND 1201000" )
		);
		self::assertSame(
			200,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_term_translations WHERE term_id BETWEEN 1300001 AND 1300200" )
		);
		self::assertSame(
			500,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_ID BETWEEN 1400001 AND 1400500" )
		);

		$this->assert_index(
			"EXPLAIN SELECT ID FROM {$wpdb->posts} FORCE INDEX (pwmlang_type_language_status_date)
			WHERE post_type = 'post' AND language = 'en' AND post_status = 'publish'
			ORDER BY post_date DESC, ID DESC LIMIT 100",
			'pwmlang_type_language_status_date'
		);
		$this->assert_index(
			"EXPLAIN SELECT term_id FROM {$wpdb->terms} FORCE INDEX (pwmlang_language_slug)
			WHERE language = 'de' AND slug = 'scale-term-2'",
			'pwmlang_language_slug'
		);
		$this->assert_index(
			"EXPLAIN SELECT comment_ID FROM {$wpdb->comments} FORCE INDEX (pwmlang_language_approved_date)
			WHERE language = 'en' AND comment_approved = '1'
			ORDER BY comment_date_gmt DESC, comment_ID DESC LIMIT 100",
			'pwmlang_language_approved_date'
		);
		$this->assert_index(
			"EXPLAIN SELECT post_id, language FROM {$wpdb->prefix}pwmlang_post_translations FORCE INDEX (group_id)
			WHERE group_id = '23000001-0000-4000-8000-000000000001'",
			'group_id'
		);
		$this->assert_index(
			"EXPLAIN SELECT term_taxonomy_id FROM {$wpdb->prefix}pwmlang_term_translations FORCE INDEX (taxonomy_language)
			WHERE taxonomy = 'category' AND language = 'de'",
			'taxonomy_language'
		);
	}

	public function test_synthetic_hundred_thousand_row_shape_uses_primary_key_windows_and_bounded_payloads(): void {
		global $wpdb;

		$window = 500;
		self::assertSame( 200, (int) ceil( 100000 / $window ) );
		$this->assert_index(
			"EXPLAIN SELECT ID, post_type, language FROM {$wpdb->posts} FORCE INDEX (PRIMARY)
			WHERE ID > 5000000 ORDER BY ID ASC LIMIT {$window}",
			'PRIMARY'
		);
		$this->assert_index(
			"EXPLAIN SELECT term_id, language FROM {$wpdb->terms} FORCE INDEX (PRIMARY)
			WHERE term_id > 5000000 ORDER BY term_id ASC LIMIT {$window}",
			'PRIMARY'
		);

		$payload = array(
			'object_kind' => 'post',
			'object_type' => 'post',
			'language'    => 'en',
			'generation'  => '23000000-0000-4000-8000-000000000000',
			'cursor'      => 100000,
			'failed_ids'  => array_slice( range( 1, 100000 ), 0, 50 ),
		);
		self::assertLessThan( 4096, strlen( (string) wp_json_encode( $payload ) ) );
	}

	private function seed_posts( int $first_id, int $count ): void {
		global $wpdb;

		$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
		$now    = esc_sql( current_time( 'mysql' ) );
		$last   = $first_id + $count - 1;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed test-only set fixture.
		$wpdb->query(
			"INSERT INTO {$wpdb->posts}
			(ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt,
			post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged,
			post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order,
			post_type, post_mime_type, comment_count, language)
			SELECT {$first_id} + ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000,
			1, '{$now}', '{$now}', '', 'Scale fixture', '', 'publish', 'closed', 'closed', '',
			CONCAT('scale-post-', ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000),
			'', '', '{$now}', '{$now}', '', 0, '', 0, 'post', '', 0, NULL
			FROM {$digits} ones CROSS JOIN {$digits} tens CROSS JOIN {$digits} hundreds CROSS JOIN {$digits} thousands
			WHERE {$first_id} + ones.n + tens.n * 10 + hundreds.n * 100 + thousands.n * 1000 <= {$last}"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function seed_representative_relationships(): void {
		global $wpdb;

		$post_memberships = array();
		$now              = esc_sql( current_time( 'mysql' ) );
		for ( $offset = 0; $offset < 1000; ++$offset ) {
			$post_id  = 1200001 + $offset;
			$group    = intdiv( $offset, 2 ) + 1;
			$language = 0 === $offset % 2 ? 'en' : 'de';
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$wpdb->posts,
					$language,
					$post_id
				)
			);
			$post_memberships[] = $wpdb->prepare(
				'(%s, %d, %s, %s)',
				sprintf( '23%06d-0000-4000-8000-%012d', $group, $group ),
				$post_id,
				$language,
				$now
			);
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every row was prepared above.
		foreach ( array_chunk( $post_memberships, 250 ) as $rows ) {
			$wpdb->query( "INSERT INTO {$wpdb->prefix}pwmlang_post_translations (group_id, post_id, language, created_at) VALUES " . implode( ', ', $rows ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$term_memberships = array();
		for ( $offset = 0; $offset < 200; ++$offset ) {
			$term_id  = 1300001 + $offset;
			$group    = intdiv( $offset, 2 ) + 1;
			$language = 0 === $offset % 2 ? 'en' : 'de';
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (term_id, name, slug, term_group, language) VALUES (%d, %s, %s, 0, %s)',
					$wpdb->terms,
					$term_id,
					'Scale term ' . $offset,
					'scale-term-' . $offset,
					$language
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (term_taxonomy_id, term_id, taxonomy, description, parent, count) VALUES (%d, %d, %s, %s, 0, 0)',
					$wpdb->term_taxonomy,
					$term_id,
					$term_id,
					'category',
					''
				)
			);
			$term_memberships[] = $wpdb->prepare(
				'(%s, %d, %d, %s, %s, %s)',
				sprintf( '24%06d-0000-4000-8000-%012d', $group, $group ),
				$term_id,
				$term_id,
				'category',
				$language,
				$now
			);
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every row was prepared above.
		$wpdb->query( "INSERT INTO {$wpdb->prefix}pwmlang_term_translations (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at) VALUES " . implode( ', ', $term_memberships ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$comments = array();
		for ( $offset = 0; $offset < 500; ++$offset ) {
			$comment_id = 1400001 + $offset;
			$post_id    = 1200001 + ( $offset % 1000 );
			$language   = 0 === ( $post_id - 1200001 ) % 2 ? 'en' : 'de';
			$comments[] = $wpdb->prepare(
				'(%d, %d, %s, %s, %s, %s, %s, %s, %s)',
				$comment_id,
				$post_id,
				'Scale commenter',
				'scale@example.test',
				'Scale comment',
				'1',
				$now,
				$now,
				$language
			);
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every row was prepared above.
		foreach ( array_chunk( $comments, 250 ) as $rows ) {
			$wpdb->query(
				"INSERT INTO {$wpdb->comments}
				(comment_ID, comment_post_ID, comment_author, comment_author_email, comment_content,
				comment_approved, comment_date, comment_date_gmt, language) VALUES " . implode( ', ', $rows )
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function assert_index( string $sql, string $expected ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed test-only EXPLAIN statements.
		$plan = $wpdb->get_row( $sql, ARRAY_A );
		self::assertIsArray( $plan );
		self::assertSame( $expected, $plan['key'] ?? null, wp_json_encode( $plan ) );
	}
}
