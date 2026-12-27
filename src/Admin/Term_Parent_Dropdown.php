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
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Term;

/** Adds the intended child language to WordPress's native parent query. */
final class Term_Parent_Dropdown implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Scoped_Context $context,
		private Term_Language_Reader $term_languages
	) {}

	public function register_hooks(): void {
		add_filter( 'taxonomy_parent_dropdown_args', array( $this, 'scope' ), 10, 3 );
	}

	public function scope( mixed $args, mixed $taxonomy = '', mixed $screen = '' ): mixed {
		if ( ! is_array( $args ) || ! is_string( $taxonomy ) || ! is_string( $screen ) || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $args;
		}
		$language = 'edit' === $screen ? $this->edited_term_language( $taxonomy ) : '';
		if ( '' === $language ) {
			$current  = $this->context->current();
			$language = $current->all_languages ? '' : (string) $current->code;
		}
		if ( '' === $language ) {
			$language = $this->languages->default()->code ?? '';
		}
		if ( '' !== $language ) {
			$args['language']        = $language;
			$args['suppress_filter'] = false;
		}

		return $args;
	}

	private function edited_term_language( string $taxonomy ): string {
		$raw_id  = $_REQUEST['tag_ID'] ?? 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query scoping for the current edit screen.
		$term_id = is_scalar( $raw_id ) ? absint( wp_unslash( (string) $raw_id ) ) : 0;
		$term    = 0 < $term_id ? get_term( $term_id, $taxonomy ) : null;

		return $term instanceof WP_Term ? $this->term_languages->language( $term_id ) : '';
	}
}
