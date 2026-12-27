<?php
/**
 * Cross-process term assignment and creation race tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

/**
 * Verifies serialization across real WordPress connections.
 */
final class Term_Assignment_Race_Integration_Test extends Term_Test_Case {

	/** @var array<int,int> */
	private array $baseline_post_ids = array();

	/** @var array<int,int> */
	private array $baseline_term_ids = array();

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->baseline_post_ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts}" ) );
		$this->baseline_term_ids = array_map( 'intval', $wpdb->get_col( "SELECT term_id FROM {$wpdb->terms}" ) );
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$post_ids = array_values( array_diff( array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts}" ) ), $this->baseline_post_ids ) );
			foreach ( $post_ids as $post_id ) {
				wp_delete_post( $post_id, true );
			}

			$term_ids = array_values( array_diff( array_map( 'intval', $wpdb->get_col( "SELECT term_id FROM {$wpdb->terms}" ) ), $this->baseline_term_ids ) );
			foreach ( $term_ids as $term_id ) {
				$taxonomies = array_map(
					'strval',
					$wpdb->get_col( $wpdb->prepare( 'SELECT taxonomy FROM %i WHERE term_id = %d', $wpdb->term_taxonomy, $term_id ) )
				);
				foreach ( $taxonomies as $taxonomy ) {
					wp_delete_term( $term_id, $taxonomy );
				}
			}

			delete_option( Test_Language_Runtime::OPTION );
			delete_option( \PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION );
			wp_cache_flush();
		} finally {
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
		parent::tear_down();
	}

	public function test_successful_remap_cannot_overwrite_a_newer_assignment(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'Remap race English', 'category', 'en' );
		$german  = $this->insert_term( 'Remap race German', 'category', 'de' );
		$newer   = $this->insert_term( 'Remap race newer', 'category', 'de' );
		$this->translations->replace( $english['term_taxonomy_id'], $german['term_taxonomy_id'], $german['term_id'], 'category', 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );

		$this->run_remap_assignment_race(
			array(
				'type'         => 'remap_success',
				'post_id'      => $post_id,
				'old_language' => 'en',
				'new_language' => 'de',
			),
			$post_id,
			$newer['term_id']
		);

		self::assertSame( array( $newer['term_id'] ), $this->assigned_terms( $post_id ) );
	}

	public function test_failed_remap_compensation_cannot_overwrite_a_newer_assignment(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$english = $this->insert_term( 'Failed race English', 'category', 'en' );
		$german  = $this->insert_term( 'Failed race German', 'category', 'de' );
		$newer   = $this->insert_term( 'Failed race newer', 'category', 'de' );
		$this->translations->replace( $english['term_taxonomy_id'], $german['term_taxonomy_id'], $german['term_id'], 'category', 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );

		$outcomes = $this->run_remap_assignment_race(
			array(
				'type'                  => 'remap_failure',
				'post_id'               => $post_id,
				'old_language'          => 'en',
				'new_language'          => 'de',
				'fail_term_taxonomy_id' => $german['term_taxonomy_id'],
			),
			$post_id,
			$newer['term_id']
		);

		self::assertTrue( $outcomes['first']['failed'] ?? false, wp_json_encode( $outcomes['first'] ) );
		self::assertArrayNotHasKey( 'exception', $outcomes['first'], wp_json_encode( $outcomes['first'] ) );
		self::assertSame( array( $newer['term_id'] ), $this->assigned_terms( $post_id ) );
	}

	public function test_assignment_and_term_language_change_cannot_cross_after_preflight(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$term = $this->insert_term( 'Language safety race', 'category', 'en' );

		$files = $this->race_files();
		$this->prepare_process_race();
		$change = $this->start_worker(
			array(
				'type'             => 'change_language',
				'term_taxonomy_id' => $term['term_taxonomy_id'],
				'language'         => 'de',
			),
			$files['ready_a'],
			$files['release'],
			$files['result_a']
		);
		try {
			$this->wait_for_file( $files['ready_a'], $files['result_a'], $change );
			$assign = $this->start_worker(
				array(
					'type'     => 'assign',
					'post_id'  => $post_id,
					'term_ids' => array( $term['term_id'] ),
					'taxonomy' => 'category',
				),
				$files['ready_b'],
				$files['release'],
				$files['result_b']
			);
			$this->wait_for_file( $files['ready_b'], $files['result_b'], $assign );
			usleep( 200000 );
			touch( $files['release'] );
			$this->finish_worker( $change );
			$this->finish_worker( $assign );

			$change_outcome = $this->outcome( $files['result_a'] );
			$assign_outcome = $this->outcome( $files['result_b'] );
			self::assertTrue( $change_outcome['success'] ?? false, wp_json_encode( $change_outcome ) );
			self::assertSame( 'pwmlang_term_language_mismatch', $assign_outcome['error_code'] ?? '', wp_json_encode( $assign_outcome ) );
			self::assertSame( 'de', $this->term_language( $term['term_id'] ) );
			self::assertSame( array(), $this->assigned_terms( $post_id ) );
		} finally {
			$this->terminate_worker( $change );
			if ( isset( $assign ) ) {
				$this->terminate_worker( $assign );
			}
			$this->finish_process_race( $files );
		}
	}

	public function test_unlink_denies_when_an_uneditable_member_joins_before_the_member_locks(): void {
		$source   = $this->insert_term( 'Capability race source', 'category', 'en' );
		$german   = $this->insert_term( 'Capability race German', 'category', 'de' );
		$newcomer = $this->insert_term( 'Capability race newcomer', 'category', 'fr' );
		$this->translations->replace(
			$source['term_taxonomy_id'],
			$german['term_taxonomy_id'],
			$german['term_id'],
			'category',
			'de'
		);

		$files = $this->race_files();
		$this->prepare_process_race();
		$unlink = $this->start_worker(
			array(
				'type'                     => 'unlink',
				'term_taxonomy_id'         => $source['term_taxonomy_id'],
				'denied_term_id'           => $newcomer['term_id'],
				'pause_before_member_lock' => true,
			),
			$files['ready_a'],
			$files['release'],
			$files['result_a']
		);
		try {
			$this->wait_for_file( $files['ready_a'], $files['result_a'], $unlink );
			$linked = $this->term_mutations->link(
				$source['term_taxonomy_id'],
				$newcomer['term_taxonomy_id'],
				'fr'
			);
			self::assertNotWPError( $linked );
			global $wpdb;
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'COMMIT' );
			touch( $files['release'] );
			$this->finish_worker( $unlink );

			$outcome = $this->outcome( $files['result_a'] );
			self::assertSame( 'pwmlang_cannot_edit_affected_term', $outcome['error_code'] ?? '', wp_json_encode( $outcome ) );
			self::assertSame(
				array(
					'de' => $german['term_taxonomy_id'],
					'en' => $source['term_taxonomy_id'],
					'fr' => $newcomer['term_taxonomy_id'],
				),
				$this->translations->get_map( $source['term_taxonomy_id'] )->translations()
			);
		} finally {
			$this->terminate_worker( $unlink );
			$this->finish_process_race( $files );
		}
	}

	public function test_concurrent_translation_creators_return_the_same_winner(): void {
		global $wpdb;

		$source = $this->insert_term( 'Concurrent creator source', 'category', 'en' );
		$wpdb->delete(
			$wpdb->prefix . 'pwmlang_term_translations',
			array( 'term_taxonomy_id' => $source['term_taxonomy_id'] ),
			array( '%d' )
		);
		$files = $this->race_files();
		$this->prepare_process_race();
		$first  = $this->start_worker(
			array(
				'type'             => 'create',
				'term_taxonomy_id' => $source['term_taxonomy_id'],
				'language'         => 'de',
			),
			$files['ready_a'],
			$files['release'],
			$files['result_a']
		);
		$second = $this->start_worker(
			array(
				'type'             => 'create',
				'term_taxonomy_id' => $source['term_taxonomy_id'],
				'language'         => 'de',
			),
			$files['ready_b'],
			$files['release'],
			$files['result_b']
		);
		try {
			$this->wait_for_file( $files['ready_a'], $files['result_a'], $first );
			$this->wait_for_file( $files['ready_b'], $files['result_b'], $second );
			touch( $files['release'] );
			$this->finish_worker( $first );
			$this->finish_worker( $second );
			$first_outcome  = $this->outcome( $files['result_a'] );
			$second_outcome = $this->outcome( $files['result_b'] );
			self::assertTrue( $first_outcome['success'] ?? false, wp_json_encode( $first_outcome ) );
			self::assertTrue( $second_outcome['success'] ?? false, wp_json_encode( $second_outcome ) );
			self::assertSame( $first_outcome['result'], $second_outcome['result'] );
		} finally {
			$this->terminate_worker( $first );
			$this->terminate_worker( $second );
			$this->finish_process_race( $files );
		}
	}

	/**
	 * @param array<string,mixed> $remap Remap operation.
	 * @return array{first:array<string,mixed>,second:array<string,mixed>}
	 */
	private function run_remap_assignment_race( array $remap, int $post_id, int $newer_term_id ): array {
		$files = $this->race_files();
		$this->prepare_process_race();
		$first = $this->start_worker( $remap, $files['ready_a'], $files['release'], $files['result_a'] );
		try {
			$this->wait_for_file( $files['ready_a'], $files['result_a'], $first );
			$second = $this->start_worker(
				array(
					'type'     => 'assign',
					'post_id'  => $post_id,
					'term_ids' => array( $newer_term_id ),
					'taxonomy' => 'category',
				),
				$files['ready_b'],
				$files['release'],
				$files['result_b']
			);
			$this->wait_for_file( $files['ready_b'], $files['result_b'], $second );
			usleep( 200000 );
			touch( $files['release'] );
			$this->finish_worker( $first );
			$this->finish_worker( $second );
			$first_outcome  = $this->outcome( $files['result_a'] );
			$second_outcome = $this->outcome( $files['result_b'] );
			self::assertTrue( $second_outcome['success'] ?? false );

			return array(
				'first'  => $first_outcome,
				'second' => $second_outcome,
			);
		} finally {
			$this->terminate_worker( $first );
			if ( isset( $second ) ) {
				$this->terminate_worker( $second );
			}
			$this->finish_process_race( $files );
		}
	}

	private function prepare_process_race(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * @param array<string,string> $files Race files.
	 */
	private function finish_process_race( array $files ): void {
		global $wpdb;
		foreach ( $files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * @return array<string,string>
	 */
	private function race_files(): array {
		$prefix = sys_get_temp_dir() . '/pwmlang-assignment-race-' . wp_generate_uuid4();

		return array(
			'ready_a'  => $prefix . '-ready-a',
			'ready_b'  => $prefix . '-ready-b',
			'release'  => $prefix . '-release',
			'result_a' => $prefix . '-result-a',
			'result_b' => $prefix . '-result-b',
		);
	}

	/**
	 * @param array<string,mixed> $operation Worker operation.
	 * @return array{0:resource,1:array<int,resource>}
	 */
	private function start_worker( array $operation, string $ready_file, string $release_file, string $result_file ): array {
		global $wpdb;
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-term-assignment-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			(string) get_current_user_id(),
			wp_json_encode( $operation, JSON_THROW_ON_ERROR ),
			$ready_file,
			$release_file,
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

		return array( $process, $pipes );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $worker Worker.
	 */
	private function wait_for_file( string $ready_file, string $result_file, array $worker ): void {
		$deadline = microtime( true ) + 10;
		while ( ! file_exists( $ready_file ) && ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
		if ( file_exists( $result_file ) && ! file_exists( $ready_file ) ) {
			$this->finish_worker( $worker );
			self::fail( 'Worker exited before its checkpoint: ' . wp_json_encode( $this->outcome( $result_file ) ) );
		}
		self::assertFileExists( $ready_file );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $worker Worker.
	 */
	private function finish_worker( array $worker ): void {
		$deadline = microtime( true ) + 15;
		do {
			$status = proc_get_status( $worker[0] );
			if ( false === $status['running'] ) {
				break;
			}
			usleep( 10000 );
		} while ( microtime( true ) < $deadline );
		if ( true === $status['running'] ) {
			proc_terminate( $worker[0], 9 );
			self::fail( 'Assignment race worker exceeded its deadline.' );
		}
		$stdout = stream_get_contents( $worker[1][1] );
		$stderr = stream_get_contents( $worker[1][2] );
		fclose( $worker[1][1] );
		fclose( $worker[1][2] );
		$exit = proc_close( $worker[0] );
		self::assertSame( 0, $exit, $stdout . "\n" . $stderr );
	}

	/**
	 * @param array{0:resource,1:array<int,resource>} $worker Worker.
	 */
	private function terminate_worker( array $worker ): void {
		if ( is_resource( $worker[0] ) ) {
			$status = proc_get_status( $worker[0] );
			if ( $status['running'] ) {
				proc_terminate( $worker[0], 9 );
			}
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function outcome( string $file ): array {
		self::assertFileExists( $file );

		return json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * @return array<int,int>
	 */
	private function assigned_terms( int $post_id ): array {
		global $wpdb;
		$query = $wpdb->prepare(
			'SELECT tt.term_id FROM %i AS tr
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id',
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$post_id,
			'category'
		);

		return array_map( 'intval', $wpdb->get_col( $query ) );
	}
}
