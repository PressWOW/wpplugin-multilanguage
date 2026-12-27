<?php
/**
 * Minimal WordPress post runtime for document-visibility unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

// phpcs:disable -- Deliberately minimal global WordPress test doubles.
if ( ! class_exists( 'WP_Post' ) ) {
	final class WP_Post {

		public int $ID = 1;

		public string $post_type = 'post';

		public string $post_status = 'publish';
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( int $post_id ): ?WP_Post {
		$post = $GLOBALS['pwmlang_document_visibility_post'] ?? null;

		return $post instanceof WP_Post && $post->ID === $post_id ? $post : null;
	}
}

if ( ! function_exists( 'is_post_publicly_viewable' ) ) {
	function is_post_publicly_viewable( WP_Post $post ): bool {
		return (bool) ( $GLOBALS['pwmlang_document_visibility_public'] ?? false );
	}
}
// phpcs:enable
