<?php
/**
 * Default-language type backfill handler.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use Closure;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use RuntimeException;
use wpdb;

/**
 * Assigns directly to core language columns in bounded, cursor-based batches.
 */
final class Type_Backfill_Handler {

	private wpdb $wpdb;

	private ?Closure $before_write;

	private ?Closure $after_write;

	/**
	 * Constructor.
	 *
	 * @param callable(int): bool|null $before_write Failure-test seam.
	 * @param callable(int): void|null $after_write  Lifecycle race-test seam.
	 */
	public function __construct(
		private Linked_Backfill_Coordinator $backfills,
		wpdb $database,
		?callable $before_write = null,
		?callable $after_write = null
	) {
		$this->wpdb         = $database;
		$this->before_write = null === $before_write ? null : Closure::fromCallable( $before_write );
		$this->after_write  = null === $after_write ? null : Closure::fromCallable( $after_write );
	}

	/**
	 * Process one bounded job batch.
	 */
	public function process( Job $job, int $batch_size ): Job {
		$payload    = $job->payload();
		$kind       = (string) ( $payload['object_kind'] ?? '' );
		$type       = (string) ( $payload['object_type'] ?? '' );
		$code       = (string) ( $payload['language'] ?? '' );
		$generation = (string) ( $payload['generation'] ?? '' );

		if (
			! in_array( $kind, array( 'post', 'term' ), true )
			|| '' === $type
			|| 1 !== preg_match( '/^[a-z]{2}$/D', $code )
			|| 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $generation )
		) {
			throw new RuntimeException( 'The type backfill payload is invalid.' );
		}

