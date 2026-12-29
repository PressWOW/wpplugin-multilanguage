<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Comments;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use RuntimeException;
use Throwable;
use wpdb;

final class Comment_Language_Lifecycle implements Hookable, Post_Language_Remapper {

	public const PENDING_META      = '_pwmlang_language_repair_pending';
	public const REPAIR_HOOK       = 'pwmlang_retry_comment_language';
	private const CACHE_BATCH_SIZE = 500;

	private ?Closure $checkpoint;
	private Transaction $transaction;
	private After_Commit_Publications $publications;

	public function __construct( private wpdb $wpdb, private Content_Mode_Registry $types, private Language_Mutation_Barrier $barrier, ?callable $checkpoint = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null ) {
		$this->checkpoint   = null === $checkpoint ? null : $checkpoint( ... );
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
	}

	public function register_hooks(): void {
		add_action( 'wp_insert_comment', array( $this, 'assign_after_insert' ), 10, 2 );
		add_action( 'edit_comment', array( $this, 'assign_after_insert' ), 10, 2 );
		add_action( self::REPAIR_HOOK, array( $this, 'retry_scheduled_repair' ) );
	}

	public function assign_after_insert( mixed $comment_id, mixed $context = null ): void {
		unset( $context );
		if ( is_numeric( $comment_id ) && 0 < (int) $comment_id ) {
			$this->repair_comment( (int) $comment_id );
		}
	}

	public function retry_scheduled_repair( mixed $comment_id ): void {
		if ( is_numeric( $comment_id ) && 0 < (int) $comment_id ) {
			$this->repair_comment( (int) $comment_id, true );
		}
	}

	public function repair_comment( int $comment_id, bool $clear_schedule = false ): bool {
		try {
			$this->barrier->run( fn(): null => $this->recalculate_unlocked( $comment_id ) );
			if ( $clear_schedule || '' !== get_comment_meta( $comment_id, self::PENDING_META, true ) ) {
				delete_comment_meta( $comment_id, self::PENDING_META );
				wp_clear_scheduled_hook( self::REPAIR_HOOK, array( $comment_id ) );
			}
			return true;
		} catch ( Throwable $error ) {
			$args      = array( $comment_id );
			$scheduled = $this->try_bool( static fn(): bool => false !== wp_next_scheduled( self::REPAIR_HOOK, $args ) || ( true === wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::REPAIR_HOOK, $args, true ) && (bool) wp_next_scheduled( self::REPAIR_HOOK, $args ) ) );
			$state     = array(
				'scheduled' => $scheduled,
				'failed_at' => time(),
			);
			$persisted = $this->try_bool(
				static function () use ( $comment_id, $state ): bool {
					update_comment_meta( $comment_id, self::PENDING_META, $state );
					return get_comment_meta( $comment_id, self::PENDING_META, true ) === $state;
				}
			);
			$this->try_bool(
				function () use ( $comment_id ): bool {
					$this->invalidate_comment_cache( $comment_id );
					return true;
				}
			);
			$this->publications->publish_action( 'pwmlang_comment_language_repair_pending', array( $comment_id, $error, $persisted, $scheduled ) );
			return false;
		}
	}

	public function remap_post( int $post_id, string $old_language, string $new_language ): void {
		unset( $old_language );
		$this->barrier->run(
			function () use ( $post_id, $new_language ): void {
				$wpdb = $this->wpdb;
				if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE comment_post_ID = %d', $wpdb->comments, $new_language, $post_id ) ) ) {
					throw new RuntimeException( 'Comment languages could not be remapped.' );
				}
				wp_cache_set_comments_last_changed();
				if ( $this->transaction->is_active() ) {
					$this->publications->defer_cache( 'comment-language-post-cache:' . $post_id, null, fn(): null => $this->clear_post_comment_caches( $post_id ) );
				}
				$this->clear_post_comment_caches( $post_id );
			}
		);
	}

	private function recalculate_unlocked( int $comment_id ): null {
		if ( null !== $this->checkpoint ) {
			( $this->checkpoint )( 'before_comment_language_update' );
		}
		$wpdb   = $this->wpdb;
		$linked = $this->types->linked_post_types();
		if ( array() === $linked ) {
			$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = NULL WHERE comment_ID = %d', $wpdb->comments, $comment_id ) );
		} else {
			$placeholders = implode( ', ', array_fill( 0, count( $linked ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic string placeholders matching linked post types.
			$result = $wpdb->query( $wpdb->prepare( "UPDATE %i AS comments LEFT JOIN %i AS posts ON posts.ID = comments.comment_post_ID SET comments.language = CASE WHEN posts.post_type IN ({$placeholders}) THEN posts.language ELSE NULL END WHERE comments.comment_ID = %d", $wpdb->comments, $wpdb->posts, ...array_merge( $linked, array( $comment_id ) ) ) );
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( false === $result ) {
			throw new RuntimeException( 'The comment language could not be persisted.' );
		}
		return $this->invalidate_comment_cache( $comment_id );
	}

	private function clear_post_comment_caches( int $post_id ): null {
		$wpdb    = $this->wpdb;
		$last_id = 0;
		do {
			$comment_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT comment_ID FROM %i WHERE comment_post_ID = %d AND comment_ID > %d ORDER BY comment_ID ASC LIMIT %d', $wpdb->comments, $post_id, $last_id, self::CACHE_BATCH_SIZE ) ) );
			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'Comment cache identifiers could not be read.' );
			}
			if ( null !== $this->checkpoint ) {
				( $this->checkpoint )( 'after_comment_cache_ids_read' );
			}
			if ( array() !== $comment_ids ) {
				clean_comment_cache( $comment_ids );
				$last_id = (int) end( $comment_ids );
			}
			$batch_count = count( $comment_ids );
		} while ( self::CACHE_BATCH_SIZE === $batch_count );
		return null;
	}

	private function invalidate_comment_cache( int $comment_id ): null {
		clean_comment_cache( $comment_id );
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_cache(
				'comment-language-cache:' . $comment_id,
				null,
				static function () use ( $comment_id ): void {
					clean_comment_cache( $comment_id );
				}
			);
		}
		return null;
	}

	/** @param callable(): bool $callback Operation that may fail safely. */
	private function try_bool( callable $callback ): bool {
		try {
			return $callback();
		} catch ( Throwable ) {
			return false;
		}
	}
}
