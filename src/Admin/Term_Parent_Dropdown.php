<?php
/**
 * Language-scoped native term parent dropdowns.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Term_Parent_Dropdown implements Hookable {

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Scoped_Context $context, private Object_Language_Reader $term_languages ) {}

	public function register_hooks(): void {
		add_filter( 'taxonomy_parent_dropdown_args', array( $this, 'scope' ), 10, 3 );
	}

	public function scope( mixed $args, mixed $taxonomy = '', mixed $screen = '' ): mixed {
		if ( is_array( $args ) && is_string( $taxonomy ) && is_string( $screen ) && $this->types->is_linked_taxonomy( $taxonomy ) ) {
			$term_id  = 'edit' === $screen && isset( $_REQUEST['tag_ID'] ) && is_scalar( $_REQUEST['tag_ID'] ) ? absint( wp_unslash( (string) $_REQUEST['tag_ID'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query scoping for the current edit screen.
			$language = 0 < $term_id && get_term( $term_id, $taxonomy ) instanceof \WP_Term ? $this->term_languages->language( $term_id ) : '';
			$language = '' !== $language ? $language : ( ! $this->context->current()->all_languages && '' !== (string) $this->context->current()->code ? (string) $this->context->current()->code : ( $this->languages->default()->code ?? '' ) );
			if ( '' !== $language ) {
				$args['language']        = $language;
				$args['suppress_filter'] = false;
			}
		}
		return $args;
	}
}
