<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Languages\{Language_Mutation_Commands, Language_Validator};
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use RuntimeException;
use wpdb;

final class Language_Code_Change_Handler implements Job_Handler {

	private Cache_Versions $cache_versions;
	private Language_Migration_Helper $helper;

	public function __construct( private Language_Mutation_Commands $languages, Job_Store $jobs, Option_Value_Repository $options, private wpdb $database, Pending_Remapping_Migrator $pending_remappings, ?Nav_Menu_Locations $nav_menus = null ) {
		$this->cache_versions = new Cache_Versions();
		$this->helper         = new Language_Migration_Helper( $database, $jobs, $options, $pending_remappings, $nav_menus );
	}

	public function process( Job $job, int $batch_size ): Job {
		return $this->helper->with_barrier(
			function () use ( $job, $batch_size ): Job {
				$payload = $job->payload();
				$old     = (string) ( $payload['old_code'] ?? '' );
				$new     = (string) ( $payload['new_code'] ?? '' );
				if ( ! Language_Validator::is_valid_code( $old ) || ! Language_Validator::is_valid_code( $new ) || $new === $old ) {
					throw new RuntimeException( 'The language-code job payload is invalid.' );
				}
				$mutation = $this->languages->mutation( $old );
				if ( ! is_array( $mutation ) ) {
					return $job->advance( $job->cursor(), 0, array(), true, 0 );
				}
				$direction = 'cancelling' === ( $mutation['state'] ?? '' ) ? 'inverse' : 'forward';
				if ( ( $payload['direction'] ?? 'forward' ) !== $direction ) {
					$payload['direction'] = $direction;
					return Language_Migration_Helper::advance_phase( $job, $payload, 0 );
				}
				$source = 'inverse' === $direction ? $new : $old;
				$target = 'inverse' === $direction ? $old : $new;
				$phase  = (int) ( $payload['phase'] ?? 0 );
				$cursor = (int) ( $payload['phase_cursor'] ?? 0 );

				if ( 0 <= $phase && $phase < count( Language_Migration_Helper::CONTENT_TABLES ) ) {
					return $this->migrate_table_phase( $job, $payload, $phase, $source, $target, $cursor, $batch_size );
				}
				return match ( $phase ) {
					5       => $this->helper->migrate_pending_remappings( $job, $payload, $phase, $source, $target, $cursor, $batch_size ),
					6       => Language_Migration_Helper::run_step( $job, $payload, $phase, fn() => $this->helper->migrate_options_and_menus( $source, $target ) ),
					7       => Language_Migration_Helper::run_step( $job, $payload, $phase, fn() => $this->helper->migrate_user_contexts( $source, $target, 'User language contexts could not be migrated.' ) ),
					8       => Language_Migration_Helper::run_step( $job, $payload, $phase, fn() => $this->helper->replace_job_references( $source, $target, $job->id() ) ),
					9       => $this->finalize_phase( $job, $payload, $direction, $old, $new, $source ),
					default => throw new RuntimeException( 'The language-code job phase is invalid.' ),
				};
			}
		);
	}

	/** @param array<string, mixed> $payload */
	private function migrate_table_phase( Job $job, array $payload, int $phase, string $source, string $target, int $cursor, int $batch_size ): Job {
		list( $table_key, $id_column ) = Language_Migration_Helper::CONTENT_TABLES[ $phase ];
		$table                         = $this->helper->content_table( $table_key );
		$ids                           = $this->helper->fetch_language_batch( $table, $id_column, $source, $cursor, $batch_size );
		$wpdb                          = $this->database;
		return Language_Migration_Helper::run_id_batch(
			$job,
			$payload,
			$phase,
			$ids,
			static fn( int $id ): bool => false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE %i = %d AND language = %s', $table, $target, $id_column, $id, $source ) ),
			fn() => $this->invalidate_phase( $table_key, $ids )
		);
	}

	/** @param array<string, mixed> $payload */
	private function finalize_phase( Job $job, array $payload, string $direction, string $source_code, string $target_code, string $source ): Job {
		if ( 0 < $job->failed() ) {
			return Language_Migration_Helper::advance_phase( $job, $payload, null, true );
		}
		if ( 'forward' === $direction ) {
			$this->languages->prepare_code_finalization( $source_code, $target_code );
		}
		if ( $this->helper->has_remaining_content( $source ) || $this->helper->has_remaining_coordination( $source, $job->id() ) ) {
			return Language_Migration_Helper::advance_phase( $job, $payload, 0 );
		}
		if ( 'inverse' === $direction ) {
			$this->languages->finalize_cancellation( $source_code );
		} else {
			$this->languages->finalize_code_change( $source_code, $target_code );
		}
		flush_rewrite_rules( false );
		wp_cache_flush();
		return Language_Migration_Helper::advance_phase( $job, $payload, null, true );
	}

	/** @param array<int, int> $ids */
	private function invalidate_phase( string $phase, array $ids ): void {
		if ( 'posts' === $phase ) {
			array_map( 'clean_post_cache', $ids );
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
