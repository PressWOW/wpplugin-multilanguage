<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use Closure;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Linked\{Linked_Backfill_Coordinator, Linked_Object_Type};
use RuntimeException;
use wpdb;

final class Type_Backfill_Handler implements Job_Handler {

	private ?Closure $before_write;
	private ?Closure $after_write;

	/**
	 * @param callable(int): bool|null $before_write
	 * @param callable(int): void|null $after_write
	 */
	public function __construct( private Linked_Backfill_Coordinator $backfills, private wpdb $database, ?callable $before_write = null, ?callable $after_write = null ) {
		$this->before_write = null === $before_write ? null : Closure::fromCallable( $before_write );
		$this->after_write  = null === $after_write ? null : Closure::fromCallable( $after_write );
	}

	public function process( Job $job, int $batch_size ): Job {
		$payload    = $job->payload();
		$kind       = (string) ( $payload['object_kind'] ?? '' );
		$type       = (string) ( $payload['object_type'] ?? '' );
		$code       = (string) ( $payload['language'] ?? '' );
		$generation = (string) ( $payload['generation'] ?? '' );
		if ( ! in_array( $kind, array( 'post', 'term' ), true ) || '' === $type || ! Language_Validator::is_valid_code( $code ) || 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $generation ) ) {
			throw new RuntimeException( 'The type backfill payload is invalid.' );
		}
		$object_type = 'post' === $kind ? Linked_Object_Type::post_type( $type ) : Linked_Object_Type::taxonomy( $type );
		if ( ! $this->generation_is_current( $object_type, $generation ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		if ( 'term' === $kind ) {
			list( $scanned, $eligible, $cursor ) = $this->term_page( $type, $job->cursor(), $batch_size );
			if ( array() === $scanned ) {
				return $job->advance( $job->cursor(), 0, array(), true, 0 );
			}
			list( $succeeded, $failed, $processed, , $stale ) = $this->run_batch( $object_type, $generation, $eligible, fn( int $id ): int|false => $this->assign( 'term', $id, $code ), static fn( int $id ) => clean_term_cache( $id, $type ) );
			return $job->advance( $cursor, $succeeded, $failed, $stale || count( $scanned ) < $batch_size, $processed );
		}

		$phase                                    = (int) ( $payload['phase'] ?? 0 );
		$phase_cursor                             = (int) ( $payload['phase_cursor'] ?? ( 0 === $phase ? $job->cursor() : 0 ) );
		list( $scanned, $eligible, $page_cursor ) = 0 === $phase ? $this->post_page( $type, $phase_cursor, $batch_size ) : $this->comment_page( $type, $phase_cursor, $batch_size );
		list( $succeeded, $failed, $processed, $changed, $stale ) = $this->run_batch( $object_type, $generation, $eligible, 0 === $phase ? fn( int $id ): int|false => $this->assign( 'post', $id, $code ) : fn( int $id ): int|false => $this->assign_comment( $id ), 0 === $phase ? static fn( int $id ) => clean_post_cache( $id ) : static fn( int $id ) => clean_comment_cache( $id ) );
		if ( 1 === $phase && 0 < $changed ) {
			wp_cache_set_comments_last_changed();
		}
		if ( $stale ) {
			return $job->advance_with_payload( $payload, $job->cursor(), $succeeded, $failed, true, $processed );
		}
		$complete                = count( $scanned ) < $batch_size;
		$payload['phase_cursor'] = $page_cursor;
		if ( 0 === $phase && $complete ) {
			$payload['phase']        = 1;
			$payload['phase_cursor'] = 0;
			$complete                = false;
		}
		return $job->advance_with_payload( $payload, 0 === $phase ? max( $job->cursor(), $page_cursor ) : $job->cursor() + count( $scanned ), $succeeded, $failed, $complete, $processed );
	}

	/**
	 * @param array<int, int>            $eligible_ids
	 * @param callable(int): (int|false) $write_row
	 * @param callable(int): void        $clean_row
	 * @return array{int, array<int, int>, int, int, bool}
	 */
	private function run_batch( Linked_Object_Type $object_type, string $generation, array $eligible_ids, callable $write_row, callable $clean_row ): array {
		$succeeded = 0;
		$failed    = array();
		$processed = 0;
		$changed   = 0;
		$stale     = false;
		foreach ( $eligible_ids as $id ) {
			if ( ! $this->generation_is_current( $object_type, $generation ) ) {
				$stale = true;
				break;
			}
			++$processed;
			if ( null !== $this->before_write && ! ( $this->before_write )( $id ) ) {
				$failed[] = $id;
				continue;
			}
			$rows = $write_row( $id );
			if ( false === $rows ) {
				$failed[] = $id;
			} else {
				++$succeeded;
				if ( 0 < $rows ) {
					$changed += $rows;
					$clean_row( $id );
				}
			}
			if ( null !== $this->after_write ) {
				( $this->after_write )( $id );
			}
			if ( ! $this->generation_is_current( $object_type, $generation ) ) {
				$stale = true;
				break;
			}
		}
		return array( $succeeded, $failed, $processed, $changed, $stale );
	}

	/** @phpstan-impure Reads coordination state that may change between writes. */
	private function generation_is_current( Linked_Object_Type $object_type, string $generation ): bool {
		return $this->backfills->generation_is_current( $object_type, $generation );
	}

	/** @return array{array<int, int>, array<int, int>, int} */
	private function post_page( string $post_type, int $cursor, int $limit ): array {
		$wpdb     = $this->database;
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_type, language FROM %i FORCE INDEX (PRIMARY) WHERE ID > %d ORDER BY ID ASC LIMIT %d', $wpdb->posts, $cursor, $limit ), ARRAY_A );
		$scanned  = array();
		$eligible = array();
		foreach ( $rows as $row ) {
			$id        = (int) $row['ID'];
			$scanned[] = $id;
			if ( $post_type === $row['post_type'] && null === $row['language'] ) {
				$eligible[] = $id;
			}
		}
		return array( $scanned, $eligible, array() === $scanned ? $cursor : max( $scanned ) );
	}

	/** @return array{array<int, int>, array<int, int>, int} */
	private function comment_page( string $post_type, int $cursor, int $limit ): array {
		$wpdb = $this->database;
		$ids  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT comments.comment_ID FROM %i AS comments INNER JOIN %i AS posts ON posts.ID = comments.comment_post_ID WHERE comments.comment_ID > %d AND comments.language IS NULL AND posts.post_type = %s AND posts.language IS NOT NULL ORDER BY comments.comment_ID ASC LIMIT %d', $wpdb->comments, $wpdb->posts, $cursor, $post_type, $limit ) ) );
		return array( $ids, $ids, array() === $ids ? $cursor : max( $ids ) );
	}

	/** @return array{array<int, int>, array<int, int>, int} */
	private function term_page( string $taxonomy, int $cursor, int $limit ): array {
		$wpdb    = $this->database;
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT term_id, language FROM %i FORCE INDEX (PRIMARY) WHERE term_id > %d ORDER BY term_id ASC LIMIT %d', $wpdb->terms, $cursor, $limit ), ARRAY_A );
		$scanned = array_map( 'intval', array_column( $rows, 'term_id' ) );
		if ( array() === $scanned ) {
			return array( array(), array(), $cursor );
		}
		$placeholders = implode( ', ', array_fill( 0, count( $scanned ), '%d' ) );
		$sql          = "SELECT DISTINCT term_id FROM %i WHERE taxonomy = %s AND term_id IN ({$placeholders})";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only fixed text plus a bounded generated placeholder list.
		$query = $wpdb->prepare( $sql, array_merge( array( $wpdb->term_taxonomy, $taxonomy ), $scanned ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$taxonomy_set = array_flip( array_map( 'intval', $wpdb->get_col( $query ) ) );
		$eligible     = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['term_id'];
			if ( null === $row['language'] && isset( $taxonomy_set[ $id ] ) ) {
				$eligible[] = $id;
			}
		}
		return array( $scanned, $eligible, max( $scanned ) );
	}

	private function assign( string $kind, int $id, string $code ): int|false {
		$wpdb = $this->database;
		return $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE %i = %d AND language IS NULL', 'post' === $kind ? $wpdb->posts : $wpdb->terms, $code, 'post' === $kind ? 'ID' : 'term_id', $id ) );
	}
	private function assign_comment( int $comment_id ): int|false {
		$wpdb = $this->database;
		return $wpdb->query( $wpdb->prepare( 'UPDATE %i AS comments INNER JOIN %i AS posts ON posts.ID = comments.comment_post_ID SET comments.language = posts.language WHERE comments.comment_ID = %d AND comments.language IS NULL AND posts.language IS NOT NULL', $wpdb->comments, $wpdb->posts, $comment_id ) );
	}
}
