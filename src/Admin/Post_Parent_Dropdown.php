<?php
/**
 * Language-scoped native Quick Edit page-parent dropdowns.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Screen;

/** Supplies row and option languages for the native Quick Edit control. */
final class Post_Parent_Dropdown implements Hookable {

	public function __construct( private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_filter( 'quick_edit_dropdown_pages_args', array( $this, 'dropdown_args' ), 10, 2 );
		add_filter( 'post_class', array( $this, 'row_classes' ), 10, 3 );
	}

	public function dropdown_args( mixed $args, mixed $bulk = false ): mixed {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$post_type = is_scalar( $args['post_type'] ?? '' ) ? sanitize_key( (string) $args['post_type'] ) : '';
		if ( $bulk || ! $this->supports( $post_type ) ) {
			return $args;
		}
		$args['walker'] = new Post_Parent_Dropdown_Walker();

		return $args;
	}

	public function row_classes( mixed $classes, mixed $_css_class = array(), mixed $post_id = 0 ): mixed {
		unset( $_css_class );
		if ( ! is_array( $classes ) || ! is_numeric( $post_id ) ) {
			return $classes;
		}
		$post_id   = (int) $post_id;
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = $screen instanceof WP_Screen ? sanitize_key( (string) $screen->post_type ) : '';
		if ( 'edit' !== ( $screen->base ?? '' ) || ! $this->supports( $post_type ) ) {
			return $classes;
		}
		$post     = get_post( $post_id );
		$values   = $post instanceof WP_Post ? get_object_vars( $post ) : array();
		$language = sanitize_key( (string) ( $values['language'] ?? '' ) );
		if ( '' !== $language ) {
			$classes[] = 'pwmlang-language-' . $language;
		}

		return $classes;
	}

	private function supports( string $post_type ): bool {
		return '' !== $post_type
		&& $this->types->is_linked_post_type( $post_type )
		&& is_post_type_hierarchical( $post_type );
	}
}
