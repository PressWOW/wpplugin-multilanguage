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
use WP_Error;
use WP_Term;

/** Owns authorization and mutation for the taxonomy-aware admin-post request. */
final class Term_Translation_Creation_Action {

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Translation_Creation_Service $creator,
		private Term_Identity_Reader $identities
	) {}

	public function handle(): void {
		$raw_term_id  = $_GET['term_id'] ?? null;
		$term_id      = is_scalar( $raw_term_id ) ? absint( (string) wp_unslash( (string) $raw_term_id ) ) : 0;
		$raw_taxonomy = $_GET['taxonomy'] ?? null;
		$taxonomy     = is_string( $raw_taxonomy ) ? sanitize_key( wp_unslash( $raw_taxonomy ) ) : '';
		$raw_language = $_GET['language'] ?? null;
		$language     = is_string( $raw_language ) ? sanitize_key( wp_unslash( $raw_language ) ) : '';
		$this->normalize_nonce();
		if ( 1 > $term_id || ! $this->can_create( $taxonomy ) ) {
			wp_die( esc_html__( 'You cannot translate that term.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $this->nonce_action( $term_id, $taxonomy, $language ) );
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			wp_die( esc_html__( 'The source term no longer exists.', 'presswow-multilanguage' ), '', array( 'response' => 404 ) );
		}
		$result = $this->creator->create( $term->term_taxonomy_id, $language );
		if ( $result instanceof WP_Error ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		$target_id = $this->identities->term_id( $result, $taxonomy );
		$edit_url  = 0 === $target_id ? null : get_edit_term_link( $target_id, $taxonomy );
		wp_safe_redirect( null === $edit_url ? admin_url( 'edit-tags.php?taxonomy=' . $taxonomy ) : $edit_url );
		exit;
	}

	public function can_create( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );

		return $this->types->is_linked_taxonomy( $taxonomy )
		&& false !== $object
		&& current_user_can( $object->cap->manage_terms )
		&& current_user_can( $object->cap->edit_terms );
	}

	public function url( int $term_id, string $taxonomy, string $language ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'pwmlang_create_term_translation',
					'term_id'  => $term_id,
					'taxonomy' => $taxonomy,
					'language' => $language,
				),
				admin_url( 'admin-post.php' )
			),
			$this->nonce_action( $term_id, $taxonomy, $language )
		);
	}

	private function nonce_action( int $term_id, string $taxonomy, string $language ): string {
		return 'pwmlang_create_term_translation_' . $term_id . '_' . $taxonomy . '_' . $language;
	}

	private function normalize_nonce(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The value is normalized immediately before check_admin_referer().
		$nonce                = $_REQUEST['_wpnonce'] ?? null;
		$_REQUEST['_wpnonce'] = is_string( $nonce ) ? sanitize_text_field( wp_unslash( $nonce ) ) : '';
	}
}
