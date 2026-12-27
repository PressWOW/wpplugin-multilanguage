<?php
/**
 * Media-list multilingual behavior.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;

/**
 * Attachments use the same normalized post translation map and actions.
 */
final class Media_List implements Hookable {

	public function __construct(
		private Post_List $posts,
		private Content_Mode_Registry $types,
		private Post_Language_Reader $languages
	) {}

	public function register_hooks(): void {
		add_filter( 'manage_media_columns', array( $this->posts, 'columns' ) );
		add_action( 'manage_media_custom_column', array( $this->posts, 'render_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this->posts, 'row_actions' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'scope_parent_query' ), 0 );
	}

	/** Scope core's find-posts query to the selected attachment member. */
	public function scope_parent_query( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! wp_doing_ajax() ) {
			return;
		}
		// Core has validated the find-posts nonce before constructing this query.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only context inside core's nonce-protected AJAX callback.
		$action = isset( $_POST['action'] ) && is_scalar( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only context inside core's nonce-protected AJAX callback.
		$raw_id        = $_POST['pwmlang_attachment_id'] ?? 0;
		$attachment_id = is_scalar( $raw_id ) ? absint( wp_unslash( (string) $raw_id ) ) : 0;
		$attachment    = get_post( $attachment_id );
		if (
			'find_posts' !== $action
			|| ! $attachment instanceof WP_Post
			|| 'attachment' !== $attachment->post_type
			|| ! $this->types->is_linked_post_type( 'attachment' )
			|| ! current_user_can( 'edit_post', $attachment_id )
		) {
			return;
		}

		$language = $this->languages->language( $attachment_id );
		if ( '' === $language ) {
			return;
		}
		$post_types = array_values(
			array_filter(
				array_map( 'strval', (array) $query->get( 'post_type' ) ),
				array( $this->types, 'is_linked_post_type' )
			)
		);
		if ( empty( $post_types ) ) {
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$query->set( 'post_type', $post_types );
		$query->set( 'suppress_filters', false );
		$query->set( 'language', $language );
	}
}
