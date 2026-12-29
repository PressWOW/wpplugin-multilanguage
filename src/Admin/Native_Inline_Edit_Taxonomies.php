<?php
/**
 * Language metadata for WordPress native post inline editing.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use Walker_Category_Checklist;
use WP_Post;

final class Native_Inline_Edit_Taxonomies implements Hookable {

	public function __construct( private Content_Mode_Registry $types, private Object_Language_Reader $post_languages, private Language_Availability $availability ) {}

	public function register_hooks(): void {
		add_action( 'add_inline_data', array( $this, 'render_post_language' ), 10, 1 );
		add_filter( 'wp_terms_checklist_args', array( $this, 'checklist_args' ), 10, 2 );
	}

	public function render_post_language( mixed $post ): void {
		if ( $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) ) {
			$fields = get_object_vars( $post );
			$raw    = array_key_exists( 'language', $fields ) ? ( is_string( $fields['language'] ) ? $fields['language'] : '' ) : $this->post_languages->language( $post->ID );
			printf( '<div class="pwmlang_post_language">%s</div>', esc_html( List_Table_Support::canonical_language( $this->availability, $raw ) ) );
		}
	}

	public function checklist_args( mixed $args, mixed $post_id = 0 ): mixed {
		$screen = List_Table_Support::screen();
		if ( is_array( $args ) && is_numeric( $post_id ) && 0 === (int) $post_id && null !== $screen && 'edit' === $screen->base ) {
			$post_type = '' === (string) $screen->post_type ? 'post' : (string) $screen->post_type;
			$taxonomy  = is_scalar( $args['taxonomy'] ?? 'category' ) ? sanitize_key( (string) ( $args['taxonomy'] ?? 'category' ) ) : 'category';
			$walker    = $args['walker'] ?? null;
			if ( $this->types->is_linked_post_type( $post_type ) && $this->types->is_linked_taxonomy( $taxonomy ) && ( ! is_object( $walker ) || Walker_Category_Checklist::class === get_class( $walker ) ) ) {
				$args['walker'] = new Native_Inline_Edit_Term_Walker( $this->availability );
			}
		}

		return $args;
	}
}
