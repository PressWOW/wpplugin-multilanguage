<?php
/**
 * Language-aware term collision tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

use PressWOW\MultiLanguage\Terms\Term_Collision_Filter;

/**
 * Verifies taxonomy/parent/language uniqueness.
 */
final class Term_Collision_Integration_Test extends Term_Test_Case {

	use Process_Race_Test_Trait;

	public function test_later_pre_insert_rejection_and_core_insert_failure_release_collision_locks(): void {
		$rejected = $this->with_filter(
			'pre_insert_term',
			static fn(): WP_Error => new WP_Error( 'injected_pre_insert_failure', 'Injected later pre-insert failure.' ),
			static fn(): array|WP_Error => wp_insert_term( 'Rejected after reservation', 'category', array( 'pwmlang_language' => 'en' ) ),
			PHP_INT_MIN + 2,
			0
		);
		self::assertWPError( $rejected );
		$this->assert_collision_lock_free( 'category', 0, 'en' );

		$runtime_collisions = $this->runtime_service( Term_Collision_Filter::class );
		remove_filter( 'pre_insert_term', array( $runtime_collisions, 'reject_direct_collision' ), PHP_INT_MIN + 1 );
		$failed   = false;
		$previous = $this->db->suppress_errors( true );
		try {
			$result = $this->with_filter(
				'query',
				function ( string $query ) use ( &$failed ): string {
					if ( ! $failed && str_contains( $query, 'INSERT INTO' ) && str_contains( $query, $this->db->terms ) ) {
						$failed = true;
						return 'INVALID TERM INSERT';
					}
					return $query;
				},
				fn(): array|WP_Error => $this->lifecycle->with_language( 'en', static fn(): array|WP_Error => wp_insert_term( 'Failed core insert', 'category', array( 'pwmlang_language' => 'en' ) ) )
			);
		} finally {
			$this->db->suppress_errors( $previous );
			add_filter( 'pre_insert_term', array( $runtime_collisions, 'reject_direct_collision' ), PHP_INT_MIN + 1, 3 );
		}
		self::assertTrue( $failed );
		self::assertWPError( $result );
		$this->assert_collision_lock_free( 'category', 0, 'en' );
	}

	/** @dataProvider concurrent_collision_race_provider */
	public function test_concurrent_term_writes_are_serialized_with_one_winner( string $scenario ): void {
		$marker = 'pwmlang-' . $scenario . '-' . strtolower( wp_generate_password( 8, false ) );

		if ( 'name' === $scenario ) {
			$pair = array( $this->race_op( 'Shared Race Name', $marker . '-a' ), $this->race_op( 'shared race name', $marker . '-b' ) );
		} elseif ( 'slug' === $scenario ) {
			$pair = array( $this->race_op( 'Race slug A', $marker ), $this->race_op( 'Race slug B', $marker ) );
		} elseif ( 'updates' === $scenario ) {
			$source_a = $this->insert_term( 'Update source A', 'category', 'en', $marker . '-source-a' );
			$source_b = $this->insert_term( 'Update source B', 'category', 'en', $marker . '-source-b' );
			$pair     = array( $this->race_op( 'Shared update name', $marker . '-target-a', $source_a['term_id'] ), $this->race_op( 'Shared update name', $marker . '-target-b', $source_b['term_id'] ) );
		} else {
			$source = $this->insert_term( 'Mixed source', 'category', 'en', $marker . '-source' );
			$pair   = array( $this->race_op( 'Shared mixed name', $marker . '-insert' ), $this->race_op( 'Shared mixed name', $marker . '-update', $source['term_id'] ) );
		}

		$outcomes = $this->race_term_writes( $pair[0], $pair[1], $marker );
		self::assertSame( 1, count( array_filter( $outcomes, static fn( array $outcome ): bool => true === $outcome['success'] ) ), wp_json_encode( $outcomes ) );
		self::assertSame( 1, count( array_filter( $outcomes, static fn( array $outcome ): bool => true === $outcome['conflict'] ) ), wp_json_encode( $outcomes ) );
		foreach ( $outcomes as $outcome ) {
			self::assertArrayNotHasKey( 'error', $outcome, wp_json_encode( $outcomes ) );
		}
	}

