<?php
/**
 * REST object-language mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Owns post and term language mutation endpoints. */
final class Object_Language_Controller extends REST_Controller {

	protected $rest_base = 'objects';

	public function __construct( private Content_Mode_Registry $types, private Post_Language_Changer $post_changer, private Term_Translation_Mutation_Commands $term_mutations, private Term_Translations $term_translations, private Term_Identity_Reader $term_identities, private Translation_REST_Errors $errors ) {}

	public function register_routes(): void {
		$args = REST_Schemas::arg_set( 'id', 'kind', 'taxonomy', 'language' );
		foreach ( array( 'post', 'term' ) as $kind ) {
			$perm = fn( WP_REST_Request $r ): true|WP_Error => $this->require_edit( $r, $this->types, 'post' === $kind );
			$this->route( '/' . $kind . '/(?P<id>[0-9]+)/language', $this->endpoint( 'POST', 'change_' . $kind . '_language', $perm, $args, 'get_item_schema' ) );
		}
	}

	public function change_post_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		try {
			$this->post_changer->change( (int) $request['id'], $language );
		} catch ( Throwable $error ) {
			return $this->errors->normalize( Post_Language_Change_Error_Mapper::map( $error ) );
		}
		return rest_ensure_response( array( 'language' => $language ) );
	}

	public function change_term_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		$id      = $this->term_identities->taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		$allowed = $this->require_edit_term_members( array( $id ), $this->term_translations, $this->term_identities );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$result = $this->term_mutations->change_language( $id, $language );
		return $result instanceof WP_Error ? $this->errors->normalize( $result ) : rest_ensure_response( array( 'language' => $language ) );
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::schema( 'language_mutation' );
	}
}
