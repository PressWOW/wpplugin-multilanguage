<?php
/**
 * Post-language change command.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Contracts\Post_Language_Change_Access;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Authorization;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use Throwable;
use WP_Post;

/** Commits one authorized language change and hands durable work to its runner. */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal application exceptions are mapped by WordPress boundaries.
final class Post_Language_Changer {

	public function __construct(
		private Post_Translations $translations,
		private Pending_Remapping_Runner $runner,
		private Content_Mode_Registry|Post_Language_Change_Access $access
	) {}

	/** Change a post language and truthfully report any dependent work. */
	public function change( int $post_id, string $language ): Post_Language_Change_Result {
		$this->assert_change_allowed( $post_id );
		if ( ! $this->translations->accepts_language( $language ) ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::INVALID_LANGUAGE );
		}

		if ( $this->runner->has_pending( $post_id ) ) {
			$resumed = $this->runner->run( $post_id );
			if ( ! $resumed->remapping_complete() ) {
				throw new Post_Language_Change_Exception(
					Post_Language_Change_Exception::REMAPPING_PENDING,
					$resumed
				);
			}
		}

		$operation_id  = wp_generate_uuid4();
		$resuming      = false;
		$before_commit = $this->runner->enabled()
		? function ( string $old_language, string $new_language ) use ( $post_id, $operation_id, &$resuming ): void {
			$stored = $this->runner->read_pending( $post_id );
			if ( is_array( $stored ) ) {
				if ( (string) ( $stored['new_language'] ?? '' ) !== $new_language ) {
					throw new Translation_Conflict( 'A different post-language change still requires remapping.' );
				}
				$resuming = true;
				return;
			}
			if ( $old_language === $new_language ) {
				return;
			}
			$this->runner->create_pending(
				$post_id,
				$this->runner->initial_state( $operation_id, $old_language, $new_language )
			);
		}
		: null;

		try {
			$outcome = $this->translations->change_language_with_outcome(
				$post_id,
				$language,
				$before_commit,
				array( $this, 'can_edit_members' )
			);
		} catch ( Translation_Authorization $error ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::FORBIDDEN, null, $error );
		} catch ( Translation_Conflict $error ) {
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::CONFLICT, null, $error );
		} catch ( Throwable $error ) {
			wp_cache_delete( $post_id, 'post_meta' );
			throw new Post_Language_Change_Exception( Post_Language_Change_Exception::FAILED, null, $error );
		}

		if ( $resuming || ( $outcome->changed && $this->runner->enabled() ) ) {
			return $this->runner->run_after_change( $post_id, $outcome );
		}

		return new Post_Language_Change_Result(
			$outcome->map,
			$outcome->old_language,
			$outcome->new_language,
			true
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

	private function assert_change_allowed( int $post_id ): void {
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
}