	/** @return array<string, array{string}> */
	public function concurrent_collision_race_provider(): array {
		return array(
			'shared name inserts'     => array( 'name' ),
			'shared slug inserts'     => array( 'slug' ),
			'concurrent updates'      => array( 'updates' ),
			'mixed insert and update' => array( 'mixed' ),
		);
	}

	public function test_collision_scoping_across_language_parent_and_taxonomy(): void {
		$english = $this->insert_term( 'Services', 'category', 'en', 'services' );
		$german  = $this->insert_term( 'Services', 'category', 'de', 'services' );
		self::assertSame( array( 'services', 'services' ), array( get_term( $english['term_id'], 'category' )->slug, get_term( $german['term_id'], 'category' )->slug ) );

		$duplicate = $this->lifecycle->with_language( 'en', fn(): array|WP_Error => wp_insert_term( 'Services', 'category', $this->term_args( slug: 'services', language: 'en' ) ) );
		$this->assert_wp_error_code( $duplicate, 'term_exists' );

		$parent_a = $this->insert_term( 'A', 'category', 'en' );
		$parent_b = $this->insert_term( 'B', 'category', 'en' );
		$first    = $this->insert_term( 'Child', 'category', 'en', 'child', $parent_a['term_id'] );
		$second   = $this->insert_term( 'Child', 'category', 'en', 'child', $parent_b['term_id'] );
		self::assertNotSame( $first['term_id'], $second['term_id'] );
		self::assertSame( array( 'child', 'child' ), array( get_term( $first['term_id'], 'category' )->slug, get_term( $second['term_id'], 'category' )->slug ) );

		$tag_en = $this->insert_term( 'Topic', 'post_tag', 'en', 'topic' );
		$tag_de = $this->insert_term( 'Topic', 'post_tag', 'de', 'topic' );
		self::assertSame( array( 'topic', 'topic' ), array( get_term( $tag_en['term_id'], 'post_tag' )->slug, get_term( $tag_de['term_id'], 'post_tag' )->slug ) );
	}

	public function test_edit_slug_collision_rules_and_core_edit_language_inference(): void {
		$first  = $this->insert_term( 'First', 'category', 'en', 'shared' );
		$second = $this->insert_term( 'Second', 'category', 'en', 'second' );
		$third  = $this->insert_term( 'Dritte', 'category', 'de', 'dritte' );

		self::assertWPError( $this->lifecycle->update_term( $second['term_id'], 'category', array( 'slug' => 'shared' ), 'en' ) );
		self::assertIsArray( $this->lifecycle->update_term( $third['term_id'], 'category', array( 'slug' => 'shared' ), 'de' ) );
		self::assertSame( array( 'shared', 'shared' ), array( get_term( $third['term_id'], 'category' )->slug, get_term( $first['term_id'], 'category' )->slug ) );

		$english = $this->insert_term( 'English source', 'category', 'en', 'shared-core-edit' );
		$german  = $this->insert_term( 'German source', 'category', 'de', 'shared-core-edit' );
		$scopes  = array();
		wp_cache_flush();
		$result = $this->with_filter(
			'pre_get_terms',
			static function ( WP_Term_Query $query ) use ( &$scopes ): void {
				if ( ! empty( $query->query_vars['slug'] ) ) {
					$scopes[] = $query->query_vars['language'] ?? '';
				}
			},
			static fn(): array|WP_Error => wp_update_term( $german['term_id'], 'category', array( 'name' => 'German updated' ) ),
			PHP_INT_MAX
		);
		self::assertIsArray( $result );
		self::assertContains( 'de', $scopes );
		self::assertSame( 'German updated', get_term( $german['term_id'], 'category' )->name );
		self::assertSame( array( 'shared-core-edit', 'shared-core-edit' ), array( get_term( $german['term_id'], 'category' )->slug, get_term( $english['term_id'], 'category' )->slug ) );
	}

