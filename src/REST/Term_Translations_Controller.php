<?php
/**
 * REST term translation lookup and mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/** Owns the term translation REST resource. */
final class Term_Translations_Controller extends REST_Controller {

	protected $rest_base = 'translations';

	public function __construct( private Content_Mode_Registry $types, private Term_Translations $translations, private Term_Translation_Creation_Service $creation, private Term_Translation_Mutation_Commands $mutations, private Translation_Visibility_Policy $visibility, private Translation_Resource_Projector $resources, private Term_Identity_Reader $term_identities, private Translation_REST_Errors $errors ) {}

	public function register_routes(): void {
		$edit = fn( WP_REST_Request $r ): true|WP_Error => $this->require_edit( $r, $this->types, false );
		$base = REST_Schemas::arg_set( 'id', 'kind', 'taxonomy' );
		$this->route( '/term/(?P<id>[0-9]+)', $this->endpoint( 'GET', 'get_translations', 'read_permission', $base + REST_Schemas::arg_set( 'term_context' ), 'get_item_schema' ) );
		$this->route( '/terms/(?P<id>[0-9]+)/create', $this->endpoint( 'POST', 'create_translation', $edit, REST_Schemas::arg_set( 'id', 'language', 'taxonomy_required' ), 'creation' ) );
		$this->route( '/term/(?P<id>[0-9]+)/link', $this->endpoint( 'POST', 'link', $edit, $base + REST_Schemas::arg_set( 'language', 'target_id', 'confirmed' ), 'mutation' ), $this->endpoint( 'DELETE', 'unlink', $edit, $base, 'mutation' ) );
	}

	public function get_translations( WP_REST_Request $request ): WP_REST_Response {
		$id       = (int) $request['id'];
		$taxonomy = (string) $request['taxonomy'];
		$items    = $this->resources->public_terms_from_taxonomy_map( $this->translations->get_map( $this->term_taxonomy_id( $id, $taxonomy ) )->translations(), $taxonomy, true );
		return rest_ensure_response(
			array(
				'kind'         => 'term',
				'id'           => $id,
				'language'     => pwmlang_get_term_language( $id ),
				'grouped'      => null,
				'members'      => array(),
				'translations' => $items,
			)
		);
	}

	public function create_translation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		$tt_id = $this->term_taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		if ( 1 > $tt_id ) {
			return $this->errors->create( 'pwmlang_forbidden', __( 'The requested term is unavailable.', 'presswow-multilanguage' ), 404 );
		}
		$result = $this->creation->create( $tt_id, $language );
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}
		$term_id = $this->term_identities->term_id( $result );
		$term    = 0 < $term_id ? get_term( $term_id ) : null;
		return $term instanceof WP_Term ? $this->created( $term->term_id ) : $this->errors->create( 'pwmlang_invalid_assignment', __( 'The created term could not be resolved.', 'presswow-multilanguage' ), 500 );
	}

	public function link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		$taxonomy  = (string) $request['taxonomy'];
		$source_id = $this->term_taxonomy_id( (int) $request['id'], $taxonomy );
		$target_id = $this->term_taxonomy_id( (int) $request['target_id'], $taxonomy );
		$allowed   = $this->require_edit_term_members( array( $source_id, $target_id ), $this->translations, $this->term_identities );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$result = $this->mutations->link( $source_id, $target_id, $language, (bool) $request['confirmed'] );
		return $result instanceof WP_Error ? $this->errors->normalize( $result ) : $this->mutation_response( $target_id );
	}

	public function unlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = $this->term_taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		$allowed = $this->require_edit_term_members( array( $id ), $this->translations, $this->term_identities );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		try {
			$result = $this->mutations->unlink( $id );
		} catch ( Throwable ) {
			return $this->group_conflict();
		}
		return $result instanceof WP_Error ? $this->errors->normalize( $result ) : $this->mutation_response( $id );
	}

	public function read_permission( WP_REST_Request $request ): true|WP_Error {
		$taxonomy = (string) $request['taxonomy'];
		return $this->types->is_linked_taxonomy( $taxonomy ) && $this->visibility->term_is_visible( $this->term_taxonomy_id( (int) $request['id'], $taxonomy ) ) ? true : $this->unavailable();
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::schema( 'lookup' );
	}

	private function mutation_response( int $term_taxonomy_id ): WP_REST_Response {
		$map = $this->visibility->term_is_linked( $term_taxonomy_id ) ? $this->translations->get_map( $term_taxonomy_id )->translations() : array();
		return $this->translations_response( $this->resources->public_term_ids_from_taxonomy_map( $map ) );
	}

	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		return taxonomy_exists( $taxonomy ) ? $this->term_identities->taxonomy_id( $term_id, $taxonomy ) : 0;
	}
}
