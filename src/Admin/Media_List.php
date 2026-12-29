<?php
/**
 * Media-list multilingual behavior.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;

final class Media_List implements Hookable {

	public function __construct( private Post_List $posts, private Content_Mode_Registry $types, private Object_Language_Reader $languages ) {}

	public function register_hooks(): void {
		add_filter( 'manage_media_columns', array( $this->posts, 'columns' ) );
		add_action( 'manage_media_custom_column', array( $this->posts, 'render_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this->posts, 'row_actions' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'scope_parent_query' ), 0 );
	}

	public function scope_parent_query( mixed $query ): void {
		$action        = isset( $_POST['action'] ) && is_scalar( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only context inside core's nonce-protected find-posts AJAX callback.
		$attachment_id = isset( $_POST['pwmlang_attachment_id'] ) && is_scalar( $_POST['pwmlang_attachment_id'] ) ? absint( wp_unslash( (string) $_POST['pwmlang_attachment_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only context inside core's nonce-protected find-posts AJAX callback.
		$attachment    = $query instanceof WP_Query && wp_doing_ajax() && 'find_posts' === $action && 0 < $attachment_id && $this->types->is_linked_post_type( 'attachment' ) ? get_post( $attachment_id ) : null;
		$language      = $attachment instanceof WP_Post && 'attachment' === $attachment->post_type && current_user_can( 'edit_post', $attachment_id ) ? $this->languages->language( $attachment_id ) : '';
		if ( $query instanceof WP_Query && '' !== $language ) {
			$post_types = array_values( array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ), array( $this->types, 'is_linked_post_type' ) ) );
			if ( array() === $post_types ) {
				$query->set( 'post__in', array( 0 ) );
			} else {
				$query->set( 'post_type', $post_types );
				$query->set( 'suppress_filters', false );
				$query->set( 'language', $language );
			}
		}
	}
}