	public function test_edit_collision_scope_uses_the_target_hierarchical_parent(): void {
		$parent_a  = $this->insert_term( 'Edit parent A', 'category', 'en' );
		$parent_b  = $this->insert_term( 'Edit parent B', 'category', 'en' );
		$target_b  = $this->insert_term( 'Target child', 'category', 'en', 'target-child', $parent_b['term_id'] );
		$candidate = $this->insert_term( 'Candidate child', 'category', 'en', 'candidate-child', $parent_a['term_id'] );

		self::assertIsArray( $this->lifecycle->update_term( $candidate['term_id'], 'category', $this->term_args( 'Target child', 'target-child', parent_id: $parent_a['term_id'] ), 'en' ) );
		self::assertSame( array( 'target-child', 'target-child' ), array( get_term( $candidate['term_id'], 'category' )->slug, get_term( $target_b['term_id'], 'category' )->slug ) );

		$sibling = $this->insert_term( 'Sibling child', 'category', 'en', 'sibling-child', $parent_a['term_id'] );
		self::assertWPError( $this->lifecycle->update_term( $sibling['term_id'], 'category', $this->term_args( 'Target child', 'other-target-child', parent_id: $parent_a['term_id'] ), 'en' ) );
		self::assertSame( array( 'Sibling child', 'sibling-child' ), array( get_term( $sibling['term_id'], 'category' )->name, get_term( $sibling['term_id'], 'category' )->slug ) );

		$this->insert_term( 'Parent move collision', 'category', 'en', 'parent-move-collision', $parent_a['term_id'] );
		$mover = $this->insert_term( 'Parent move collision', 'category', 'en', 'parent-move-collision', $parent_b['term_id'] );
		self::assertWPError( $this->lifecycle->update_term( $mover['term_id'], 'category', array( 'parent' => $parent_a['term_id'] ), 'en' ) );
		self::assertSame( $parent_b['term_id'], get_term( $mover['term_id'], 'category' )->parent );
	}

	/** @return array<string, int|string> */
	private function race_op( string $name, string $slug, ?int $term_id = null ): array {
		$op = array_combine( array( 'type', 'taxonomy', 'parent', 'language', 'name', 'slug' ), array( null === $term_id ? 'insert' : 'update', 'category', 0, 'en', $name, $slug ) );
		if ( null !== $term_id ) {
			$op['term_id'] = $term_id;
		}
		return $op;
	}

	/** @return array<int, array<string, mixed>> */
	private function race_term_writes( array $first, array $second, string $marker ): array {
		$script = dirname( __DIR__, 3 ) . '/helpers/concurrent-term-collision-worker.php';

		return $this->with_temp_files(
			5,
			function ( string $ready_a, string $ready_b, string $start, string $result_a, string $result_b ) use ( $script, $first, $second, $marker ): array {
				$workers = array();
				try {
					$this->commit_for_race();
					foreach ( array( array( $first, $ready_a, $result_a ), array( $second, $ready_b, $result_b ) ) as $pair ) {
						$workers[] = $this->start_worker( $script, $this->worker_args( $pair[0], $pair[1], $start, $pair[2] ) );
					}
					$this->wait_for_file( $ready_a );
					$this->wait_for_file( $ready_b );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local IPC barrier trigger.
					touch( $start );

					foreach ( $workers as $worker ) {
						$done = $this->finish_worker( $worker, 20.0 );
						self::assertSame( 0, $done['exit_code'], $done['stdout'] . $done['stderr'] );
					}
					$workers = array();
					return array( $this->read_worker_outcome( $result_a ), $this->read_worker_outcome( $result_b ) );
				} finally {
					foreach ( $workers as $worker ) {
						$this->terminate_worker( $worker );
					}
					$this->delete_race_terms( $marker );
					$this->db->query( 'START TRANSACTION' );
				}
			}
		);
	}

	private function delete_race_terms( string $marker ): void {
		$term_ids = array_map( 'intval', $this->db->get_col( $this->db->prepare( 'SELECT term_id FROM %i WHERE slug LIKE %s', $this->db->terms, $this->db->esc_like( $marker ) . '%' ) ) );
		if ( array() === $term_ids ) {
			return;
		}
		$ids = implode( ', ', $term_ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
		$ttids = array_map( 'intval', $this->db->get_col( "SELECT term_taxonomy_id FROM {$this->db->term_taxonomy} WHERE term_id IN ({$ids})" ) );
		if ( array() !== $ttids ) {
			$taxonomy_ids = implode( ', ', $ttids );
			foreach ( array( $this->db->prefix . 'pwmlang_term_translations', $this->db->term_relationships, $this->db->term_taxonomy ) as $table ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs and core/plugin table names.
				$this->db->query( "DELETE FROM {$table} WHERE term_taxonomy_id IN ({$taxonomy_ids})" );
			}
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer-only IDs produced immediately above.
		$this->db->query( "DELETE FROM {$this->db->terms} WHERE term_id IN ({$ids})" );
	}
}
