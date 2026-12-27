<?php
/**
 * Saved post translation creation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use Closure;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

/**
 * Creates saved drafts and establishes their normalized membership.
 */
final class Post_Translation_Creator {

	private static int $event_sequence = 0;

	private ?Closure $checkpoint;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	/**
	 * Constructor.
	 *
	 * @param callable|null $checkpoint Internal integration-test failure seam.
	 */
	public function __construct(
		private \PressWOW\MultiLanguage\Modes\Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Post_Translations $translations,
		private Sync_Engine $synchronizer,
		private Post_Language_Lifecycle $language_lifecycle,
		private wpdb $wpdb,
		?callable $checkpoint = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->checkpoint   = null === $checkpoint ? null : Closure::fromCallable( $checkpoint );
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
	}

	/**
	 * Create or return one target-language post translation.
	 *
	 * Nonce validation intentionally belongs to the REST or admin caller.
	 *
	 * @return int|WP_Error
	 */
	public function create( int $source_id, string $target_language ): int|WP_Error {
		$source = get_post( $source_id );
		if (
			! $source instanceof WP_Post
			|| wp_is_post_revision( $source_id )
			|| wp_is_post_autosave( $source_id )
			|| 'attachment' === $source->post_type
		) {
			return $this->error(
				'pwmlang_invalid_source',
				__( 'The source post is unavailable for translation.', 'presswow-multilanguage' ),
				404
			);
		}
		if ( ! $this->types->is_linked_post_type( $source->post_type ) ) {
			return $this->error(
				'pwmlang_post_type_disabled',
				__( 'This post type is not enabled for translations.', 'presswow-multilanguage' ),
				400
			);
		}
		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return $this->error(
				'pwmlang_cannot_edit_source',
				__( 'You are not allowed to translate this post.', 'presswow-multilanguage' ),
				403
			);
		}

		$post_type = get_post_type_object( $source->post_type );
		if (
			null === $post_type
			|| ! isset( $post_type->cap->create_posts )
			|| ! current_user_can( $post_type->cap->create_posts )
		) {
			return $this->error(
				'pwmlang_cannot_create_target',
				__( 'You are not allowed to create this post type.', 'presswow-multilanguage' ),
				403
			);
		}

		$language = null;
		if ( 1 === preg_match( '/^[a-z]{2}$/D', $target_language ) ) {
			$language = $this->languages->get( $target_language );
		}
		if ( null === $language || ! $this->availability->accepts_content_writes( $target_language ) ) {
			return $this->error(
				'pwmlang_invalid_target_language',
				__( 'The target language is unavailable.', 'presswow-multilanguage' ),
				400
			);
		}

		$source_language = $this->stored_language( $source_id );
		if ( '' !== $source_language ) {
			$source_language = $this->availability->canonical_code( $source_language );
		}
		if ( '' === $source_language ) {
			return $this->error(
				'pwmlang_source_language_missing',
				__( 'The source post has no language.', 'presswow-multilanguage' ),
				409
			);
		}
		if ( $this->availability->codes_match( $source_language, $target_language ) ) {
			return $source_id;
		}

		$existing = $this->translations->get_translation( $source_id, $target_language );
		if ( null !== $existing ) {
			return $this->readable_existing_target( $existing );
		}

		$target_id = 0;
		try {
			if ( $this->translations->get_map( $source_id )->is_empty() ) {
				$this->translations->attach( $source_id, $source_language );
			}

			$target_id = $this->insert_draft( $source, $target_language );
			$this->checkpoint( 'inserted', $target_id );
			$this->translations->attach( $target_id, $target_language, $source_id );
			$this->checkpoint( 'attached', $target_id );
			$this->synchronizer->copy_post_translation( $source_id, $target_id );
			$this->checkpoint( 'copied', $target_id );
			$this->synchronizer->initialize_post_group( $target_id );
			$this->checkpoint( 'linked', $target_id );
			if ( 'draft' !== get_post_status( $target_id ) ) {
				throw new \RuntimeException( 'The translation draft was promoted during initialization.' );
			}
		} catch ( Translation_Conflict $error ) {
			if ( ! $this->cleanup_created_post( $target_id ) ) {
				return $this->incomplete_error( $target_id );
			}
			$existing = $this->translations->get_translation( $source_id, $target_language );
			if ( null !== $existing ) {
				return $this->readable_existing_target( $existing );
			}

			return $this->error(
				'pwmlang_translation_conflict',
				__( 'The target translation could not be attached because the group changed.', 'presswow-multilanguage' ),
				409
			);
		} catch ( Throwable $error ) {
			if ( ! $this->cleanup_created_post( $target_id ) ) {
				return $this->incomplete_error( $target_id );
			}

			return $this->error(
				'pwmlang_translation_creation_failed',
				__( 'The post translation could not be created.', 'presswow-multilanguage' ),
				500
			);
		}

