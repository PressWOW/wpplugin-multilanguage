<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Authorization;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Language_Change;
use Throwable;
use WP_Post;
use wpdb;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal application exceptions are mapped by WordPress boundaries.
final class Pending_Remapping_Runner {

	public const LEASE_TTL     = 300;
	private const LEASE_PREFIX = 'pwmlang_post_language_remap_';

	private Transaction $transaction;
	private After_Commit_Publications $publications;
	private Post_Language_Reader $post_languages;

	public function __construct( private Post_Translations $translations, private Pending_Remapping_Migrator $pending, private Content_Mode_Registry $access, private wpdb $wpdb, private ?Post_Language_Remapper $term_remapper = null, private ?Post_Language_Remapper $comment_remapper = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null, private ?Post_Language_Remapper $reference_remapper = null, ?Post_Language_Reader $post_languages = null ) {
		$this->transaction    = $transaction ?? new Transaction( $wpdb );
		$this->publications   = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
		$this->post_languages = $post_languages ?? new Post_Language_Reader( $wpdb );
	}

	public static function lease_name( int $post_id ): string {
		return self::LEASE_PREFIX . $post_id;
	}

	public function has_pending( int $post_id ): bool {
		return is_array( $this->pending->read( $post_id ) );
	}

	public function execute_change( int $post_id, string $language, ?Post_Translations $translations = null ): Post_Language_Change_Result {
		$translations ??= $this->translations;
		$this->assert_change_allowed( $post_id );
		if ( ! $translations->accepts_language( $language ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::INVALID_LANGUAGE );
		}
		if ( $this->has_pending( $post_id ) ) {
			$resumed = $this->run( $post_id );
			if ( ! $resumed->remapping_complete() ) {
				throw new Post_Language_Change_Exception( Post_Language_Change_Exception::REMAPPING_PENDING, $resumed );
			}
		}

		$remappers     = $this->remappers();
		$enabled       = array() !== array_filter( $remappers );
		$operation_id  = wp_generate_uuid4();
		$resuming      = false;
		$before_commit = $enabled
		? function ( string $old_language, string $new_language ) use ( $post_id, $operation_id, $remappers, &$resuming ): void {
			$stored = $this->pending->read( $post_id );
			if ( is_array( $stored ) ) {
				if ( (string) ( $stored['new_language'] ?? '' ) !== $new_language ) {
					throw new Translation_Conflict( 'A different post-language change still requires remapping.' );
				}
				$resuming = true;
			} elseif ( $old_language !== $new_language ) {
				$this->pending->create(
					$post_id,
					array(
						'operation_id' => $operation_id,
						'old_language' => $old_language,
						'new_language' => $new_language,
					) + array_map( static fn( ?Post_Language_Remapper $r ): bool => null === $r, $remappers )
				);
			}
		}
		: null;

		try {
			$outcome = $translations->change_language_with_outcome( $post_id, $language, $before_commit, $this->can_edit_members( ... ) );
		} catch ( Throwable $error ) {
			if ( ! $error instanceof Translation_Authorization && ! $error instanceof Translation_Conflict ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
			$reason = match ( true ) {
				$error instanceof Translation_Authorization => Post_Language_Change_Exception::FORBIDDEN,
				$error instanceof Translation_Conflict      => Post_Language_Change_Exception::CONFLICT,
				default                                     => Post_Language_Change_Exception::FAILED,
			};
			throw new Post_Language_Change_Exception( $reason, null, $error );
		}

		return $resuming || ( $outcome->changed && $enabled ) ? $this->run( $post_id, $outcome ) : new Post_Language_Change_Result( $outcome->map, $outcome->old_language, $outcome->new_language, true );
	}

	public function retry( int $post_id ): Post_Language_Change_Result {
		$this->assert_change_allowed( $post_id );
		return $this->run( $post_id );
	}

	public function run( int $post_id, ?Translation_Language_Change $outcome = null, bool $commit_confirmed = false ): Post_Language_Change_Result {
		$caller_transaction_active = $this->transaction->is_active();
		$state                     = $this->pending->read( $post_id );
		if ( ! is_array( $state ) ) {
			return $this->completed_or_throw( $outcome );
		}
		if ( $caller_transaction_active && ! $commit_confirmed ) {
			$this->publications->defer_durability(
				'post-language-remapping:' . $post_id . ':' . (string) ( $state['operation_id'] ?? '' ),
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

	private function run_owned( int $post_id, ?Translation_Language_Change $outcome, Option_Lease $lease ): Post_Language_Change_Result {
		$state = $this->pending->read( $post_id );
		if ( ! is_array( $state ) ) {
			return $this->completed_or_throw( $outcome );
		}
		$operation_id = (string) ( $state['operation_id'] ?? '' );
		$old_language = (string) ( $state['old_language'] ?? '' );
		$new_language = (string) ( $state['new_language'] ?? '' );
		if ( 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $operation_id ) ) {
			return $this->pending_result( $post_id, $state, false );
		}

		$stored_language = $this->post_languages->language( $post_id );
		if ( $new_language !== $stored_language ) {
			$wpdb       = $this->wpdb;
			$membership = $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $post_id ) );
			if ( $lease->is_owner() && ( $old_language === $stored_language || '' === $stored_language ) && in_array( is_string( $membership ) ? $membership : '', array( '', $old_language, $new_language ), true ) ) {
				try {
					$this->translations->change_language_with_outcome(
						$post_id,
						$new_language,
						function ( string $_old, string $locked_new ) use ( $post_id, $operation_id ): void {
							unset( $_old );
							$current = $this->pending->read( $post_id );
							if ( ! is_array( $current ) || (string) ( $current['new_language'] ?? '' ) !== $locked_new || (string) ( $current['operation_id'] ?? '' ) !== $operation_id ) {
								throw new Translation_Conflict( 'The pending post-language repair changed concurrently.' );
							}
						},
						$this->can_edit_members( ... )
					);
					$stored_language = $lease->is_owner() ? $this->post_languages->language( $post_id ) : '';
				} catch ( Throwable ) {
					$stored_language = '';
				}
			}
			if ( $new_language !== $stored_language ) {
				return $this->pending_result( $post_id, $state, false );
			}
		}

		$remappers = $this->remappers();
		try {
			foreach ( $remappers as $key => $remapper ) {
				if ( (bool) ( $state[ $key ] ?? false ) || null === $remapper || ! $lease->is_owner() ) {
					continue;
				}
				$remapper->remap_post( $post_id, $old_language, $new_language );
				$next         = $state;
				$next[ $key ] = true;
				$state        = $lease->is_owner() && $this->pending->replace( $post_id, $state, $next ) ? $next : $state;
			}
		} catch ( Throwable ) {
			return $this->pending_result( $post_id, $state, false );
		}

		$complete = array_all( array_keys( $remappers ), static fn( string $key ): bool => (bool) ( $state[ $key ] ?? false ) ) && $lease->is_owner() && $this->pending->delete( $post_id, $state );
		return $this->pending_result( $post_id, $state, $complete );
	}

	/** @return array<string, ?Post_Language_Remapper> */
	private function remappers(): array {
		return array(
			'references_done' => $this->reference_remapper,
			'terms_done'      => $this->term_remapper,
			'comments_done'   => $this->comment_remapper,
		);
	}

	/** @param array<int, int> $post_ids Post IDs to check. */
	private function can_edit_members( array $post_ids ): bool {
		return array_all( $post_ids, static fn( int $post_id ): bool => current_user_can( 'edit_post', $post_id ) );
	}

	private function assert_change_allowed( int $post_id ): void {
		$post   = get_post( $post_id );
		$reason = match ( true ) {
			! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) => Post_Language_Change_Exception::INVALID_POST,
			! $this->access->is_linked_post_type( $post->post_type )                                         => Post_Language_Change_Exception::POST_TYPE_DISABLED,
			! current_user_can( 'edit_post', $post_id )                                                      => Post_Language_Change_Exception::FORBIDDEN,
			default                                                                                          => null,
		};
		if ( null !== $reason ) {
			throw new Post_Language_Change_Exception( $reason );
		}
	}

	private function completed_or_throw( ?Translation_Language_Change $outcome ): Post_Language_Change_Result {
		if ( null === $outcome ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::NO_PENDING_REMAPPING );
		}
		return new Post_Language_Change_Result( $outcome->map, $outcome->old_language, $outcome->new_language, true );
	}

	/** @param array<string, scalar> $state Operation state. */
	private function pending_result( int $post_id, array $state, bool $complete ): Post_Language_Change_Result {
		return new Post_Language_Change_Result( $this->translations->get_map( $post_id ), (string) ( $state['old_language'] ?? '' ), (string) ( $state['new_language'] ?? '' ), $complete );
	}
}
