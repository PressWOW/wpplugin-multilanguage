<?php
/**
 * Language metadata for WordPress native post inline editing.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use Walker_Category_Checklist;
use WP_Post;
use WP_Screen;

/** Adds canonical object languages without replacing WordPress's native form. */
final class Native_Inline_Edit_Taxonomies implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Post_Language_Reader $post_languages,
		private Language_Availability $availability
	) {}

	public function register_hooks(): void {
		add_action( 'add_inline_data', array( $this, 'render_post_language' ), 10, 1 );
		add_filter( 'wp_terms_checklist_args', array( $this, 'checklist_args' ), 10, 2 );
	}

	public function render_post_language( mixed $post ): void {
		if ( ! $post instanceof WP_Post || ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return;
		}
		$language = $this->canonical_language( $this->post_languages->language( $post->ID ) );
		printf( '<div class="pwmlang_post_language">%s</div>', esc_html( $language ) );
	}

	public function checklist_args( mixed $args, mixed $post_id = 0 ): mixed {
		if ( ! is_array( $args ) || ! is_numeric( $post_id ) ) {
			return $args;
		}
		$post_id  = (int) $post_id;
		$raw_tax  = $args['taxonomy'] ?? 'category';
		$taxonomy = is_scalar( $raw_tax ) ? sanitize_key( (string) $raw_tax ) : 'category';
		$walker   = $args['walker'] ?? null;
		if (
			0 !== $post_id
			|| ! $this->is_linked_post_list_screen()
			|| ! $this->types->is_linked_taxonomy( $taxonomy )
			|| ( is_object( $walker ) && Walker_Category_Checklist::class !== get_class( $walker ) )
		) {
			return $args;
		}
		$args['walker'] = new Native_Inline_Edit_Term_Walker( $this->availability );

		return $args;
	}

	private function is_linked_post_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof WP_Screen || 'edit' !== $screen->base ) {
			return false;
		}
		$post_type = '' === (string) $screen->post_type ? 'post' : (string) $screen->post_type;

		return $this->types->is_linked_post_type( $post_type );
	}

	private function canonical_language( string $language ): string {
		if ( ! $this->availability->is_registered_storage_readable( $language ) ) {
			return '';
		}

		return $this->availability->canonical_code( $language );
	}
}
