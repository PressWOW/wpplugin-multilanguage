<?php
/**
 * Post translation creation action.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Error;
use WP_Post;

final class Post_Translation_Creation_Action {

	public function __construct( private Content_Mode_Registry $types, private Post_Translation_Creator $creator, private Attachment_Translator $attachments ) {}

	public function handle(): void {
		$post_id  = isset( $_GET['post_id'] ) && is_scalar( $_GET['post_id'] ) ? absint( wp_unslash( (string) $_GET['post_id'] ) ) : 0;
		$language = isset( $_GET['language'] ) && is_string( $_GET['language'] ) ? sanitize_key( wp_unslash( $_GET['language'] ) ) : '';
		List_Table_Support::normalize_nonce();
		if ( 1 > $post_id || ! $this->can_create( $post_id ) ) {
			wp_die( esc_html__( 'You cannot translate that post.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pwmlang_create_post_translation_' . $post_id . '_' . $language );
		List_Table_Support::finish_creation( $this->create( $post_id, $language ), static fn( int $id ): ?string => get_edit_post_link( $id, 'raw' ), 'edit.php' );
	}

	public function can_create( int $post_id ): bool {
		$post      = get_post( $post_id );
		$post_type = $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) && current_user_can( 'edit_post', $post_id ) ? get_post_type_object( $post->post_type ) : null;

		return null !== $post_type && isset( $post_type->cap->create_posts ) && current_user_can( $post_type->cap->create_posts );
	}

	public function create( int $post_id, string $language ): int|WP_Error {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			$target = $this->attachments->ensure_translations( $post_id, array( $language ) )[ $language ] ?? null;

			return is_int( $target ) ? $target : new WP_Error( 'pwmlang_attachment_translation_failed', __( 'The attachment translation could not be created.', 'presswow-multilanguage' ) );
		}

		return $this->creator->create( $post_id, $language );
	}

	public function url( int $post_id, string $language ): string {
		return List_Table_Support::creation_url( 'post', $post_id, $language );
	}
}