		if ( ! $this->generation_is_current( $kind, $type, $generation ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		if ( 'post' === $kind ) {
			return $this->process_post_type( $job, $type, $code, $generation, $batch_size );
		}

		$page = $this->term_page( $type, $job->cursor(), $batch_size );

		if ( array() === $page['scanned_ids'] ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		$succeeded = 0;
		$failed    = array();
		$processed = 0;
		foreach ( $page['eligible_ids'] as $id ) {
			if ( ! $this->generation_is_current( $kind, $type, $generation ) ) {
				return $job->advance( $page['cursor'], $succeeded, $failed, true, $processed );
			}

			++$processed;
			if ( null !== $this->before_write && ! ( $this->before_write )( $id ) ) {
				$failed[] = $id;
				continue;
			}

			$changed = $this->assign( $kind, $id, $code );
			if ( false !== $changed ) {
				++$succeeded;
				if ( 0 < $changed ) {
					$this->clean_object_cache( $kind, $type, $id );
				}
			} else {
				$failed[] = $id;
			}

			if ( null !== $this->after_write ) {
				( $this->after_write )( $id );
			}
			if ( ! $this->generation_is_current( $kind, $type, $generation ) ) {
				return $job->advance( $page['cursor'], $succeeded, $failed, true, $processed );
			}
		}

		$complete = count( $page['scanned_ids'] ) < $batch_size;

		return $job->advance( $page['cursor'], $succeeded, $failed, $complete, $processed );
	}

	/**
	 * Backfill posts first, then their neutral comments with an independent cursor.
	 */
	private function process_post_type(
		Job $job,
		string $post_type,
		string $code,
		string $generation,
		int $batch_size
	): Job {
		$payload      = $job->payload();
		$phase        = (int) ( $payload['phase'] ?? 0 );
		$phase_cursor = (int) ( $payload['phase_cursor'] ?? ( 0 === $phase ? $job->cursor() : 0 ) );
		$page         = 0 === $phase
		? $this->post_page( $post_type, $phase_cursor, $batch_size )
		: $this->comment_page( $post_type, $phase_cursor, $batch_size );

		$succeeded = 0;
		$failed    = array();
		$processed = 0;
		foreach ( $page['eligible_ids'] as $id ) {
			if ( ! $this->generation_is_current( 'post', $post_type, $generation ) ) {
				return $job->advance_with_payload( $payload, $job->cursor(), $succeeded, $failed, true, $processed );
			}

			++$processed;
			if ( null !== $this->before_write && ! ( $this->before_write )( $id ) ) {
				$failed[] = $id;
				continue;
			}

			$changed = 0 === $phase
			? $this->assign( 'post', $id, $code )
			: $this->assign_comment( $id );
			if ( false === $changed ) {
				$failed[] = $id;
			} else {
				++$succeeded;
				if ( 0 < $changed ) {
					0 === $phase
					? $this->clean_object_cache( 'post', $post_type, $id )
					: clean_comment_cache( $id );
				}
			}

			if ( null !== $this->after_write ) {
				( $this->after_write )( $id );
			}
		}

		$phase_complete          = count( $page['scanned_ids'] ) < $batch_size;
		$payload['phase_cursor'] = $page['cursor'];
		if ( 0 === $phase && $phase_complete ) {
			$payload['phase']        = 1;
			$payload['phase_cursor'] = 0;
			$phase_complete          = false;
		}
		$cursor = 0 === $phase
		? max( $job->cursor(), $page['cursor'] )
		: $job->cursor() + count( $page['scanned_ids'] );

		return $job->advance_with_payload( $payload, $cursor, $succeeded, $failed, $phase_complete, $processed );
	}

	/**
	 * Scan one bounded primary-key window, then select eligible posts in memory.
	 *
	 * @return array{scanned_ids: array<int, int>, eligible_ids: array<int, int>, cursor: int}
	 */
	private function post_page( string $post_type, int $cursor, int $limit ): array {
		$query = $this->wpdb->prepare(
			'SELECT ID, post_type, language FROM %i FORCE INDEX (PRIMARY) WHERE ID > %d ORDER BY ID ASC LIMIT %d',
			$this->wpdb->posts,
			$cursor,
			$limit
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows         = $this->wpdb->get_results( $query, ARRAY_A );
		$scanned_ids  = array();
		$eligible_ids = array();
		foreach ( $rows as $row ) {
			$id            = (int) $row['ID'];
			$scanned_ids[] = $id;
			if ( $post_type === $row['post_type'] && null === $row['language'] ) {
				$eligible_ids[] = $id;
			}
		}

		return array(
			'scanned_ids'  => $scanned_ids,
			'eligible_ids' => $eligible_ids,
			'cursor'       => array() === $scanned_ids ? $cursor : max( $scanned_ids ),
		);
	}

	/**
	 * Scan neutral comments whose parent now has a durable linked language.
	 *
	 * @return array{scanned_ids: array<int, int>, eligible_ids: array<int, int>, cursor: int}
	 */
	private function comment_page( string $post_type, int $cursor, int $limit ): array {
		$query = $this->wpdb->prepare(
			'SELECT comments.comment_ID
			FROM %i AS comments
			INNER JOIN %i AS posts ON posts.ID = comments.comment_post_ID
			WHERE comments.comment_ID > %d
				AND comments.language IS NULL
				AND posts.post_type = %s
				AND posts.language IS NOT NULL
			ORDER BY comments.comment_ID ASC
			LIMIT %d',
			$this->wpdb->comments,
			$this->wpdb->posts,
			$cursor,
			$post_type,
			$limit
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$ids = array_map( 'intval', $this->wpdb->get_col( $query ) );

		return array(
			'scanned_ids'  => $ids,
			'eligible_ids' => $ids,
			'cursor'       => array() === $ids ? $cursor : max( $ids ),
		);
	}

	/**
	 * Scan one bounded term primary-key window and resolve taxonomy in one bounded lookup.
	 *
	 * @return array{scanned_ids: array<int, int>, eligible_ids: array<int, int>, cursor: int}
	 */
	private function term_page( string $taxonomy, int $cursor, int $limit ): array {
		$query = $this->wpdb->prepare(
			'SELECT term_id, language FROM %i FORCE INDEX (PRIMARY) WHERE term_id > %d ORDER BY term_id ASC LIMIT %d',
			$this->wpdb->terms,
			$cursor,
			$limit
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows        = $this->wpdb->get_results( $query, ARRAY_A );
		$scanned_ids = array_map( 'intval', array_column( $rows, 'term_id' ) );
		if ( array() === $scanned_ids ) {
			return array(
				'scanned_ids'  => array(),
				'eligible_ids' => array(),
				'cursor'       => $cursor,
			);
		}

		$placeholders = implode( ', ', array_fill( 0, count( $scanned_ids ), '%d' ) );
		$sql          = "SELECT DISTINCT term_id FROM %i WHERE taxonomy = %s AND term_id IN ({$placeholders})";
		$arguments    = array_merge( array( $this->wpdb->term_taxonomy, $taxonomy ), $scanned_ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only fixed text plus a bounded generated placeholder list.
		$query = $this->wpdb->prepare( $sql, $arguments );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above from a bounded placeholder list.
		$taxonomy_ids = array_map( 'intval', $this->wpdb->get_col( $query ) );
		$eligible_ids = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['term_id'];
			if ( null === $row['language'] && in_array( $id, $taxonomy_ids, true ) ) {
				$eligible_ids[] = $id;
			}
		}

		return array(
			'scanned_ids'  => $scanned_ids,
			'eligible_ids' => $eligible_ids,
			'cursor'       => max( $scanned_ids ),
		);
	}

	/**
	 * Assign only rows that remain unassigned.
	 */
	private function assign( string $kind, int $id, string $code ): int|false {
		$table  = 'post' === $kind ? $this->wpdb->posts : $this->wpdb->terms;
		$id_col = 'post' === $kind ? 'ID' : 'term_id';
		$query  = $this->wpdb->prepare(
			'UPDATE %i SET language = %s WHERE %i = %d AND language IS NULL',
			$table,
			$code,
			$id_col,
			$id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $this->wpdb->query( $query );

		return false === $result ? false : (int) $result;
	}

	/**
	 * Copy the current parent language only while the comment remains neutral.
	 */
	private function assign_comment( int $comment_id ): int|false {
		$query = $this->wpdb->prepare(
			'UPDATE %i AS comments
			INNER JOIN %i AS posts ON posts.ID = comments.comment_post_ID
			SET comments.language = posts.language
			WHERE comments.comment_ID = %d
				AND comments.language IS NULL
				AND posts.language IS NOT NULL',
			$this->wpdb->comments,
			$this->wpdb->posts,
			$comment_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $this->wpdb->query( $query );
		if ( false !== $result && 0 < $result ) {
			wp_cache_set_comments_last_changed();
		}

		return false === $result ? false : (int) $result;
	}

	/**
	 * Invalidate one durable altered-column write before another request can reuse stale objects.
	 */
	private function clean_object_cache( string $kind, string $type, int $id ): void {
		if ( 'post' === $kind ) {
			clean_post_cache( $id );
			return;
		}

		clean_term_cache( $id, $type );
	}

	/**
	 * Stop stale in-flight work after a type is disabled.
	 *
	 * @phpstan-impure Reads coordination state that may change between writes.
	 */
	private function generation_is_current( string $kind, string $type, string $generation ): bool {
		$object_type = 'post' === $kind
		? Linked_Object_Type::post_type( $type )
		: Linked_Object_Type::taxonomy( $type );

		return $this->backfills->generation_is_current( $object_type, $generation );
	}
}
