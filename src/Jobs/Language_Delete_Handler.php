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

final class Language_Delete_Handler implements Job_Handler {

	public const POSTS_PHASE                = 0;
	public const TERMS_PHASE                = 1;
	public const COMMENTS_PHASE             = 2;
	public const POST_MEMBERSHIPS_PHASE     = 3;
	public const TERM_MEMBERSHIPS_PHASE     = 4;
	public const PENDING_REMAPPINGS_PHASE   = 5;
	public const CONTENT_VERIFICATION_PHASE = 6;
	public const OPTION_CLEANUP_PHASE       = 7;
	public const USER_CONTEXT_PHASE         = 8;
	public const JOB_CLEANUP_PHASE          = 9;
	public const FINALIZATION_PHASE         = 10;
	public const FIRST_PHASE                = self::POSTS_PHASE;

	private Cache_Versions $cache_versions;
	private Language_Migration_Helper $helper;
	private Language_Delete_Migrator $migrator;

	public function __construct(
		private Language_Mutation_Commands $languages,
		Job_Store $jobs,
		Option_Value_Repository $options,
		private wpdb $database,
		Pending_Remapping_Migrator $pending_remappings,
		?Nav_Menu_Locations $nav_menus = null
	) {
		$this->cache_versions = new Cache_Versions();
		$this->helper         = new Language_Migration_Helper( $database, $jobs, $options, $pending_remappings, $nav_menus );
		$this->migrator       = new Language_Delete_Migrator( $database, $this->cache_versions );
	}

	public function process( Job $job, int $batch_size ): Job {
		return $this->helper->with_barrier(
			function () use ( $job, $batch_size ): Job {
				$payload     = $job->payload();
				$code        = (string) ( $payload['language'] ?? '' );
				$replacement = (string) ( $payload['replacement'] ?? '' );
				$phase       = (int) ( $payload['phase'] ?? self::FIRST_PHASE );
				$cursor      = (int) ( $payload['phase_cursor'] ?? 0 );
				if ( ! Language_Validator::is_valid_code( $code ) || ! Language_Validator::is_valid_code( $replacement ) || $code === $replacement || self::POSTS_PHASE > $phase || self::FINALIZATION_PHASE < $phase ) {
					throw new RuntimeException( 'The language-deletion job payload is invalid.' );
				}

				$mutation = $this->languages->mutation( $code );
				if ( ! is_array( $mutation ) ) {
					return $job->advance( $job->cursor(), 0, array(), true, 0 );
				}
				if ( 'cancelling' === ( $mutation['state'] ?? '' ) ) {
					if ( 0 < $job->processed() ) {
						throw new RuntimeException( 'A language deletion cannot be cancelled after reassignment has started.' );
					}
					$this->languages->finalize_cancellation( $code );
					return $job->advance( $job->cursor(), 0, array(), true, 0 );
				}

				return match ( $phase ) {
					self::POSTS_PHASE, self::TERMS_PHASE, self::COMMENTS_PHASE => $this->process_objects( $job, $payload, $phase, $code, $replacement, $cursor, $batch_size ),
					self::POST_MEMBERSHIPS_PHASE, self::TERM_MEMBERSHIPS_PHASE => $this->process_memberships( $job, $payload, $phase, self::TERM_MEMBERSHIPS_PHASE === $phase, $code, $replacement, $cursor, $batch_size ),
					self::PENDING_REMAPPINGS_PHASE                             => $this->helper->migrate_pending_remappings( $job, $payload, $phase, $code, $replacement, $cursor, $batch_size ),
					self::CONTENT_VERIFICATION_PHASE                           => 0 < $job->failed()
						? Language_Migration_Helper::advance_phase( $job, $payload, null, true )
						: Language_Migration_Helper::advance_phase( $job, $payload, $this->helper->has_remaining_content( $code ) ? self::POSTS_PHASE : $phase + 1 ),
					self::OPTION_CLEANUP_PHASE                                 => Language_Migration_Helper::run_step( $job, $payload, $phase, fn() => $this->helper->migrate_options_and_menus( $code, null ) ),
					self::USER_CONTEXT_PHASE                                   => Language_Migration_Helper::run_step( $job, $payload, $phase, fn() => $this->helper->migrate_user_contexts( $code, $replacement, 'User language contexts could not be reassigned.' ) ),
					self::JOB_CLEANUP_PHASE                                    => Language_Migration_Helper::advance_phase( $job, $payload, $this->helper->replace_job_references( $code, $replacement, $job->id() ) ? $phase + 1 : null ),
					default                                                    => $this->process_finalization( $job, $payload, $code, $replacement ),
				};
			}
		);
	}

