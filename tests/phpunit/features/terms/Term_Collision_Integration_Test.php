<?php
/**
 * Language-aware term collision tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

/**
 * Verifies taxonomy/parent/language uniqueness.
 */
final class Term_Collision_Integration_Test extends Term_Test_Case {

	public function test_later_pre_insert_rejection_releases_the_collision_reservation_immediately(): void {
		$failure = static fn(): WP_Error => new WP_Error( 'injected_pre_insert_failure', 'Injected later pre-insert failure.' );
		add_filter( 'pre_insert_term', $failure, PHP_INT_MIN + 2, 0 );
		try {
			$result = wp_insert_term(
				'Rejected after reservation',
				'category',
				array( 'pwmlang_language' => 'en' )
			);
		} finally {
			remove_filter( 'pre_insert_term', $failure, PHP_INT_MIN + 2 );
		}
		self::assertWPError( $result );

		global $wpdb;
		$observer  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name = \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
		self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) ) );
		$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	public function test_core_insert_failure_releases_the_explicit_collision_reservation_immediately(): void {
		global $wpdb;

		$runtime_collisions = null;
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof \PressWOW\MultiLanguage\Terms\Term_Collision_Filter ) {
				$runtime_collisions = $service;
				break;
			}
		}
		self::assertInstanceOf( \PressWOW\MultiLanguage\Terms\Term_Collision_Filter::class, $runtime_collisions );
		remove_filter( 'pre_insert_term', array( $runtime_collisions, 'reject_direct_collision' ), PHP_INT_MIN + 1 );
		$failed  = false;
		$failure = static function ( string $query ) use ( &$failed, $wpdb ): string {
			if ( ! $failed && str_contains( $query, 'INSERT INTO' ) && str_contains( $query, $wpdb->terms ) ) {
				$failed = true;
				return 'INVALID TERM INSERT';
			}

			return $query;
		};
		add_filter( 'query', $failure );
		$previous = $wpdb->suppress_errors( true );
		try {
			$result = $this->lifecycle->with_language(
				'en',
				static fn(): array|WP_Error => wp_insert_term(
					'Failed core insert',
					'category',
					array( 'pwmlang_language' => 'en' )
				)
			);
		} finally {
			$wpdb->suppress_errors( $previous );
			remove_filter( 'query', $failure );
			add_filter( 'pre_insert_term', array( $runtime_collisions, 'reject_direct_collision' ), PHP_INT_MIN + 1, 3 );
		}
		self::assertTrue( $failed );
		self::assertWPError( $result );

		$observer  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name = \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
		self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) ) );
		$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	public function test_concurrent_inserts_with_only_the_name_in_common_are_serialized(): void {
		$marker = 'pwmlang-name-' . strtolower( wp_generate_password( 8, false ) );
		$this->assert_one_collision_winner(
			$this->race_term_writes(
				$this->insert_operation( 'Shared Race Name', $marker . '-a' ),
				$this->insert_operation( 'shared race name', $marker . '-b' ),
				$marker
			)
		);
	}

	public function test_concurrent_inserts_with_only_the_slug_in_common_are_serialized(): void {
		$marker = 'pwmlang-slug-' . strtolower( wp_generate_password( 8, false ) );
		$this->assert_one_collision_winner(
			$this->race_term_writes(
				$this->insert_operation( 'Race slug A', $marker ),
				$this->insert_operation( 'Race slug B', $marker ),
				$marker
			)
		);
	}

	public function test_concurrent_updates_are_serialized_before_the_collision_query(): void {
		$marker = 'pwmlang-update-' . strtolower( wp_generate_password( 8, false ) );
		$first  = $this->insert_term( 'Update source A', 'category', 'en', array( 'slug' => $marker . '-source-a' ) );
		$second = $this->insert_term( 'Update source B', 'category', 'en', array( 'slug' => $marker . '-source-b' ) );
		$this->assert_one_collision_winner(
			$this->race_term_writes(
				$this->update_operation( $first['term_id'], 'Shared update name', $marker . '-target-a' ),
				$this->update_operation( $second['term_id'], 'Shared update name', $marker . '-target-b' ),
				$marker
			)
		);
	}

	public function test_concurrent_insert_and_update_share_the_same_collision_reservation(): void {
		$marker = 'pwmlang-mixed-' . strtolower( wp_generate_password( 8, false ) );
		$source = $this->insert_term( 'Mixed source', 'category', 'en', array( 'slug' => $marker . '-source' ) );
		$this->assert_one_collision_winner(
			$this->race_term_writes(
				$this->insert_operation( 'Shared mixed name', $marker . '-insert' ),
				$this->update_operation( $source['term_id'], 'Shared mixed name', $marker . '-update' ),
				$marker
			)
		);
	}

	public function test_identical_name_and_slug_are_allowed_across_languages_but_not_within_one_language(): void {
		$english = $this->insert_term( 'Services', 'category', 'en', array( 'slug' => 'services' ) );
		$german  = $this->insert_term( 'Services', 'category', 'de', array( 'slug' => 'services' ) );

		self::assertSame( 'services', get_term( $english['term_id'], 'category' )->slug );
		self::assertSame( 'services', get_term( $german['term_id'], 'category' )->slug );
		$duplicate = $this->lifecycle->with_language(
			'en',
			static fn(): array|WP_Error => wp_insert_term(
				'Services',
				'category',
				array(
					'slug'             => 'services',
					'pwmlang_language' => 'en',
				)
			)
		);
		self::assertWPError( $duplicate );
		self::assertSame( 'term_exists', $duplicate->get_error_code() );
	}

	public function test_hierarchical_collision_scope_includes_parent_and_nonhierarchical_scope_includes_taxonomy(): void {
		$parent_a = $this->insert_term( 'A', 'category', 'en' );
		$parent_b = $this->insert_term( 'B', 'category', 'en' );
		$first    = $this->insert_term(
			'Child',
			'category',
			'en',
			array(
				'parent' => $parent_a['term_id'],
				'slug'   => 'child',
			)
		);
		$second   = $this->insert_term(
			'Child',
			'category',
			'en',
			array(
				'parent' => $parent_b['term_id'],
				'slug'   => 'child',
			)
		);
		self::assertNotSame( $first['term_id'], $second['term_id'] );
		self::assertSame( 'child', get_term( $first['term_id'], 'category' )->slug );
		self::assertSame( 'child', get_term( $second['term_id'], 'category' )->slug );

		$tag_en = $this->insert_term( 'Topic', 'post_tag', 'en', array( 'slug' => 'topic' ) );
		$tag_de = $this->insert_term( 'Topic', 'post_tag', 'de', array( 'slug' => 'topic' ) );
		self::assertSame( 'topic', get_term( $tag_en['term_id'], 'post_tag' )->slug );
		self::assertSame( 'topic', get_term( $tag_de['term_id'], 'post_tag' )->slug );
	}

	public function test_edit_rejects_a_same_language_slug_but_allows_a_cross_language_slug(): void {
		$first  = $this->insert_term( 'First', 'category', 'en', array( 'slug' => 'shared' ) );
		$second = $this->insert_term( 'Second', 'category', 'en', array( 'slug' => 'second' ) );
		$third  = $this->insert_term( 'Dritte', 'category', 'de', array( 'slug' => 'dritte' ) );

		$same_language = $this->language_hooks->update_term(
			$second['term_id'],
			'category',
			array( 'slug' => 'shared' ),
			'en'
		);
		self::assertWPError( $same_language );
		$cross_language = $this->language_hooks->update_term(
			$third['term_id'],
			'category',
			array( 'slug' => 'shared' ),
			'de'
		);
		self::assertIsArray( $cross_language );
		self::assertSame( 'shared', get_term( $third['term_id'], 'category' )->slug );
		self::assertSame( 'shared', get_term( $first['term_id'], 'category' )->slug );
	}

	public function test_core_edit_infers_the_existing_language_for_an_intentional_duplicate_slug(): void {
		$english = $this->insert_term( 'English source', 'category', 'en', array( 'slug' => 'shared-core-edit' ) );
		$german  = $this->insert_term( 'German source', 'category', 'de', array( 'slug' => 'shared-core-edit' ) );
		$scopes  = array();
		$capture = static function ( WP_Term_Query $query ) use ( &$scopes ): void {
			if ( ! empty( $query->query_vars['slug'] ) ) {
				$scopes[] = $query->query_vars['language'] ?? '';
			}
		};
		add_action( 'pre_get_terms', $capture, PHP_INT_MAX );
		wp_cache_flush();

		try {
			$result = wp_update_term(
				$german['term_id'],
				'category',
				array( 'name' => 'German updated' )
			);
		} finally {
			remove_action( 'pre_get_terms', $capture, PHP_INT_MAX );
		}

		self::assertIsArray( $result );
		self::assertContains( 'de', $scopes );
		self::assertSame( 'German updated', get_term( $german['term_id'], 'category' )->name );
		self::assertSame( 'shared-core-edit', get_term( $german['term_id'], 'category' )->slug );
		self::assertSame( 'shared-core-edit', get_term( $english['term_id'], 'category' )->slug );
	}

	public function test_edit_collision_scope_uses_the_target_hierarchical_parent(): void {
		$parent_a  = $this->insert_term( 'Edit parent A', 'category', 'en' );
		$parent_b  = $this->insert_term( 'Edit parent B', 'category', 'en' );
		$target_b  = $this->insert_term(
			'Target child',
			'category',
			'en',
			array(
				'parent' => $parent_b['term_id'],
				'slug'   => 'target-child',
			)
		);
		$candidate = $this->insert_term(
			'Candidate child',
			'category',
			'en',
			array(
				'parent' => $parent_a['term_id'],
				'slug'   => 'candidate-child',
			)
		);

		$allowed = $this->language_hooks->update_term(
			$candidate['term_id'],
			'category',
			array(
				'name'   => 'Target child',
				'slug'   => 'target-child',
				'parent' => $parent_a['term_id'],
			),
			'en'
		);
		self::assertIsArray( $allowed );
		self::assertSame( 'target-child', get_term( $candidate['term_id'], 'category' )->slug );
		self::assertSame( 'target-child', get_term( $target_b['term_id'], 'category' )->slug );

		$sibling = $this->insert_term(
			'Sibling child',
			'category',
			'en',
			array(
				'parent' => $parent_a['term_id'],
				'slug'   => 'sibling-child',
			)
		);
		$blocked = $this->language_hooks->update_term(
			$sibling['term_id'],
			'category',
			array(
				'name'   => 'Target child',
				'slug'   => 'other-target-child',
				'parent' => $parent_a['term_id'],
			),
			'en'
		);
		self::assertWPError( $blocked );
		self::assertSame( 'Sibling child', get_term( $sibling['term_id'], 'category' )->name );
		self::assertSame( 'sibling-child', get_term( $sibling['term_id'], 'category' )->slug );

		$this->insert_term(
			'Parent move collision',
			'category',
			'en',
			array(
				'parent' => $parent_a['term_id'],
				'slug'   => 'parent-move-collision',
			)
		);
		$mover = $this->insert_term(
			'Parent move collision',
			'category',
			'en',
			array(
				'parent' => $parent_b['term_id'],
				'slug'   => 'parent-move-collision',
			)
		);
		$move  = $this->language_hooks->update_term(
			$mover['term_id'],
			'category',
			array( 'parent' => $parent_a['term_id'] ),
			'en'
		);
		self::assertWPError( $move );
		self::assertSame( $parent_b['term_id'], get_term( $mover['term_id'], 'category' )->parent );
	}

	/**
	 * @return array<string,int|string>
	 */
	private function insert_operation( string $name, string $slug ): array {
		return array(
			'type'     => 'insert',
			'taxonomy' => 'category',
			'parent'   => 0,
			'language' => 'en',
			'name'     => $name,
			'slug'     => $slug,
		);
	}

	/**
	 * @return array<string,int|string>
	 */
	private function update_operation( int $term_id, string $name, string $slug ): array {
		return array_merge(
			$this->insert_operation( $name, $slug ),
			array(
				'type'    => 'update',
				'term_id' => $term_id,
			)
		);
	}

	/**
	 * @param array<string,int|string> $first First operation.
	 * @param array<string,int|string> $second Second operation.
	 * @return array<int,array<string,mixed>>
	 */
	private function race_term_writes( array $first, array $second, string $marker ): array {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$prefix    = sys_get_temp_dir() . '/pwmlang-term-race-' . wp_generate_uuid4();
		$files     = array(
			$prefix . '-ready-a',
			$prefix . '-ready-b',
			$prefix . '-start',
			$prefix . '-result-a',
			$prefix . '-result-b',
		);
		$processes = array();
		$user_id   = get_current_user_id();

		try {
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'COMMIT' );
			foreach ( array( $first, $second ) as $index => $operation ) {
				$command = array(
					...pwmlang_php_worker_prefix(),
					dirname( __DIR__, 3 ) . '/helpers/concurrent-term-collision-worker.php',
					ABSPATH,
					dirname( __DIR__, 4 ),
					DB_HOST,
					DB_USER,
					DB_PASSWORD,
					DB_NAME,
					$wpdb->prefix,
					(string) $user_id,
					wp_json_encode( $operation, JSON_THROW_ON_ERROR ),
					$files[ $index ],
					$files[2],
					$files[ 3 + $index ],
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
				$processes[] = array( $process, $pipes );
			}
			$this->wait_for_worker_file( $files[0], $processes[0] );
			$this->wait_for_worker_file( $files[1], $processes[1] );
			touch( $files[2] );
			$this->finish_worker( $processes[0], $files[0] );
			$this->finish_worker( $processes[1], $files[1] );
			$processes = array();

			return array(
				json_decode( (string) file_get_contents( $files[3] ), true, 512, JSON_THROW_ON_ERROR ),
				json_decode( (string) file_get_contents( $files[4] ), true, 512, JSON_THROW_ON_ERROR ),
			);
		} finally {
			foreach ( $processes as $worker ) {
				if ( is_resource( $worker[0] ) ) {
					proc_terminate( $worker[0], 9 );
					proc_close( $worker[0] );
				}
			}
			$this->delete_race_terms( $marker );
			foreach ( $files as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $outcomes Worker outcomes.
	 */
	private function assert_one_collision_winner( array $outcomes ): void {
		self::assertSame( 1, count( array_filter( $outcomes, static fn( array $outcome ): bool => true === $outcome['success'] ) ), wp_json_encode( $outcomes ) );
		self::assertSame( 1, count( array_filter( $outcomes, static fn( array $outcome ): bool => true === $outcome['conflict'] ) ), wp_json_encode( $outcomes ) );
		foreach ( $outcomes as $outcome ) {
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcomes ) );
		}
	}

	private function delete_race_terms( string $marker ): void {
		global $wpdb;

		$term_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare( 'SELECT term_id FROM %i WHERE slug LIKE %s', $wpdb->terms, $wpdb->esc_like( $marker ) . '%' )
			)
		);
		if ( array() === $term_ids ) {
			return;
		}
		$ids   = implode( ', ', $term_ids );
		$ttids = array_map(
			'intval',
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
			$wpdb->get_col( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id IN ({$ids})" )
		);
		if ( array() !== $ttids ) {
			$taxonomy_ids = implode( ', ', $ttids );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
			$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations WHERE term_taxonomy_id IN ({$taxonomy_ids})" );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$taxonomy_ids})" );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$taxonomy_ids})" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
		$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN ({$ids})" );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $worker Worker and pipes.
	 */
	private function wait_for_worker_file( string $file, array $worker ): void {
		$deadline = microtime( true ) + 5;
		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			$status = proc_get_status( $worker[0] );
			if ( false === $status['running'] ) {
				self::fail( 'Collision worker stopped early: ' . stream_get_contents( $worker[1][2] ) );
			}
			usleep( 10000 );
		}
		self::assertFileExists( $file, 'Collision worker did not reach its barrier.' );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $worker Worker and pipes.
	 */
	private function finish_worker( array $worker, string $ready_file ): void {
		$deadline = microtime( true ) + 20;
		do {
			$status = proc_get_status( $worker[0] );
			if ( false === $status['running'] ) {
				break;
			}
			usleep( 10000 );
		} while ( microtime( true ) < $deadline );
		if ( true === $status['running'] ) {
			global $wpdb;
			$phase     = file_exists( $ready_file ) ? (string) file_get_contents( $ready_file ) : 'missing';
			$processes = wp_json_encode( $wpdb->get_results( 'SHOW FULL PROCESSLIST', ARRAY_A ) );
			proc_terminate( $worker[0], 9 );
			self::fail( 'Collision worker exceeded its time bound. Phase: ' . $phase . ' Processes: ' . $processes );
		}
		$stdout = stream_get_contents( $worker[1][1] );
		$stderr = stream_get_contents( $worker[1][2] );
		fclose( $worker[1][1] );
		fclose( $worker[1][2] );
		proc_close( $worker[0] );
		self::assertSame( 0, $status['exitcode'], $stdout . $stderr );
	}
}
