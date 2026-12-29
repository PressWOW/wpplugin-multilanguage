<?php
/**
 * Cross-process term assignment and creation race tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;

/**
 * Verifies serialization across real WordPress connections.
 */
final class Term_Assignment_Race_Integration_Test extends Term_Test_Case {

	use Process_Race_Test_Trait;

	/** @var array<int, int> */
	private array $baseline_post_ids = array();

	/** @var array<int, int> */
	private array $baseline_term_ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->baseline_post_ids = array_map( 'intval', $this->db->get_col( "SELECT ID FROM {$this->db->posts}" ) );
		$this->baseline_term_ids = array_map( 'intval', $this->db->get_col( "SELECT term_id FROM {$this->db->terms}" ) );
	}

	public function tear_down(): void {
		$this->db->query( 'ROLLBACK' );
		After_Commit_Publications::discard_deferred( $this->db );
		$this->db->query( 'SET autocommit = 1' );
		try {
			foreach ( array_diff( array_map( 'intval', $this->db->get_col( "SELECT ID FROM {$this->db->posts}" ) ), $this->baseline_post_ids ) as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			foreach ( array_diff( array_map( 'intval', $this->db->get_col( "SELECT term_id FROM {$this->db->terms}" ) ), $this->baseline_term_ids ) as $term_id ) {
				foreach ( array_map( 'strval', $this->db->get_col( $this->db->prepare( 'SELECT taxonomy FROM %i WHERE term_id = %d', $this->db->term_taxonomy, $term_id ) ) ) as $taxonomy ) {
					wp_delete_term( $term_id, $taxonomy );
				}
			}
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Sync_Engine::OPTION );
			wp_cache_flush();
		} finally {
			$this->db->query( 'SET autocommit = 0' );
			$this->db->query( 'START TRANSACTION' );
		}
		parent::tear_down();
	}

	/** @dataProvider remap_race_provider */
	public function test_remap_cannot_overwrite_a_newer_assignment( bool $fail_remap ): void {
		$post_id = $this->create_post_in_language( 'en' );
		$label   = $fail_remap ? 'Failed' : 'Remap';
		$english = $this->insert_term( $label . ' race English', 'category', 'en' );
		$german  = $this->insert_term( $label . ' race German', 'category', 'de' );
		$newer   = $this->insert_term( $label . ' race newer', 'category', 'de' );
		$this->link_terms( $english, $german, 'de' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $english['term_id'] ), 'category' ) );
		$this->set_post_language( $post_id, 'de' );

		$remap = array_combine( array( 'type', 'post_id', 'old_language', 'new_language' ), array( $fail_remap ? 'remap_failure' : 'remap_success', $post_id, 'en', 'de' ) );
		if ( $fail_remap ) {
			$remap['fail_term_taxonomy_id'] = $german['term_taxonomy_id'];
		}
		$assign   = array_combine( array( 'type', 'post_id', 'term_ids', 'taxonomy' ), array( 'assign', $post_id, array( $newer['term_id'] ), 'category' ) );
		$outcomes = $this->run_assignment_race( $remap, $assign, wait_lock: Term_Assignment_Lock::post_key( $post_id, 'category' ) );

		self::assertTrue( $outcomes[1]['success'] ?? false );
		if ( $fail_remap ) {
			self::assertTrue( $outcomes[0]['failed'] ?? false, wp_json_encode( $outcomes[0] ) );
			self::assertArrayNotHasKey( 'exception', $outcomes[0], wp_json_encode( $outcomes[0] ) );
		}
		self::assertSame( array( $newer['term_id'] ), $this->assigned_term_ids( $post_id ) );
	}

	/** @return array<string, array{bool}> */
	public static function remap_race_provider(): array {
		return array(
			'successful remap'   => array( false ),
			'failed remap retry' => array( true ),
		);
	}

	public function test_assignment_and_term_language_change_cannot_cross_after_preflight(): void {
		$post_id  = $this->create_post_in_language( 'en' );
		$term     = $this->insert_term( 'Language safety race', 'category', 'en' );
		$outcomes = $this->run_assignment_race(
			array_combine( array( 'type', 'term_taxonomy_id', 'language' ), array( 'change_language', $term['term_taxonomy_id'], 'de' ) ),
			array_combine( array( 'type', 'post_id', 'term_ids', 'taxonomy' ), array( 'assign', $post_id, array( $term['term_id'] ), 'category' ) ),
			wait_lock: Term_Assignment_Lock::term_key( $term['term_id'] )
		);

		self::assertTrue( $outcomes[0]['success'] ?? false, wp_json_encode( $outcomes[0] ) );
		self::assertSame( 'pwmlang_term_language_mismatch', $outcomes[1]['error_code'] ?? '', wp_json_encode( $outcomes[1] ) );
		self::assertSame( 'de', $this->term_language( $term['term_id'] ) );
		self::assertSame( array(), $this->assigned_term_ids( $post_id ) );
	}

	public function test_unlink_denies_when_an_uneditable_member_joins_before_the_member_locks(): void {
		$source   = $this->insert_term( 'Capability race source', 'category', 'en' );
		$german   = $this->insert_term( 'Capability race German', 'category', 'de' );
		$newcomer = $this->insert_term( 'Capability race newcomer', 'category', 'fr' );
		$this->link_terms( $source, $german, 'de' );

		$outcomes = $this->run_assignment_race(
			array_combine( array( 'type', 'term_taxonomy_id', 'denied_term_id', 'pause_before_member_lock' ), array( 'unlink', $source['term_taxonomy_id'], $newcomer['term_id'], true ) ),
			between: function () use ( $source, $newcomer ): void {
				self::assertNotWPError( $this->term_mutations->link( $source['term_taxonomy_id'], $newcomer['term_taxonomy_id'], 'fr' ) );
				$this->commit_for_race();
			}
		);

		self::assertSame( 'pwmlang_cannot_edit_affected_term', $outcomes[0]['error_code'] ?? '', wp_json_encode( $outcomes[0] ) );
		self::assertSame(
			array_combine( array( 'de', 'en', 'fr' ), array( $german['term_taxonomy_id'], $source['term_taxonomy_id'], $newcomer['term_taxonomy_id'] ) ),
			$this->translations->get_map( $source['term_taxonomy_id'] )->translations()
		);
	}

	public function test_concurrent_translation_creators_return_the_same_winner(): void {
		$source = $this->insert_term( 'Concurrent creator source', 'category', 'en' );
		$this->db->delete( $this->db->prefix . 'pwmlang_term_translations', array( 'term_taxonomy_id' => $source['term_taxonomy_id'] ), array( '%d' ) );

		$operation = array_combine( array( 'type', 'term_taxonomy_id', 'language' ), array( 'create', $source['term_taxonomy_id'], 'de' ) );
		$outcomes  = $this->run_assignment_race( $operation, $operation, parallel_start: true );

		self::assertTrue( $outcomes[0]['success'] ?? false, wp_json_encode( $outcomes[0] ) );
		self::assertTrue( $outcomes[1]['success'] ?? false, wp_json_encode( $outcomes[1] ) );
		self::assertSame( $outcomes[0]['result'], $outcomes[1]['result'] );
	}

	/** @return array<int, array<string, mixed>> */
	private function run_assignment_race( array $first_op, ?array $second_op = null, ?callable $between = null, ?string $wait_lock = null, bool $parallel_start = false ): array {
		$script = dirname( __DIR__, 3 ) . '/helpers/concurrent-term-assignment-worker.php';

		return $this->with_temp_files(
			5,
			function ( string $ready_a, string $ready_b, string $release, string $result_a, string $result_b ) use ( $script, $first_op, $second_op, $between, $wait_lock, $parallel_start ): array {
				$this->commit_for_race();
				$workers = array( $this->start_worker( $script, $this->worker_args( $first_op, $ready_a, $release, $result_a ) ) );
				if ( null !== $second_op && $parallel_start ) {
					$workers[] = $this->start_worker( $script, $this->worker_args( $second_op, $ready_b, $release, $result_b ) );
				}
				try {
					$this->wait_for_file( $ready_a );
					if ( null !== $between ) {
						$between();
					}
					if ( null !== $second_op ) {
						if ( ! $parallel_start ) {
							$workers[] = $this->start_worker( $script, $this->worker_args( $second_op, $ready_b, $release, $result_b ) );
						}
						$this->wait_for_file( $ready_b );
					}
					if ( null !== $wait_lock ) {
						$this->wait_for_mysql_lock_waiter( $this->assignment_lock_name( $wait_lock ) );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Local IPC release trigger.
					touch( $release );

					foreach ( $workers as $worker ) {
						$done = $this->finish_worker( $worker );
						self::assertSame( 0, $done['exit_code'], $done['stdout'] . "\n" . $done['stderr'] );
					}
					$workers = array();
					return null === $second_op
						? array( $this->read_worker_outcome( $result_a ) )
						: array( $this->read_worker_outcome( $result_a ), $this->read_worker_outcome( $result_b ) );
				} finally {
					foreach ( $workers as $worker ) {
						$this->terminate_worker( $worker );
					}
					$this->db->query( 'START TRANSACTION' );
				}
			}
		);
	}
}
