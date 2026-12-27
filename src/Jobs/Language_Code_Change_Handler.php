<?php
/**
 * Resumable language-code migration.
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
 * Migrates every persisted code while the old code remains canonical.
 */
final class Language_Code_Change_Handler {

	private const PHASES = array(
		array( 'posts', 'ID' ),
		array( 'terms', 'term_id' ),
		array( 'comments', 'comment_ID' ),
		array( 'post_translations', 'id' ),
		array( 'term_translations', 'id' ),
	);

	private wpdb $wpdb;

	private Cache_Versions $cache_versions;

	private Language_Mutation_Barrier $barrier;

	private Pending_Remapping_Migrator $pending_remappings;

	private bool $barrier_active = false;

	public function __construct(
		private Language_Mutation_Commands $languages,
		private Job_Store $jobs,
		private Option_Value_Repository $options,
		wpdb $database,
		Pending_Remapping_Migrator $pending_remappings,
		private ?Nav_Menu_Locations $nav_menus = null
	) {
		$this->wpdb               = $database;
		$this->cache_versions     = new Cache_Versions();
		$this->barrier            = new Language_Mutation_Barrier( $database );
		$this->pending_remappings = $pending_remappings;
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
		$payload = $job->payload();
		$old     = (string) ( $payload['old_code'] ?? '' );
		$new     = (string) ( $payload['new_code'] ?? '' );
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $old ) || 1 !== preg_match( '/^[a-z]{2}$/D', $new ) || $new === $old ) {
			throw new RuntimeException( 'The language-code job payload is invalid.' );
		}

		$mutation   = $this->languages->mutation( $old );
		$cancelling = is_array( $mutation ) && 'cancelling' === ( $mutation['state'] ?? '' );
		$direction  = $cancelling ? 'inverse' : 'forward';
		if ( ! is_array( $mutation ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		if ( ( $payload['direction'] ?? 'forward' ) !== $direction ) {
			$payload['direction']    = $direction;
			$payload['phase']        = 0;
			$payload['phase_cursor'] = 0;
			return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
		}

		$source = 'inverse' === $direction ? $new : $old;
		$target = 'inverse' === $direction ? $old : $new;
		$phase  = (int) ( $payload['phase'] ?? 0 );
		$cursor = (int) ( $payload['phase_cursor'] ?? 0 );

		if ( $phase < count( self::PHASES ) ) {
			list( $table_key, $id_column ) = self::PHASES[ $phase ];
			$table                         = match ( $table_key ) {
				'posts' => $this->wpdb->posts,
				'terms' => $this->wpdb->terms,
				'comments' => $this->wpdb->comments,
				default => $this->wpdb->prefix . 'pwmlang_' . $table_key,
			};
			$query = $this->wpdb->prepare(
				'SELECT %i FROM %i WHERE %i > %d AND language = %s ORDER BY %i ASC LIMIT %d',
				$id_column,
				$table,
				$id_column,
				$cursor,
				$source,
				$id_column,
				$batch_size
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$ids = array_map( 'intval', $this->wpdb->get_col( $query ) );
			if ( array() === $ids ) {
				return $this->next_phase( $job, $payload );
			}
			$failed = array();
			foreach ( $ids as $id ) {
				$update = $this->wpdb->prepare(
					'UPDATE %i SET language = %s WHERE %i = %d AND language = %s',
					$table,
					$target,
					$id_column,
					$id,
					$source
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				if ( false === $this->wpdb->query( $update ) ) {
					$failed[] = $id;
				}
			}
			$payload['phase_cursor'] = max( $ids );
			$this->invalidate_phase( $table_key, $ids );

			return $job->advance_with_payload(
				$payload,
				$job->cursor() + count( $ids ),
				count( $ids ) - count( $failed ),
				$failed,
				false,
				count( $ids )
			);
		}

		if ( 5 === $phase ) {
			$result = $this->pending_remappings->migrate_batch( $source, $target, $cursor, $batch_size );
			if ( 0 === $result['scanned'] ) {
				return $this->next_phase( $job, $payload );
			}
			$payload['phase_cursor'] = $result['cursor'];

			return $job->advance_with_payload(
				$payload,
				$job->cursor() + $result['scanned'],
				$result['scanned'],
				array(),
				false,
				$result['scanned']
			);
		}
		if ( 6 === $phase ) {
			$this->options->migrate_language( $source, $target );
			$this->nav_menus?->migrate_language( $source, $target );
			return $this->next_phase( $job, $payload );
		}
		if ( 7 === $phase ) {
			$query = $this->wpdb->prepare(
				'UPDATE %i SET meta_value = %s WHERE meta_key = %s AND meta_value = %s',
				$this->wpdb->usermeta,
				$target,
				'pwmlang_admin_language',
				$source
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $query ) ) {
				throw new RuntimeException( 'User language contexts could not be migrated.' );
			}
			wp_cache_flush_group( 'user_meta' );
			return $this->next_phase( $job, $payload );
		}
		if ( 8 === $phase ) {
			$this->jobs->replace_language_references( $source, $target, $job->id() );
			return $this->next_phase( $job, $payload );
		}
		if ( 9 === $phase ) {
			if ( 0 < $job->failed() ) {
				return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), true, 0 );
			}
			$remaining = ( function () use ( $direction, $old, $new, $source, $job ): bool {
				if ( 'forward' === $direction ) {
					$this->languages->prepare_code_finalization( $old, $new );
				}
				if ( $this->has_remaining( $source, $job->id() ) ) {
					return true;
				}
				if ( 'inverse' === $direction ) {
					$this->languages->finalize_cancellation( $old );
				} else {
					$this->languages->finalize_code_change( $old, $new );
				}

					return false;
			} )();
			if ( $remaining ) {
				$payload['phase']        = 0;
				$payload['phase_cursor'] = 0;
				return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
			}
			flush_rewrite_rules( false );
			wp_cache_flush();

			return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), true, 0 );
		}

		throw new RuntimeException( 'The language-code job phase is invalid.' );
	}

	/**
	 * @param array<string, mixed> $payload Current handler state.
	 */
	private function next_phase( Job $job, array $payload ): Job {
		$payload['phase']        = (int) ( $payload['phase'] ?? 0 ) + 1;
		$payload['phase_cursor'] = 0;

		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), false, 0 );
	}

	private function has_remaining( string $code, string $job_id ): bool {
		foreach ( self::PHASES as list( $table_key ) ) {
			$table = match ( $table_key ) {
				'posts' => $this->wpdb->posts,
				'terms' => $this->wpdb->terms,
				'comments' => $this->wpdb->comments,
				default => $this->wpdb->prefix . 'pwmlang_' . $table_key,
			};
			$query = $this->wpdb->prepare( 'SELECT 1 FROM %i WHERE language = %s LIMIT 1', $table, $code );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( null !== $this->wpdb->get_var( $query ) ) {
				return true;
			}
		}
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
		if ( null !== $this->wpdb->get_var( $query ) ) {
			return true;
		}
		return $this->jobs->has_language_reference( $code, $job_id );
	}

	/**
	 * @param array<int, int> $ids Changed row IDs.
	 */
	private function invalidate_phase( string $phase, array $ids ): void {
		if ( 'posts' === $phase ) {
			foreach ( $ids as $id ) {
				clean_post_cache( $id );
			}
		} elseif ( 'terms' === $phase ) {
			clean_term_cache( $ids );
		} elseif ( 'comments' === $phase ) {
			clean_comment_cache( $ids );
			wp_cache_set_comments_last_changed();
		} else {
			$this->cache_versions->bump( 'post_translations' === $phase ? 'posts' : 'terms' );
		}
	}
}
