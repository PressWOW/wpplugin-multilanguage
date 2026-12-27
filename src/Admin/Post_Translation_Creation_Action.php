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

/** Owns authorization and mutation for the admin-post creation request. */
final class Post_Translation_Creation_Action {

	public function __construct(
		private Content_Mode_Registry $types,
		private Post_Translation_Creator $creator,
		private Attachment_Translator $attachments
	) {}

	public function handle(): void {
		$raw_post_id  = $_GET['post_id'] ?? null;
		$post_id      = is_scalar( $raw_post_id ) ? absint( (string) wp_unslash( (string) $raw_post_id ) ) : 0;
		$raw_language = $_GET['language'] ?? null;
		$language     = is_string( $raw_language ) ? sanitize_key( wp_unslash( $raw_language ) ) : '';
		$this->normalize_nonce();
		if ( 1 > $post_id || ! $this->can_create( $post_id ) ) {
			wp_die( esc_html__( 'You cannot translate that post.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $this->nonce_action( $post_id, $language ) );
		$result = $this->create( $post_id, $language );
		if ( $result instanceof WP_Error ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		$edit_url = get_edit_post_link( $result, 'raw' );
		wp_safe_redirect( null === $edit_url ? admin_url( 'edit.php' ) : $edit_url );
		exit;
	}

	public function can_create( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || ! $this->types->is_linked_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$post_type = get_post_type_object( $post->post_type );

		return null !== $post_type
		&& isset( $post_type->cap->create_posts )
		&& current_user_can( $post_type->cap->create_posts );
	}

	public function create( int $post_id, string $language ): int|WP_Error {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			$translations = $this->attachments->ensure_translations( $post_id, array( $language ) );
			$target       = $translations[ $language ] ?? null;

			return is_int( $target )
			? $target
			: new WP_Error( 'pwmlang_attachment_translation_failed', __( 'The attachment translation could not be created.', 'presswow-multilanguage' ) );
		}

		return $this->creator->create( $post_id, $language );
	}

	public function url( int $post_id, string $language ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'pwmlang_create_post_translation',
					'post_id'  => $post_id,
					'language' => $language,
				),
				admin_url( 'admin-post.php' )
			),
			$this->nonce_action( $post_id, $language )
		);
	}

	private function nonce_action( int $post_id, string $language ): string {
		return 'pwmlang_create_post_translation_' . $post_id . '_' . $language;
	}

	private function normalize_nonce(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The value is normalized immediately before check_admin_referer().
		$nonce                = $_REQUEST['_wpnonce'] ?? null;
		$_REQUEST['_wpnonce'] = is_string( $nonce ) ? sanitize_text_field( wp_unslash( $nonce ) ) : '';
	}
}
