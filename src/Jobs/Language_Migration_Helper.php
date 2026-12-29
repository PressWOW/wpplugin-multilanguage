<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\{Content\Pending_Remapping_Migrator, Languages\Language_Mutation_Barrier, Menus\Nav_Menu_Locations, Options\Option_Value_Repository};
use RuntimeException;
use wpdb;

final class Language_Migration_Helper {

	public const CONTENT_TABLES = array( array( 'posts', 'ID' ), array( 'terms', 'term_id' ), array( 'comments', 'comment_ID' ), array( 'post_translations', 'id' ), array( 'term_translations', 'id' ) );

	private Language_Mutation_Barrier $barrier;
	private bool $barrier_active = false;

	public function __construct( private wpdb $wpdb, private Job_Store $jobs, private Option_Value_Repository $options, private Pending_Remapping_Migrator $pending_remappings, private ?Nav_Menu_Locations $nav_menus = null ) {
		$this->barrier = new Language_Mutation_Barrier( $wpdb );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function with_barrier( callable $operation ): mixed {
		if ( $this->barrier_active ) {
			return $operation();
		}
		return $this->barrier->run(
			function () use ( $operation ) {
				$this->barrier_active = true;
				try {
					return $operation();
				} finally {
					$this->barrier_active = false;
				}
			}
		);
	}

	public function content_table( string $key ): string {
		return match ( $key ) {
			'posts'    => $this->wpdb->posts,
			'terms'    => $this->wpdb->terms,
			'comments' => $this->wpdb->comments,
			default    => $this->wpdb->prefix . 'pwmlang_' . $key,
		};
	}

	/** @return array<int, int> */
	public function fetch_language_batch( string $table, string $id_column, string $language, int $cursor, int $limit ): array {
		$wpdb = $this->wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i > %d AND language = %s ORDER BY %i ASC LIMIT %d', $id_column, $table, $id_column, $cursor, $language, $id_column, $limit ) ) );
	}
	/** @param array<string, mixed> $payload */
	public function migrate_pending_remappings( Job $job, array $payload, int $phase, string $source, string $target, int $cursor, int $batch_size ): Job {
		$result = $this->pending_remappings->migrate_batch( $source, $target, $cursor, $batch_size );
		return 0 === $result['scanned'] ? self::advance_phase( $job, $payload, $phase + 1 ) : self::advance_batch( $job, $payload, $result['cursor'], $result['scanned'], $result['scanned'] );
	}
	public function migrate_options_and_menus( string $source, ?string $target ): void {
		$this->options->migrate_language( $source, $target );
		$this->nav_menus?->migrate_language( $source, $target );
	}
	public function migrate_user_contexts( string $source, string $target, string $error_message ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_key = %s AND meta_value = %s', $wpdb->usermeta, $target, 'pwmlang_admin_language', $source ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error message.
			throw new RuntimeException( $error_message );
		}
		wp_cache_flush_group( 'user_meta' );
	}
	public function replace_job_references( string $source, string $target, string $exclude_id ): bool {
		return $this->jobs->replace_language_references( $source, $target, $exclude_id );
	}
	public function has_remaining_content( string $code ): bool {
		$wpdb = $this->wpdb;
		return array_any( self::CONTENT_TABLES, fn( array $t ): bool => null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE language = %s LIMIT 1', $this->content_table( $t[0] ), $code ) ) );
	}
	public function has_remaining_coordination( string $code, string $job_id ): bool {
		$wpdb = $this->wpdb;
		return $this->pending_remappings->has_reference( $code ) || $this->options->has_language( $code ) || true === $this->nav_menus?->has_language( $code ) || null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1', $wpdb->usermeta, 'pwmlang_admin_language', $code ) ) || $this->jobs->has_language_reference( $code, $job_id );
	}

	public static function resolve_membership_slot( wpdb $wpdb, string $table, int $row_id, string $group_id, string $language, string $replacement ): bool {
		$occupied = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %s AND language = %s AND id <> %d LIMIT 1', $table, $group_id, $replacement, $row_id ) );
		return false !== ( $occupied ? $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND language = %s', $table, $row_id, $language ) ) : $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE id = %d AND language = %s', $table, $replacement, $row_id, $language ) ) );
	}
	public static function term_taxonomy_exists( wpdb $wpdb, int $term_taxonomy_id, int $term_id, string $taxonomy ): bool {
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE term_taxonomy_id = %d AND term_id = %d AND taxonomy = %s LIMIT 1', $wpdb->term_taxonomy, $term_taxonomy_id, $term_id, $taxonomy ) );
	}
	/**
	 * @param array<string, mixed> $payload
	 * @param array<int, int>      $ids
	 * @param callable(int): bool  $migrate
	 * @param callable(): mixed    $after_batch
	 */
	public static function run_id_batch( Job $job, array $payload, int $phase, array $ids, callable $migrate, callable $after_batch ): Job {
		if ( array() === $ids ) {
			return self::advance_phase( $job, $payload, $phase + 1 );
		}
		$failed = array_values( array_filter( $ids, static fn( int $id ): bool => ! $migrate( $id ) ) );
		$after_batch();
		return self::advance_batch( $job, $payload, max( $ids ), count( $ids ), count( $ids ) - count( $failed ), $failed );
	}
	/**
	 * @param array<string, mixed> $payload
	 * @param callable(): mixed    $step
	 */
	public static function run_step( Job $job, array $payload, int $phase, callable $step ): Job {
		$step();
		return self::advance_phase( $job, $payload, $phase + 1 );
	}
	/**
	 * @param array<string, mixed> $payload
	 * @param array<int, int>      $failed_ids
	 */
	public static function advance_batch( Job $job, array $payload, int $phase_cursor, int $processed, int $succeeded, array $failed_ids = array() ): Job {
		$payload['phase_cursor'] = $phase_cursor;
		return $job->advance_with_payload( $payload, $job->cursor() + $processed, $succeeded, $failed_ids, false, $processed );
	}
	/** @param array<string, mixed> $payload */
	public static function advance_phase( Job $job, array $payload, ?int $target_phase = null, bool $complete = false ): Job {
		if ( null !== $target_phase ) {
			$payload['phase'] = $target_phase;
		}
		$payload['phase_cursor'] = 0;
		return $job->advance_with_payload( $payload, $job->cursor() + 1, 0, array(), $complete, 0 );
	}
}
