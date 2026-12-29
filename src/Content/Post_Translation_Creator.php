<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use Closure;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

final class Post_Translation_Creator {

	private static int $event_sequence = 0;

	private ?Closure $checkpoint;
	private Transaction $transaction;
	private After_Commit_Publications $publications;
	private Post_Language_Reader $post_languages;

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private Post_Translations $translations, private Sync_Engine $synchronizer, private Post_Language_Lifecycle $language_lifecycle, wpdb $wpdb, ?callable $checkpoint = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null, ?Post_Language_Reader $post_languages = null ) {
		$this->checkpoint     = null === $checkpoint ? null : $checkpoint( ... );
		$this->transaction    = $transaction ?? new Transaction( $wpdb );
		$this->publications   = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
		$this->post_languages = $post_languages ?? new Post_Language_Reader( $wpdb );
	}

	public function create( int $source_id, string $target_language ): int|WP_Error {
		$source = get_post( $source_id );
		if ( ! $source instanceof WP_Post || wp_is_post_revision( $source_id ) || wp_is_post_autosave( $source_id ) || 'attachment' === $source->post_type ) {
			return $this->error( 'pwmlang_invalid_source', __( 'The source post is unavailable for translation.', 'presswow-multilanguage' ), 404 );
		}
		$post_type = get_post_type_object( $source->post_type );
		$error     = match ( true ) {
			! $this->types->is_linked_post_type( $source->post_type )                                                                                           => $this->error( 'pwmlang_post_type_disabled', __( 'This post type is not enabled for translations.', 'presswow-multilanguage' ), 400 ),
			! current_user_can( 'edit_post', $source_id )                                                                                                       => $this->error( 'pwmlang_cannot_edit_source', __( 'You are not allowed to translate this post.', 'presswow-multilanguage' ), 403 ),
			null === $post_type || ! isset( $post_type->cap->create_posts ) || ! current_user_can( $post_type->cap->create_posts )                              => $this->error( 'pwmlang_cannot_create_target', __( 'You are not allowed to create this post type.', 'presswow-multilanguage' ), 403 ),
			1 !== preg_match( '/^[a-z]{2}$/D', $target_language ) || null === $this->languages->get( $target_language ) || ! $this->availability->accepts_content_writes( $target_language ) => $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 ),
			default                                                                                                                                             => null,
		};
		if ( null !== $error ) {
			return $error;
		}

		$raw_language    = $this->post_languages->language( $source_id );
		$source_language = '' !== $raw_language ? $this->availability->canonical_code( $raw_language ) : '';
		if ( '' === $source_language ) {
			return $this->error( 'pwmlang_source_language_missing', __( 'The source post has no language.', 'presswow-multilanguage' ), 409 );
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
				throw new RuntimeException( 'The translation draft was promoted during initialization.' );
			}
		} catch ( Throwable $error ) {
			$post = 0 < $target_id ? get_post( $target_id ) : null;
			if ( $post instanceof WP_Post && ( 'draft' !== $post->post_status || ! wp_delete_post( $target_id, true ) instanceof WP_Post || get_post( $target_id ) instanceof WP_Post ) ) {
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
			if ( $error instanceof Translation_Conflict ) {
				$existing = $this->translations->get_translation( $source_id, $target_language );
				return null !== $existing ? $this->readable_existing_target( $existing ) : $this->error( 'pwmlang_translation_conflict', __( 'The target translation could not be attached because the group changed.', 'presswow-multilanguage' ), 409 );
			}
			return $this->error( 'pwmlang_translation_creation_failed', __( 'The post translation could not be created.', 'presswow-multilanguage' ), 500 );
		}

		++self::$event_sequence;
		$this->publications->publish_action( 'pwmlang_translation_created', array( 'post', $source_id, $target_id, $target_language, '' ), 'post-translation-created:' . self::$event_sequence );
		return $target_id;
	}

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
			$result = $this->language_lifecycle->with_language( $language, static fn(): int|WP_Error => wp_insert_post( $postarr, true ) );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, 10 );
		}
		if ( $result instanceof WP_Error || ! $this->availability->codes_match( $language, $this->post_languages->language( $result ) ) ) {
			throw new RuntimeException( $result instanceof WP_Error ? 'Core could not insert the translation draft.' : 'The translation draft language was not persisted.' );
		}
		return $result;
	}

	private function checkpoint( string $stage, int $post_id ): void {
		if ( null !== $this->checkpoint ) {
			( $this->checkpoint )( $stage, $post_id );
		}
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private function readable_existing_target( int $target_id ): int|WP_Error {
		return get_post( $target_id ) instanceof WP_Post && current_user_can( 'read_post', $target_id )
		? $target_id
		: $this->error( 'pwmlang_forbidden', __( 'The requested translation is unavailable.', 'presswow-multilanguage' ), 404 );
	}
}
