<?php
/**
 * Comment language persistence.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Comments;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use Throwable;
use wpdb;

/**
 * Keeps each comment language equal to the language of its current post.
 */
final class Comment_Language_Lifecycle implements Hookable, Post_Language_Remapper {

	public const PENDING_META = '_pwmlang_language_repair_pending';

	private const CACHE_BATCH_SIZE = 500;

	public const REPAIR_HOOK = 'pwmlang_retry_comment_language';

	private ?Closure $checkpoint;

	private wpdb $wpdb;

	private Language_Mutation_Barrier $barrier;

	private Content_Mode_Registry $types;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	public function __construct(
		wpdb $database,
		Content_Mode_Registry $types,
		Language_Mutation_Barrier $barrier,
		?callable $checkpoint = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->wpdb         = $database;
		$this->checkpoint   = null === $checkpoint ? null : Closure::fromCallable( $checkpoint );
		$this->barrier      = $barrier;
		$this->types        = $types;
		$this->transaction  = $transaction ?? new Transaction( $database );
		$this->publications = $publications ?? new After_Commit_Publications( $database, $this->transaction );
	}

	public function register_hooks(): void {
		add_action( 'wp_insert_comment', array( $this, 'assign_after_insert' ), 10, 2 );
		add_action( 'edit_comment', array( $this, 'recalculate_after_update' ), 10, 2 );
		add_action( self::REPAIR_HOOK, array( $this, 'retry_scheduled_repair' ) );
	}

	/**
	 * Persist the language immediately after core inserts a comment.
	 */
	public function assign_after_insert( mixed $comment_id, mixed $comment = null ): void {
		unset( $comment );
		if ( is_numeric( $comment_id ) && 0 < (int) $comment_id ) {
			$this->repair_comment( (int) $comment_id );
		}
	}

	/**
	 * Recalculate after core has durably moved or updated a comment.
	 */
	public function recalculate_after_update( mixed $comment_id, mixed $data = array() ): void {
		unset( $data );
		if ( is_numeric( $comment_id ) && 0 < (int) $comment_id ) {
			$this->repair_comment( (int) $comment_id );
		}
	}

	/**
	 * Repair one comment without making a completed core write fail.
	 */
	public function repair_comment( int $comment_id ): bool {
		try {
			$this->recalculate( $comment_id );
			delete_comment_meta( $comment_id, self::PENDING_META );
			wp_clear_scheduled_hook( self::REPAIR_HOOK, array( $comment_id ) );

			return true;
		} catch ( Throwable $error ) {
			$scheduled = false;
			try {
				$scheduled = $this->schedule_repair( $comment_id );
			} catch ( Throwable $recovery_error ) {
				unset( $recovery_error );
			}

			$state     = array(
				'scheduled' => $scheduled,
				'failed_at' => time(),
			);
			$persisted = false;
			try {
				update_comment_meta( $comment_id, self::PENDING_META, $state );
				$persisted = get_comment_meta( $comment_id, self::PENDING_META, true ) === $state;
			} catch ( Throwable $recovery_error ) {
				unset( $recovery_error );
			}

			try {
				$this->invalidate_comment_cache( $comment_id );
			} catch ( Throwable $recovery_error ) {
				unset( $recovery_error );
			}

			$this->publish_pending_repair( $comment_id, $error, $persisted, $scheduled );

			return false;
		}
	}

	/**
	 * Adapt the retry result to WordPress's void action contract.
	 */
	public function retry_scheduled_repair( mixed $comment_id ): void {
		if ( is_numeric( $comment_id ) && 0 < (int) $comment_id ) {
			$this->repair_comment( (int) $comment_id );
		}
	}

	/**
	 * Move every comment on a post to its new language.
	 *
	 * This callback is idempotent so Post_Language_Changer may retry it after
	 * an interrupted dependent remapping operation.
	 */
	public function remap_post( int $post_id, string $old_language, string $new_language ): void {
		unset( $old_language );
		$this->barrier->run(
			function () use ( $post_id, $new_language ): void {
				$this->remap_post_unlocked( $post_id, $new_language );
			}
		);
	}

	private function remap_post_unlocked( int $post_id, string $new_language ): void {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET language = %s WHERE comment_post_ID = %d',
			$this->wpdb->comments,
			$new_language,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		if ( false === $updated ) {
			throw new \RuntimeException( 'Comment languages could not be remapped.' );
		}

		wp_cache_set_comments_last_changed();
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_cache(
				'comment-language-post-cache:' . $post_id,
				null,
				function () use ( $post_id ): void {
					$this->clear_post_comment_caches( $post_id );
				}
			);
		}

