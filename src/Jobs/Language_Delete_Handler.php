<?php
/**
 * Resumable language deletion by reassignment.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use RuntimeException;
use wpdb;

/**
 * Validates job state and executes one bounded language-deletion phase per batch.
 */
final class Language_Delete_Handler {

	public const POSTS_PHASE = 0;

	public const TERMS_PHASE = 1;

	public const COMMENTS_PHASE = 2;

	public const POST_MEMBERSHIPS_PHASE = 3;

	public const TERM_MEMBERSHIPS_PHASE = 4;

	public const PENDING_REMAPPINGS_PHASE = 5;

	public const CONTENT_VERIFICATION_PHASE = 6;

	public const OPTION_CLEANUP_PHASE = 7;

	public const USER_CONTEXT_PHASE = 8;

	public const JOB_CLEANUP_PHASE = 9;

	public const FINALIZATION_PHASE = 10;

	public const FIRST_PHASE = self::POSTS_PHASE;

	private wpdb $wpdb;

	private Cache_Versions $cache_versions;

	private Language_Mutation_Barrier $barrier;

	private Language_Delete_Migrator $migrator;

	private bool $barrier_active = false;

	public function __construct(
		private Language_Mutation_Commands $languages,
		private Job_Store $jobs,
		private Option_Value_Repository $options,
		wpdb $database,
		private Pending_Remapping_Migrator $pending_remappings,
		private ?Nav_Menu_Locations $nav_menus = null
	) {
		$this->wpdb           = $database;
		$this->cache_versions = new Cache_Versions();
		$this->barrier        = new Language_Mutation_Barrier( $database );
		$this->migrator       = new Language_Delete_Migrator( $database, $this->cache_versions );
	}

