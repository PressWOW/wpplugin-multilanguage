<?php
/**
 * REST term translation lookup and mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use Throwable;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/**
 * Owns the term translation REST resource.
 */
final class Term_Translations_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'translations';

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Translations $translations,
		private Term_Translation_Creation_Service $creation,
		private Term_Translation_Mutation_Commands $mutations,
		private Translation_Visibility_Policy $visibility,
		private Translation_Resource_Projector $resources,
		private Term_Identity_Reader $term_identities,
		private Translation_REST_Errors $errors
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/term/(?P<id>[0-9]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_translations' ),
				'permission_callback' => array( $this, 'read_permission' ),
				'args'                => Translation_Arguments::id()
					+ Translation_Arguments::kind()
					+ Translation_Arguments::taxonomy()
					+ Translation_Arguments::lookup_context( false ),
				'schema'              => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/terms/(?P<id>[0-9]+)/create',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_translation' ),
				'permission_callback' => array( $this, 'mutation_permission' ),
				'args'                => Translation_Arguments::id()
					+ Translation_Arguments::language()
					+ Translation_Arguments::taxonomy( true ),
				'schema'              => array( $this, 'get_creation_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/term/(?P<id>[0-9]+)/link',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'link' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => Translation_Arguments::id()
						+ Translation_Arguments::kind()
						+ Translation_Arguments::taxonomy()
						+ Translation_Arguments::language()
						+ Translation_Arguments::link(),
					'schema'              => array( $this, 'get_mutation_schema' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unlink' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => Translation_Arguments::id()
						+ Translation_Arguments::kind()
						+ Translation_Arguments::taxonomy(),
					'schema'              => array( $this, 'get_mutation_schema' ),
				),
			)
		);
	}

	public function get_translations( WP_REST_Request $request ): WP_REST_Response {
		$id                    = (int) $request['id'];
		$taxonomy              = (string) $request['taxonomy'];
		$term_taxonomy_id      = $this->term_taxonomy_id( $id, $taxonomy );
		$translation_resources = $this->resources->public_terms_from_taxonomy_map(
			$this->translations->get_map( $term_taxonomy_id )->translations(),
			$taxonomy
		);

		return rest_ensure_response(
			array(
				'kind'         => 'term',
				'id'           => $id,
				'language'     => pwmlang_get_term_language( $id ),
				'grouped'      => null,
				'members'      => array(),
				'translations' => $this->add_edit_resources( $taxonomy, $translation_resources ),
			)
		);
	}

	public function create_translation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		$valid    = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		$term_taxonomy_id = $this->term_taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		if ( 1 > $term_taxonomy_id ) {
			return $this->errors->create( 'pwmlang_forbidden', __( 'The requested term is unavailable.', 'presswow-multilanguage' ), 404 );
		}
		$result = $this->creation->create( $term_taxonomy_id, $language );
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}
		$term = $this->term_from_taxonomy_id( $result );
		if ( ! $term instanceof WP_Term ) {
			return $this->errors->create( 'pwmlang_invalid_assignment', __( 'The created term could not be resolved.', 'presswow-multilanguage' ), 500 );
		}
		$response = rest_ensure_response( array( 'id' => $term->term_id ) );
		$response->set_status( 201 );

		return $response;
	}

	public function link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		$valid    = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		$taxonomy  = (string) $request['taxonomy'];
		$source_id = $this->term_taxonomy_id( (int) $request['id'], $taxonomy );
		$target_id = $this->term_taxonomy_id( (int) $request['target_id'], $taxonomy );
		$allowed   = $this->require_edit_members( array( $source_id, $target_id ) );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		$result = $this->mutations->link( $source_id, $target_id, $language, (bool) $request['confirmed'] );
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}

		return $this->mutation_response( $target_id );
	}

	public function unlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = $this->term_taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );
		$allowed = $this->require_edit_members( array( $id ) );
		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}
		try {
			$result = $this->mutations->unlink( $id );
		} catch ( Throwable ) {
			return $this->errors->create( 'pwmlang_group_conflict', __( 'The translation group changed.', 'presswow-multilanguage' ), 409 );
		}
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}

		return $this->mutation_response( $id );
	}

	public function read_permission( WP_REST_Request $request ): true|WP_Error {
		if ( ! $this->types->is_linked_taxonomy( (string) $request['taxonomy'] ) ) {
			return $this->unavailable();
		}
		$term_taxonomy_id = $this->term_taxonomy_id( (int) $request['id'], (string) $request['taxonomy'] );

		return $this->visibility->term_is_visible( $term_taxonomy_id )
		? true
		: $this->errors->create( 'pwmlang_forbidden', __( 'The requested object is unavailable.', 'presswow-multilanguage' ), 404 );
	}

	public function mutation_permission( WP_REST_Request $request ): true|WP_Error {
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
			$members   = array_merge( $members, array_values( $this->translations->get_map( $id )->translations() ) );
		}
		foreach ( array_unique( $members ) as $id ) {
			$term = $this->term_from_taxonomy_id( $id );
			if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
				return $this->errors->create( 'pwmlang_forbidden', __( 'You cannot edit every affected object.', 'presswow-multilanguage' ), 403 );
			}
		}

		return true;
	}

	private function mutation_response( int $term_taxonomy_id ): WP_REST_Response {
		$map          = $this->visibility->term_is_linked( $term_taxonomy_id )
		? $this->translations->get_map( $term_taxonomy_id )->translations()
		: array();
		$translations = $this->resources->public_term_ids_from_taxonomy_map(
			$map
		);

		return rest_ensure_response(
			array(
				'translations' => empty( $translations ) ? (object) array() : $translations,
			)
		);
	}

	/**
	 * @param array<int, array{language:string,id:int,url:string}> $resources Translation resources.
	 * @return array<int, array{language:string,id:int,url:string,editable:bool,edit_url:?string}>
	 */
	private function add_edit_resources( string $taxonomy, array $resources ): array {
		foreach ( $resources as &$resource ) {
			$id       = (int) $resource['id'];
			$editable = current_user_can( 'edit_term', $id );
			$edit_url = $editable ? get_edit_term_link( $id, $taxonomy ) : false;

			$resource['editable'] = $editable && is_string( $edit_url ) && '' !== $edit_url;
			$resource['edit_url'] = $resource['editable'] ? $edit_url : null;
		}
		unset( $resource );

		return $resources;
	}

	private function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		return taxonomy_exists( $taxonomy ) ? $this->term_identities->taxonomy_id( $term_id, $taxonomy ) : 0;
	}

	private function term_from_taxonomy_id( int $id ): ?WP_Term {
		$term_id = $this->term_identities->term_id( $id );
		$term    = 0 < $term_id ? get_term( $term_id ) : null;

		return $term instanceof WP_Term ? $term : null;
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return Translation_Schemas::lookup();
	}

	/** @return array<string, mixed> */
	public function get_creation_schema(): array {
		return Translation_Schemas::creation();
	}

	/** @return array<string, mixed> */
	public function get_mutation_schema(): array {
		return Translation_Schemas::mutation();
	}
}
