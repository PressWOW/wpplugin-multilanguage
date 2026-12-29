<?php
/**
 * Term translation creation action.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use WP_Term;

final class Term_Translation_Creation_Action {

	public function __construct( private Content_Mode_Registry $types, private Term_Translation_Creation_Service $creator, private Term_Identity_Reader $identities ) {}

	public function handle(): void {
		$term_id  = isset( $_GET['term_id'] ) && is_scalar( $_GET['term_id'] ) ? absint( wp_unslash( (string) $_GET['term_id'] ) ) : 0;
		$taxonomy = isset( $_GET['taxonomy'] ) && is_string( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
		$language = isset( $_GET['language'] ) && is_string( $_GET['language'] ) ? sanitize_key( wp_unslash( $_GET['language'] ) ) : '';
		List_Table_Support::normalize_nonce();
		if ( 1 > $term_id || ! $this->can_create( $taxonomy ) ) {
			wp_die( esc_html__( 'You cannot translate that term.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pwmlang_create_term_translation_' . $term_id . '_' . $taxonomy . '_' . $language );
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			wp_die( esc_html__( 'The source term no longer exists.', 'presswow-multilanguage' ), '', array( 'response' => 404 ) );
		}
		List_Table_Support::finish_creation( $this->creator->create( $term->term_taxonomy_id, $language ), fn( int $tt_id ): ?string => get_edit_term_link( $this->identities->term_id( $tt_id, $taxonomy ), $taxonomy ), 'edit-tags.php?taxonomy=' . $taxonomy );
	}

	public function can_create( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );

		return $this->types->is_linked_taxonomy( $taxonomy ) && false !== $object && current_user_can( $object->cap->manage_terms ) && current_user_can( $object->cap->edit_terms );
	}

	public function url( int $term_id, string $taxonomy, string $language ): string {
		return List_Table_Support::creation_url( 'term', $term_id, $language, $taxonomy );
	}
}