	public function process( Job $job, int $batch_size ): Job {
		if ( ! $this->barrier_active ) {
			return $this->barrier->run(
				function () use ( $job, $batch_size ): Job {
					$this->barrier_active = true;
					try {
						return $this->process( $job, $batch_size );
					} finally {
						$this->barrier_active = false;
					}
				}
			);
		}

		$payload     = $job->payload();
		$code        = (string) ( $payload['language'] ?? '' );
		$replacement = (string) ( $payload['replacement'] ?? '' );
		$phase       = (int) ( $payload['phase'] ?? self::FIRST_PHASE );
		$cursor      = (int) ( $payload['phase_cursor'] ?? 0 );
		$this->assert_payload( $code, $replacement, $phase );

		$mutation = $this->languages->mutation( $code );
		if ( ! is_array( $mutation ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		if ( 'cancelling' === ( $mutation['state'] ?? '' ) ) {
			return $this->cancel_untouched( $job, $code );
		}

		return match ( $phase ) {
			self::POSTS_PHASE                => $this->process_objects(
				$job,
				$payload,
				$phase,
				$this->wpdb->posts,
				'ID',
				$code,
				$cursor,
				$batch_size,
				fn( int $id ): bool => $this->migrator->migrate_post( $id, $code, $replacement )
			),
			self::TERMS_PHASE                => $this->process_objects(
				$job,
				$payload,
				$phase,
				$this->wpdb->terms,
				'term_id',
				$code,
				$cursor,
				$batch_size,
				fn( int $id ): bool => $this->migrator->migrate_term( $id, $code, $replacement )
			),
			self::COMMENTS_PHASE             => $this->process_objects(
				$job,
				$payload,
				$phase,
				$this->wpdb->comments,
				'comment_ID',
				$code,
				$cursor,
				$batch_size,
				fn( int $id ): bool => $this->migrator->migrate_comment( $id, $code, $replacement )
			),
			self::POST_MEMBERSHIPS_PHASE     => $this->process_memberships(
				$job,
				$payload,
				$phase,
				$this->wpdb->prefix . 'pwmlang_post_translations',
				'post_id',
				'posts',
				false,
				$code,
				$replacement,
				$cursor,
				$batch_size
			),
			self::TERM_MEMBERSHIPS_PHASE     => $this->process_memberships(
				$job,
				$payload,
				$phase,
				$this->wpdb->prefix . 'pwmlang_term_translations',
				'term_taxonomy_id',
				'terms',
				true,
				$code,
				$replacement,
				$cursor,
				$batch_size
			),
			self::PENDING_REMAPPINGS_PHASE   => $this->process_pending_remappings( $job, $payload, $phase, $code, $replacement, $cursor, $batch_size ),
			self::CONTENT_VERIFICATION_PHASE => $this->process_content_verification( $job, $payload, $phase, $code ),
			self::OPTION_CLEANUP_PHASE       => $this->process_option_cleanup( $job, $payload, $phase, $code ),
			self::USER_CONTEXT_PHASE         => $this->process_user_contexts( $job, $payload, $phase, $code, $replacement ),
			self::JOB_CLEANUP_PHASE          => $this->process_job_cleanup( $job, $payload, $phase, $code, $replacement ),
			self::FINALIZATION_PHASE         => $this->process_finalization( $job, $payload, $code, $replacement ),
			default                          => throw new RuntimeException( 'The language-deletion job payload is invalid.' ),
		};
	}

	private function cancel_untouched( Job $job, string $code ): Job {
		if ( 0 < $job->processed() ) {
			throw new RuntimeException( 'A language deletion cannot be cancelled after reassignment has started.' );
		}
		$this->languages->finalize_cancellation( $code );

		return $job->advance( $job->cursor(), 0, array(), true, 0 );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 * @param callable(int): bool  $migrate Object migration callback.
	 */
	private function process_objects(
		Job $job,
		array $payload,
		int $phase,
		string $table,
		string $id_column,
		string $code,
		int $cursor,
		int $batch_size,
		callable $migrate
	): Job {
		$query = $this->wpdb->prepare(
			'SELECT %i FROM %i WHERE %i > %d AND language = %s ORDER BY %i ASC LIMIT %d',
			$id_column,
			$table,
			$id_column,
			$cursor,
			$code,
			$id_column,
			$batch_size
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$ids = array_map( 'intval', $this->wpdb->get_col( $query ) );
		if ( array() === $ids ) {
			return $this->next_phase( $job, $payload, $phase );
		}

		$failed = array();
		foreach ( $ids as $id ) {
			if ( ! $migrate( $id ) ) {
				$failed[] = $id;
			}
		}

		return $this->batch_progress( $job, $payload, max( $ids ), count( $ids ), count( $ids ) - count( $failed ), $failed );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_memberships(
		Job $job,
		array $payload,
		int $phase,
		string $table,
		string $object_column,
		string $cache_domain,
		bool $term_memberships,
		string $code,
		string $replacement,
		int $cursor,
		int $batch_size
	): Job {
		$query = $term_memberships
		? $this->wpdb->prepare(
			'SELECT tr.id FROM %i AS tr
				LEFT JOIN %i AS tt
					ON tt.term_taxonomy_id = tr.term_taxonomy_id
					AND tt.term_id = tr.term_id
					AND tt.taxonomy = tr.taxonomy
				WHERE tr.id > %d AND (tr.language = %s OR tt.term_taxonomy_id IS NULL)
				ORDER BY tr.id ASC LIMIT %d',
			$table,
			$this->wpdb->term_taxonomy,
			$cursor,
			$code,
			$batch_size
		)
		: $this->wpdb->prepare(
			'SELECT id FROM %i WHERE id > %d AND language = %s ORDER BY id ASC LIMIT %d',
			$table,
			$cursor,
			$code,
			$batch_size
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$ids = array_map( 'intval', $this->wpdb->get_col( $query ) );
		if ( array() === $ids ) {
			return $this->next_phase( $job, $payload, $phase );
		}

		$failed = array();
		foreach ( $ids as $id ) {
			if ( ! $this->reassign_membership( $table, $object_column, $term_memberships, $id, $code, $replacement ) ) {
				$failed[] = $id;
			}
		}
		$this->cache_versions->bump( $cache_domain );

		return $this->batch_progress( $job, $payload, max( $ids ), count( $ids ), count( $ids ) - count( $failed ), $failed );
	}

	private function reassign_membership(
		string $table,
		string $object_column,
		bool $term_memberships,
		int $id,
		string $code,
		string $replacement
	): bool {
		$row_query = $term_memberships
		? $this->wpdb->prepare(
			'SELECT group_id, %i AS object_id, term_id, taxonomy, language FROM %i WHERE id = %d',
			$object_column,
			$table,
			$id
		)
		: $this->wpdb->prepare(
			'SELECT group_id, %i AS object_id, language FROM %i WHERE id = %d AND language = %s',
			$object_column,
			$table,
			$id,
			$code
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $row_query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			return true;
		}

		$core_query = $term_memberships
		? $this->wpdb->prepare(
			'SELECT 1 FROM %i WHERE term_taxonomy_id = %d AND term_id = %d AND taxonomy = %s LIMIT 1',
			$this->wpdb->term_taxonomy,
			(int) $row['object_id'],
			(int) $row['term_id'],
			(string) $row['taxonomy']
		)
		: $this->wpdb->prepare( 'SELECT 1 FROM %i WHERE ID = %d LIMIT 1', $this->wpdb->posts, (int) $row['object_id'] );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( null === $this->wpdb->get_var( $core_query ) ) {
			$delete = $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $table, $id );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			return false !== $this->wpdb->query( $delete );
		}
		if ( $code !== (string) $row['language'] ) {
			return true;
		}

		$occupied_query = $this->wpdb->prepare(
			'SELECT 1 FROM %i WHERE group_id = %s AND language = %s AND id <> %d LIMIT 1',
			$table,
			$row['group_id'],
			$replacement,
			$id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$occupied = null !== $this->wpdb->get_var( $occupied_query );
		$query    = $occupied
		? $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND language = %s', $table, $id, $code )
		: $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE id = %d AND language = %s', $table, $replacement, $id, $code );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return false !== $this->wpdb->query( $query );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_pending_remappings(
		Job $job,
		array $payload,
		int $phase,
		string $code,
		string $replacement,
		int $cursor,
		int $batch_size
	): Job {
		$result = $this->pending_remappings->migrate_batch( $code, $replacement, $cursor, $batch_size );
		if ( 0 === $result['scanned'] ) {
			return $this->next_phase( $job, $payload, $phase );
		}

		return $this->batch_progress( $job, $payload, $result['cursor'], $result['scanned'], $result['scanned'] );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_content_verification( Job $job, array $payload, int $phase, string $code ): Job {
		if ( 0 < $job->failed() ) {
			return $this->finish_phase( $job, $payload );
		}

		return $this->has_remaining_content( $code )
		? $this->restart_phase( $job, $payload, self::POSTS_PHASE )
		: $this->next_phase( $job, $payload, $phase );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_option_cleanup( Job $job, array $payload, int $phase, string $code ): Job {
		$this->options->migrate_language( $code, null );
		$this->nav_menus?->migrate_language( $code, null );

		return $this->next_phase( $job, $payload, $phase );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_user_contexts(
		Job $job,
		array $payload,
		int $phase,
		string $code,
		string $replacement
	): Job {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET meta_value = %s WHERE meta_key = %s AND meta_value = %s',
			$this->wpdb->usermeta,
			$replacement,
			'pwmlang_admin_language',
			$code
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( false === $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'User language contexts could not be reassigned.' );
		}
		wp_cache_flush_group( 'user_meta' );

		return $this->next_phase( $job, $payload, $phase );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_job_cleanup(
		Job $job,
		array $payload,
		int $phase,
		string $code,
		string $replacement
	): Job {
		return $this->jobs->replace_language_references( $code, $replacement, $job->id() )
		? $this->next_phase( $job, $payload, $phase )
		: $this->wait_phase( $job, $payload );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function process_finalization(
		Job $job,
		array $payload,
		string $code,
		string $replacement
	): Job {
		if ( $this->has_remaining_content( $code ) ) {
			return $this->restart_phase( $job, $payload, self::POSTS_PHASE );
		}
		if ( $this->has_remaining_coordination_state( $code, $job->id() ) ) {
			return $this->restart_phase( $job, $payload, self::PENDING_REMAPPINGS_PHASE );
		}

		$this->languages->finalize_deletion( $code, $replacement );
		flush_rewrite_rules( false );
		wp_cache_flush();

		return $this->finish_phase( $job, $payload );
	}

	private function has_remaining_content( string $code ): bool {
		foreach (
			array(
				$this->wpdb->posts,
				$this->wpdb->terms,
				$this->wpdb->comments,
				$this->wpdb->prefix . 'pwmlang_post_translations',
				$this->wpdb->prefix . 'pwmlang_term_translations',
			) as $table
		) {
			$query = $this->wpdb->prepare( 'SELECT 1 FROM %i WHERE language = %s LIMIT 1', $table, $code );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( null !== $this->wpdb->get_var( $query ) ) {
				return true;
			}
		}

		return false;
	}

	private function has_remaining_coordination_state( string $code, string $job_id ): bool {
		if (
			$this->pending_remappings->has_reference( $code )
			|| $this->options->has_language( $code )
			|| true === $this->nav_menus?->has_language( $code )
		) {
			return true;
		}
		$query = $this->wpdb->prepare(
			'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1',
			$this->wpdb->usermeta,
			'pwmlang_admin_language',
			$code
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return null !== $this->wpdb->get_var( $query ) || $this->jobs->has_language_reference( $code, $job_id );
	}

	/**
	 * @param array<string, mixed> $payload    Current handler payload.
	 * @param array<int, int>      $failed_ids Failed object IDs.
	 */
	private function batch_progress(
		Job $job,
		array $payload,
		int $phase_cursor,
		int $processed,
		int $succeeded,
		array $failed_ids = array()
	): Job {
		$payload['phase_cursor'] = $phase_cursor;

		return $job->advance_with_payload(
			$payload,
			$job->cursor() + $processed,
			$succeeded,
			$failed_ids,
			false,
			$processed
		);
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function next_phase( Job $job, array $payload, int $phase ): Job {
		$payload['phase']        = $phase + 1;
		$payload['phase_cursor'] = 0;

		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function restart_phase( Job $job, array $payload, int $target_phase ): Job {
		$payload['phase']        = $target_phase;
		$payload['phase_cursor'] = 0;

		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function wait_phase( Job $job, array $payload ): Job {
		$payload['phase_cursor'] = 0;

		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
	}

	/**
	 * @param array<string, mixed> $payload Current handler payload.
	 */
	private function finish_phase( Job $job, array $payload ): Job {
		$payload['phase_cursor'] = 0;

		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), true, 0 );
	}

	private function assert_payload( string $code, string $replacement, int $phase ): void {
		if (
			1 !== preg_match( '/^[a-z]{2}$/D', $code )
			|| 1 !== preg_match( '/^[a-z]{2}$/D', $replacement )
			|| $code === $replacement
			|| self::POSTS_PHASE > $phase
			|| self::FINALIZATION_PHASE < $phase
		) {
			throw new RuntimeException( 'The language-deletion job payload is invalid.' );
		}
	}
}
