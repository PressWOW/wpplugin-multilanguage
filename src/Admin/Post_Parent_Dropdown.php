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

final class Post_Parent_Dropdown implements Hookable {

	public function __construct( private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_filter( 'quick_edit_dropdown_pages_args', array( $this, 'dropdown_args' ), 10, 2 );
		add_filter( 'post_class', array( $this, 'row_classes' ), 10, 3 );
	}

	public function dropdown_args( mixed $args, mixed $bulk = false ): mixed {
		if ( is_array( $args ) && ! $bulk && $this->supports( is_scalar( $args['post_type'] ?? '' ) ? sanitize_key( (string) $args['post_type'] ) : '' ) ) {
			$args['walker'] = new Post_Parent_Dropdown_Walker();
		}
		return $args;
	}

	public function row_classes( mixed $classes, mixed $_css_class = array(), mixed $post_id = 0 ): mixed {
		$screen = List_Table_Support::screen();
		$post   = is_array( $classes ) && is_numeric( $post_id ) && null !== $screen && 'edit' === $screen->base && $this->supports( sanitize_key( (string) $screen->post_type ) ) ? get_post( (int) $post_id ) : null;
		$lang   = $post instanceof \WP_Post ? sanitize_key( (string) ( get_object_vars( $post )['language'] ?? '' ) ) : '';
		return is_array( $classes ) && '' !== $lang ? array_merge( $classes, array( 'pwmlang-language-' . $lang ) ) : $classes;
	}

	private function supports( string $post_type ): bool {
		return '' !== $post_type && $this->types->is_linked_post_type( $post_type ) && is_post_type_hierarchical( $post_type );
	}
}
