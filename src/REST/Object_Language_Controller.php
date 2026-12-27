<?php
/**
 * REST object-language mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/**
 * Owns post and term language mutation endpoints.
 */
final class Object_Language_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'objects';

	public function __construct(
		private Content_Mode_Registry $types,
		private Post_Language_Changer $post_changer,
		private Term_Translation_Mutation_Commands $term_mutations,
		private Term_Translations $term_translations,
		private Term_Identity_Reader $term_identities,
		private Translation_REST_Errors $errors
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/post/(?P<id>[0-9]+)/language',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'change_post_language' ),
				'permission_callback' => array( $this, 'post_permission' ),
				'args'                => Translation_Arguments::id()
					+ Translation_Arguments::kind()
					+ Translation_Arguments::taxonomy()
					+ Translation_Arguments::language(),
				'schema'              => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/term/(?P<id>[0-9]+)/language',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'change_term_language' ),
				'permission_callback' => array( $this, 'term_permission' ),
				'args'                => Translation_Arguments::id()
					+ Translation_Arguments::kind()
					+ Translation_Arguments::taxonomy()
					+ Translation_Arguments::language(),
				'schema'              => array( $this, 'get_item_schema' ),
			)
		);
	}

	public function change_post_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		$valid    = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		try {
			$this->post_changer->change( (int) $request['id'], $language );
		} catch ( \Throwable $error ) {
			return $this->errors->normalize( Post_Language_Change_Error_Mapper::map( $error ) );
		}

		return rest_ensure_response( array( 'language' => $language ) );
	}

	public function change_term_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		$valid    = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		$id      = $this->term_identities->taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		$allowed = $this->require_edit_members( array( $id ) );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$result = $this->term_mutations->change_language( $id, $language );
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}

		return rest_ensure_response( array( 'language' => $language ) );
	}

	public function post_permission( WP_REST_Request $request ): true|WP_Error {
		$allowed = $this->authenticated_permission();
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$id    = (int) $request['id'];
		$post  = get_post( $id );
		$state = Translation_Member_State::project(
			$post instanceof \WP_Post,
			$post instanceof \WP_Post && 'trash' === $post->post_status,
			$post instanceof \WP_Post && current_user_can( 'edit_post', $id ),
			false
		);
		if ( ! $post instanceof \WP_Post || ! $this->types->is_linked_post_type( $post->post_type ) || ! Translation_Member_State::allows_mutation( $state ) ) {
			return $this->unavailable();
		}

		return true;
	}

	public function term_permission( WP_REST_Request $request ): true|WP_Error {
		$allowed = $this->authenticated_permission();
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$id = (int) $request['id'];
		if (
			! $this->types->is_linked_taxonomy( (string) $request['taxonomy'] )
			|| 1 > $id
			|| ! current_user_can( 'edit_term', $id )
		) {
			return $this->unavailable();
		}

		return true;
	}

	private function authenticated_permission(): true|WP_Error {
		if ( ! is_user_logged_in() ) {
			return $this->errors->create( 'pwmlang_forbidden', __( 'Authentication is required.', 'presswow-multilanguage' ), 401 );
		}

		return true;
	}

	private function unavailable(): WP_Error {
		return $this->errors->create(
			'pwmlang_forbidden',
			__( 'The requested object is unavailable.', 'presswow-multilanguage' ),
			404
		);
	}

	/** @param array<int, int> $seed */
	private function require_edit_members( array $seed ): true|WP_Error {
		$members = array();
		foreach ( $seed as $id ) {
			$members[] = $id;
			$members   = array_merge( $members, array_values( $this->term_translations->get_map( $id )->translations() ) );
		}
		foreach ( array_unique( $members ) as $id ) {
			$term_id = $this->term_identities->term_id( $id );
			$term    = 0 < $term_id ? get_term( $term_id ) : null;
			if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
				return $this->errors->create( 'pwmlang_forbidden', __( 'You cannot edit every affected object.', 'presswow-multilanguage' ), 403 );
			}
		}

		return true;
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return Translation_Schemas::language_mutation();
	}
}
