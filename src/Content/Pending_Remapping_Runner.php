<?php
/**
 * Durable post-language remapping runner.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Contracts\Post_Language_Change_Access;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Language_Change;
use Throwable;
use WP_Post;
use wpdb;

/** Resumes exact persisted remapping operations under one per-post lease. */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal application exceptions are mapped by WordPress boundaries.
final class Pending_Remapping_Runner {

	public const LEASE_TTL = 300;

	private const LEASE_PREFIX = 'pwmlang_post_language_remap_';

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	private ?Post_Language_Remapper $reference_remapper;

	public function __construct(
		private Post_Translations $translations,
		private Pending_Remapping_Migrator $pending,
		private Content_Mode_Registry|Post_Language_Change_Access $access,
		private wpdb $wpdb,
		private ?Post_Language_Remapper $term_remapper = null,
		private ?Post_Language_Remapper $comment_remapper = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null,
		?Post_Language_Remapper $reference_remapper = null
	) {
		$this->transaction        = $transaction ?? new Transaction( $wpdb );
		$this->publications       = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
		$this->reference_remapper = $reference_remapper;
	}

	public static function lease_name( int $post_id ): string {
		return self::LEASE_PREFIX . $post_id;
	}

	/** @return array<string, scalar>|null */
	public function read_pending( int $post_id ): ?array {
		return $this->pending->read( $post_id );
	}

	/** @param array<string, scalar> $state Pending operation. */
	public function create_pending( int $post_id, array $state ): void {
		$this->pending->create( $post_id, $state );
	}

	public function has_pending( int $post_id ): bool {
		return is_array( $this->pending->read( $post_id ) );
	}

	public function enabled(): bool {
		return null !== $this->reference_remapper || null !== $this->term_remapper || null !== $this->comment_remapper;
	}

	/** @return array<string, scalar> */
	public function initial_state( string $operation_id, string $old_language, string $new_language ): array {
		return array(
			'operation_id'    => $operation_id,
			'old_language'    => $old_language,
			'new_language'    => $new_language,
			'references_done' => null === $this->reference_remapper,
			'terms_done'      => null === $this->term_remapper,
			'comments_done'   => null === $this->comment_remapper,
		);
	}

	/** Continue durable work after the authoritative language write. */
	public function run_after_change( int $post_id, Translation_Language_Change $outcome ): Post_Language_Change_Result {
		return $this->run( $post_id, $outcome );
	}

	/** Retry only the incomplete idempotent remapping for a durable change. */
	public function retry( int $post_id ): Post_Language_Change_Result {
		$this->assert_change_allowed( $post_id );
		if ( ! $this->has_pending( $post_id ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::NO_PENDING_REMAPPING );
		}

		return $this->run( $post_id );
	}

	/** Continue one stored operation without reporting a committed change as failed. */
	public function run(
		int $post_id,
		?Translation_Language_Change $outcome = null,
		bool $commit_confirmed = false
	): Post_Language_Change_Result {
		$caller_transaction_active = $this->transaction->is_active();
		$state                     = $this->pending->read( $post_id );
		if ( ! is_array( $state ) ) {
			if ( null === $outcome ) {
				throw new Post_Language_Change_Exception( Post_Language_Change_Exception::NO_PENDING_REMAPPING );
			}

			return $this->result( $outcome, true );
		}

		if ( $caller_transaction_active && ! $commit_confirmed ) {
			$operation_id = (string) ( $state['operation_id'] ?? '' );
			$this->publications->defer_durability(
				'post-language-remapping:' . $post_id . ':' . $operation_id,
				function () use ( $post_id ): void {
					$this->run( $post_id, null, true );
				}
			);

			return $this->pending_result( $post_id, $state, false );
		}

		$lease = Option_Lease::acquire( self::lease_name( $post_id ), self::LEASE_TTL, $this->wpdb );
		if ( null === $lease ) {
			return $this->pending_result( $post_id, $state, false );
		}

		try {
			return $this->run_owned( $post_id, $outcome, $lease );
		} finally {
			$lease->release();
		}
	}

	private function run_owned(
		int $post_id,
		?Translation_Language_Change $outcome,
		Option_Lease $lease
	): Post_Language_Change_Result {
		$state = $this->pending->read( $post_id );
		if ( ! is_array( $state ) ) {
			if ( null === $outcome ) {
				throw new Post_Language_Change_Exception( Post_Language_Change_Exception::NO_PENDING_REMAPPING );
			}

			return $this->result( $outcome, true );
		}

		$operation_id    = (string) ( $state['operation_id'] ?? '' );
		$old_language    = (string) ( $state['old_language'] ?? '' );
		$new_language    = (string) ( $state['new_language'] ?? '' );
		$stored_language = $this->stored_language( $post_id );
		if ( 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $operation_id ) ) {
			return $this->pending_result( $post_id, $state, false );
		}
		if ( $new_language !== $stored_language ) {
			$membership_language = $this->membership_language( $post_id );
			$repairable          = ( $old_language === $stored_language || '' === $stored_language )
			&& in_array( $membership_language, array( '', $old_language, $new_language ), true );
			if ( $repairable ) {
				$stored_language = $this->repair_authoritative_language(
					$post_id,
					$operation_id,
					$new_language,
					$lease
				);
			}
			if ( $new_language !== $stored_language ) {
				return $this->pending_result( $post_id, $state, false );
			}
		}