	/** @param array<string, mixed> $payload */
	private function process_objects( Job $job, array $payload, int $phase, string $code, string $replacement, int $cursor, int $batch_size ): Job {
		list( $table_key, $id_column ) = Language_Migration_Helper::CONTENT_TABLES[ $phase ];
		list( $migrate, $after )       = match ( $phase ) {
			self::POSTS_PHASE => array( fn( int $id ): bool => $this->migrator->migrate_post( $id, $code, $replacement, false ), fn() => $this->cache_versions->bump( 'posts' ) ),
			self::TERMS_PHASE => array( fn( int $id ): bool => $this->migrator->migrate_term( $id, $code, $replacement, false ), fn() => $this->cache_versions->bump( 'terms' ) ),
			default           => array( fn( int $id ): bool => $this->migrator->migrate_comment( $id, $code, $replacement, false ), static fn() => wp_cache_set_comments_last_changed() ),
		};
		$ids = $this->helper->fetch_language_batch( $this->helper->content_table( $table_key ), $id_column, $code, $cursor, $batch_size );
		return Language_Migration_Helper::run_id_batch( $job, $payload, $phase, $ids, $migrate, $after );
	}

	/** @param array<string, mixed> $payload */
	private function process_memberships( Job $job, array $payload, int $phase, bool $term_memberships, string $code, string $replacement, int $cursor, int $batch_size ): Job {
		$table         = $this->helper->content_table( $term_memberships ? 'term_translations' : 'post_translations' );
		$object_column = $term_memberships ? 'term_taxonomy_id' : 'post_id';
		$ids           = $term_memberships
		? array_map(
			'intval',
			$this->database->get_col(
				$this->database->prepare(
					'SELECT tr.id FROM %i AS tr LEFT JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.term_id = tr.term_id AND tt.taxonomy = tr.taxonomy WHERE tr.id > %d AND (tr.language = %s OR tt.term_taxonomy_id IS NULL) ORDER BY tr.id ASC LIMIT %d',
					$table,
					$this->database->term_taxonomy,
					$cursor,
					$code,
					$batch_size
				)
			)
		)
		: $this->helper->fetch_language_batch( $table, 'id', $code, $cursor, $batch_size );

		return Language_Migration_Helper::run_id_batch(
			$job,
			$payload,
			$phase,
			$ids,
			fn( int $id ): bool => $this->reassign_membership( $table, $object_column, $term_memberships, $id, $code, $replacement ),
			fn() => $this->cache_versions->bump( $term_memberships ? 'terms' : 'posts' )
		);
	}

	private function reassign_membership( string $table, string $object_column, bool $term_memberships, int $id, string $code, string $replacement ): bool {
		$row_query = $term_memberships
		? $this->database->prepare( 'SELECT group_id, %i AS object_id, term_id, taxonomy, language FROM %i WHERE id = %d', $object_column, $table, $id )
		: $this->database->prepare( 'SELECT group_id, %i AS object_id, language FROM %i WHERE id = %d AND language = %s', $object_column, $table, $id, $code );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by one of the fixed statements above.
		$row = $this->database->get_row( $row_query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			return true;
		}
		$core_exists = $term_memberships
		? Language_Migration_Helper::term_taxonomy_exists( $this->database, (int) $row['object_id'], (int) $row['term_id'], (string) $row['taxonomy'] )
		: null !== $this->database->get_var( $this->database->prepare( 'SELECT 1 FROM %i WHERE ID = %d LIMIT 1', $this->database->posts, (int) $row['object_id'] ) );
		if ( ! $core_exists ) {
			return false !== $this->database->query( $this->database->prepare( 'DELETE FROM %i WHERE id = %d', $table, $id ) );
		}
		return $code !== (string) $row['language'] || Language_Migration_Helper::resolve_membership_slot( $this->database, $table, $id, (string) $row['group_id'], $code, $replacement );
	}

	/** @param array<string, mixed> $payload */
	private function process_finalization( Job $job, array $payload, string $code, string $replacement ): Job {
		if ( $this->helper->has_remaining_content( $code ) ) {
			return Language_Migration_Helper::advance_phase( $job, $payload, self::POSTS_PHASE );
		}
		if ( $this->helper->has_remaining_coordination( $code, $job->id() ) ) {
			return Language_Migration_Helper::advance_phase( $job, $payload, self::PENDING_REMAPPINGS_PHASE );
		}
		$this->languages->finalize_deletion( $code, $replacement );
		flush_rewrite_rules( false );
		wp_cache_flush();
		return Language_Migration_Helper::advance_phase( $job, $payload, null, true );
	}
}