		$this->clear_post_comment_caches( $post_id );
	}

	/**
	 * Read the persisted post assignment and copy its direct language.
	 */
	private function recalculate( int $comment_id ): void {
		$this->barrier->run(
			function () use ( $comment_id ): void {
				$this->recalculate_unlocked( $comment_id );
			}
		);
	}

	private function recalculate_unlocked( int $comment_id ): void {
		$this->checkpoint( 'before_comment_language_update' );
		$linked = $this->types->linked_post_types();
		$value  = 'NULL';
		if ( ! empty( $linked ) ) {
			$value = 'CASE WHEN ' . $this->in_clause( 'posts.post_type', $linked ) . ' THEN posts.language ELSE NULL END';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Value contains only separately prepared identifiers and values.
		$query = $this->wpdb->prepare(
			'UPDATE %i AS comments
			LEFT JOIN %i AS posts ON posts.ID = comments.comment_post_ID
			SET comments.language = ' . $value . '
			WHERE comments.comment_ID = %d',
			$this->wpdb->comments,
			$this->wpdb->posts,
			$comment_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$updated = $this->wpdb->query( $query );
		if ( false === $updated ) {
			throw new \RuntimeException( 'The comment language could not be persisted.' );
		}

		$this->invalidate_comment_cache( $comment_id );
	}

	/**
	 * @param array<int, string> $values Values.
	 */
	private function in_clause( string $column, array $values ): string {
		$parts  = explode( '.', $column, 2 );
		$column = 2 === count( $parts )
		? $this->wpdb->prepare( '%i.%i', $parts[0], $parts[1] )
		: $this->wpdb->prepare( '%i', $column );
		$values = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $column . ' IN (' . implode( ', ', $values ) . ')';
	}

	/**
	 * Clear all object caches affected by one bounded post update.
	 */
	private function clear_post_comment_caches( int $post_id ): void {
		$last_id     = 0;
		$batch_count = 0;
		do {
			$id_query = $this->wpdb->prepare(
				'SELECT comment_ID FROM %i
				WHERE comment_post_ID = %d AND comment_ID > %d
				ORDER BY comment_ID ASC
				LIMIT %d',
				$this->wpdb->comments,
				$post_id,
				$last_id,
				self::CACHE_BATCH_SIZE
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$comment_ids = array_map( 'intval', $this->wpdb->get_col( $id_query ) );
			if ( '' !== $this->wpdb->last_error ) {
				throw new \RuntimeException( 'Comment cache identifiers could not be read.' );
			}
			$this->checkpoint( 'after_comment_cache_ids_read' );
			if ( array() !== $comment_ids ) {
				clean_comment_cache( $comment_ids );
				$last_id = (int) end( $comment_ids );
			}
			$batch_count = count( $comment_ids );
		} while ( self::CACHE_BATCH_SIZE === $batch_count );
	}

	/**
	 * Evict now and again when a caller-owned transaction finishes or is unknown.
	 */
	private function invalidate_comment_cache( int $comment_id ): void {
		clean_comment_cache( $comment_id );
		if ( ! $this->transaction->is_active() ) {
			return;
		}

		$this->publications->defer_cache(
			'comment-language-cache:' . $comment_id,
			null,
			static function () use ( $comment_id ): void {
				clean_comment_cache( $comment_id );
			}
		);
	}

	/**
	 * Report repairable persistence failure without breaking the completed core write.
	 */
	private function publish_pending_repair(
		int $comment_id,
		Throwable $error,
		bool $persisted,
		bool $scheduled
	): void {
		try {
			/**
			 * Fires when comment-language persistence requires repair.
			 *
			 * @param int       $comment_id Comment ID.
			 * @param Throwable $error      Persistence failure.
			 * @param bool      $persisted  Whether repair state was verified.
			 * @param bool      $scheduled  Whether a retry was verified.
			 */
			do_action( 'pwmlang_comment_language_repair_pending', $comment_id, $error, $persisted, $scheduled );
		} catch ( Throwable $observer_error ) {
			try {
				/**
				 * Fires when a lifecycle observer throws after a durable mutation.
				 *
				 * @param string    $hook  Failed lifecycle hook.
				 * @param Throwable $error Observer failure.
				 */
				do_action(
					'pwmlang_lifecycle_observer_failed',
					'pwmlang_comment_language_repair_pending',
					$observer_error
				);
			} catch ( Throwable ) {
				// A completed WordPress comment write must remain successful.
				return;
			}
		}
	}

	/**
	 * Schedule one repair and verify that WordPress durably accepted it.
	 */
	private function schedule_repair( int $comment_id ): bool {
		$args = array( $comment_id );
		if ( false !== wp_next_scheduled( self::REPAIR_HOOK, $args ) ) {
			return true;
		}

		$scheduled = wp_schedule_single_event(
			time() + MINUTE_IN_SECONDS,
			self::REPAIR_HOOK,
			$args,
			true
		);

		return true === $scheduled && $this->scheduled_repair_exists( $args );
	}

	/**
	 * Read cron storage again after a scheduling attempt.
	 *
	 * @param array<int, int> $args Event arguments.
	 */
	private function scheduled_repair_exists( array $args ): bool {
		return false !== wp_next_scheduled( self::REPAIR_HOOK, $args );
	}

	private function checkpoint( string $checkpoint ): void {
		if ( null !== $this->checkpoint ) {
			( $this->checkpoint )( $checkpoint );
		}
	}
}