		try {
			$state = $this->run_remapper( 'references_done', $this->reference_remapper, $post_id, $state, $lease );
			$state = $this->run_remapper( 'terms_done', $this->term_remapper, $post_id, $state, $lease );
			$state = $this->run_remapper( 'comments_done', $this->comment_remapper, $post_id, $state, $lease );
		} catch ( Throwable ) {
			return $this->pending_result( $post_id, $state, false );
		}

		$complete = (bool) ( $state['references_done'] ?? false )
		&& (bool) ( $state['terms_done'] ?? false )
		&& (bool) ( $state['comments_done'] ?? false );
		if ( $complete ) {
			$complete = $lease->is_owner() && $this->pending->delete( $post_id, $state );
		}

		return $this->pending_result( $post_id, $state, $complete );
	}

	private function repair_authoritative_language(
		int $post_id,
		string $operation_id,
		string $new_language,
		Option_Lease $lease
	): string {
		if ( ! $lease->is_owner() ) {
			return '';
		}

		try {
			$this->translations->change_language_with_outcome(
				$post_id,
				$new_language,
				function ( string $_old, string $locked_new ) use ( $post_id, $operation_id ): void {
					unset( $_old );
					$current = $this->pending->read( $post_id );
					if (
						! is_array( $current )
						|| (string) ( $current['new_language'] ?? '' ) !== $locked_new
						|| (string) ( $current['operation_id'] ?? '' ) !== $operation_id
					) {
						throw new Translation_Conflict( 'The pending post-language repair changed concurrently.' );
					}
				},
				array( $this, 'can_edit_members' )
			);
		} catch ( Throwable ) {
			return '';
		}

		return $lease->is_owner() ? $this->stored_language( $post_id ) : '';
	}

	/**
	 * @param array<string, scalar> $state Pending state.
	 * @return array<string, scalar>
	 */
	private function run_remapper(
		string $completion_key,
		?Post_Language_Remapper $remapper,
		int $post_id,
		array $state,
		Option_Lease $lease
	): array {
		if ( (bool) ( $state[ $completion_key ] ?? false ) || null === $remapper ) {
			return $state;
		}
		if ( ! $lease->is_owner() ) {
			return $state;
		}

		$remapper->remap_post(
			$post_id,
			(string) ( $state['old_language'] ?? '' ),
			(string) ( $state['new_language'] ?? '' )
		);
		$next                    = $state;
		$next[ $completion_key ] = true;
		if ( ! $lease->is_owner() || ! $this->pending->replace( $post_id, $state, $next ) ) {
			return $state;
		}

		return $next;
	}

	/** @param array<string, scalar> $state Operation state. */
	private function pending_result( int $post_id, array $state, bool $complete ): Post_Language_Change_Result {
		return new Post_Language_Change_Result(
			$this->translations->get_map( $post_id ),
			(string) ( $state['old_language'] ?? '' ),
			(string) ( $state['new_language'] ?? '' ),
			$complete
		);
	}

	private function result( Translation_Language_Change $outcome, bool $complete ): Post_Language_Change_Result {
		return new Post_Language_Change_Result(
			$outcome->map,
			$outcome->old_language,
			$outcome->new_language,
			$complete
		);
	}

	/** @param array<int, int> $post_ids Post IDs to check. */
	public function can_edit_members( array $post_ids ): bool {
		if ( $this->access instanceof Post_Language_Change_Access ) {
			return $this->access->can_edit_members( $post_ids );
		}
		foreach ( $post_ids as $post_id ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return false;
			}
		}

		return true;
	}

	public function assert_change_allowed( int $post_id ): void {
		if ( $this->access instanceof Post_Language_Change_Access ) {
			$this->access->assert_change_allowed( $post_id );
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::INVALID_POST );
		}
		if ( ! $this->access->is_linked_post_type( $post->post_type ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::POST_TYPE_DISABLED );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::FORBIDDEN );
		}
	}

	private function stored_language( int $post_id ): string {
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->wpdb->get_var( $query );

		return is_string( $value ) ? $value : '';
	}

	private function membership_language( int $post_id ): string {
		$query = $this->wpdb->prepare(
			'SELECT language FROM %i WHERE post_id = %d',
			$this->wpdb->prefix . 'pwmlang_post_translations',
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->wpdb->get_var( $query );

		return is_string( $value ) ? $value : '';
	}
}