		$this->publish_created( $source_id, $target_id, $target_language );

		return $target_id;
	}

	/**
	 * Insert the saved target draft.
	 */
	private function insert_draft( WP_Post $source, string $language ): int {
		$postarr     = array(
			'post_type'    => $source->post_type,
			'post_status'  => 'draft',
			'post_title'   => wp_slash( $source->post_title ),
			'post_content' => wp_slash( $source->post_content ),
			'post_excerpt' => wp_slash( $source->post_excerpt ),
		);
		$allow_empty = static fn(): bool => false;
		add_filter( 'wp_insert_post_empty_content', $allow_empty, 10 );
		try {
			$result = $this->language_lifecycle->with_language(
				$language,
				static fn(): int|WP_Error => wp_insert_post( $postarr, true )
			);
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, 10 );
		}
		if ( $result instanceof WP_Error ) {
			throw new \RuntimeException( 'Core could not insert the translation draft.' );
		}
		if ( ! $this->availability->codes_match( $language, $this->stored_language( $result ) ) ) {
			throw new \RuntimeException( 'The translation draft language was not persisted.' );
		}

		return $result;
	}

	private function cleanup_created_post( int $post_id ): bool {
		if ( 1 > $post_id ) {
			return true;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return true;
		}
		if ( 'draft' !== $post->post_status ) {
			return false;
		}

		$deleted = wp_delete_post( $post_id, true );

		return $deleted instanceof WP_Post && ! get_post( $post_id ) instanceof WP_Post;
	}

	private function publish_created( int $source_id, int $target_id, string $language ): void {
		$callback = static function () use ( $source_id, $target_id, $language ): void {
			try {
				/**
				 * Fires after a post translation is durably created.
				 *
				 * @param string $object_kind Always `post`.
				 * @param int    $source_id   Source post ID.
				 * @param int    $target_id   Target post ID.
				 * @param string $language    Target language code.
				 * @param string $taxonomy    Empty for posts.
				 */
				do_action( 'pwmlang_translation_created', 'post', $source_id, $target_id, $language, '' );
			} catch ( Throwable $error ) {
				try {
					/**
					 * Fires when a lifecycle observer throws after a durable mutation.
					 *
					 * @param string    $hook  Failed lifecycle hook.
					 * @param Throwable $error Observer failure.
					 */
					do_action( 'pwmlang_lifecycle_observer_failed', 'pwmlang_translation_created', $error );
				} catch ( Throwable ) {
					// Failure observers cannot affect an already durable translation.
					return;
				}
			}
		};

		if ( $this->transaction->is_active() ) {
			++self::$event_sequence;
			$this->publications->defer_semantic(
				'post-translation-created:' . self::$event_sequence,
				$callback
			);
			return;
		}

		$callback();
	}

	private function stored_language( int $post_id ): string {
		$query = $this->wpdb->prepare(
			'SELECT language FROM %i WHERE ID = %d',
			$this->wpdb->posts,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->wpdb->get_var( $query );

		return is_string( $value ) ? $value : '';
	}

	private function checkpoint( string $stage, int $post_id ): void {
		if ( null !== $this->checkpoint ) {
			( $this->checkpoint )( $stage, $post_id );
		}
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array( 'status' => $status )
		);
	}

	private function readable_existing_target( int $target_id ): int|WP_Error {
		if ( ! get_post( $target_id ) instanceof WP_Post || ! current_user_can( 'read_post', $target_id ) ) {
			return $this->error(
				'pwmlang_forbidden',
				__( 'The requested translation is unavailable.', 'presswow-multilanguage' ),
				404
			);
		}

		return $target_id;
	}

	private function incomplete_error( int $target_id ): WP_Error {
		return new WP_Error(
			'pwmlang_translation_creation_incomplete',
			__( 'The translation was created but a later step could not finish. The saved post was preserved.', 'presswow-multilanguage' ),
			array(
				'status'      => 409,
				'target_id'   => $target_id,
				'recoverable' => true,
			)
		);
	}
}
