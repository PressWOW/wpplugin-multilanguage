<?php
/**
 * REST post translation lookup and mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Post_Link_Candidate_Search;
use PressWOW\MultiLanguage\Translations\Post_Link_Confirmation;
use PressWOW\MultiLanguage\Translations\Post_Link_Confirmation_Required;
use PressWOW\MultiLanguage\Translations\Translation_Authorization;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Operation_Failed;
use Throwable;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Owns the post translation REST resource.
 */
final class Post_Translations_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'translations';

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Availability $languages,
		private Post_Translations $translations,
		private Post_Translation_Creator $creator,
		private Post_Language_Changer $language_changer,
		private Translation_Visibility_Policy $visibility,
		private Translation_Resource_Projector $resources,
		private Post_Link_Candidate_Search $candidate_search,
		private Post_Link_Confirmation $confirmation,
		private Translation_REST_Errors $errors
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/post/(?P<id>[0-9]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_translations' ),
				'permission_callback' => array( $this, 'read_permission' ),
				'args'                => Translation_Arguments::id()
					+ Translation_Arguments::kind()
					+ Translation_Arguments::taxonomy()
					+ Translation_Arguments::lookup_context( true ),
				'schema'              => array( $this, 'get_item_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/post/(?P<id>[0-9]+)/candidates',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search_candidates' ),
				'permission_callback' => array( $this, 'mutation_permission' ),
				'args'                => Translation_Arguments::id() + Translation_Arguments::search(),
				'schema'              => array( $this, 'get_candidates_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/posts/(?P<id>[0-9]+)/create',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_translation' ),
				'permission_callback' => array( $this, 'mutation_permission' ),
				'args'                => Translation_Arguments::id() + Translation_Arguments::language(),
				'schema'              => array( $this, 'get_creation_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/post/(?P<id>[0-9]+)/link',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'link' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => Translation_Arguments::id()
						+ Translation_Arguments::kind()
						+ Translation_Arguments::taxonomy()
						+ Translation_Arguments::language()
						+ Translation_Arguments::post_link(),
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

	public function search_candidates( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response(
			$this->candidate_search->search( (int) $request['id'], (string) $request['search'] )
		);
	}

	public function get_translations( WP_REST_Request $request ): WP_REST_Response {
		$id        = (int) $request['id'];
		$is_editor = 'edit' === (string) $request['context'];
		$group     = $this->translations->get_map( $id );
		$map       = $group->translations();
		$members   = $is_editor ? $this->resources->editor_post_members( $id, $map ) : array();
		$resources = $is_editor
		? $this->resources->editor_posts( $id, $map, $members )
		: $this->resources->public_posts( $this->visibility->post_is_linked( $id ) ? $map : array() );

		return rest_ensure_response(
			array(
				'kind'         => 'post',
				'id'           => $id,
				'language'     => pwmlang_get_post_language( $id ),
				'grouped'      => $is_editor ? null !== $group->group_id() : null,
				'members'      => $members,
				'translations' => $this->add_edit_resources( $resources ),
			)
		);
	}

	public function create_translation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		$valid    = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		$result = $this->creator->create( (int) $request['id'], $language );
		if ( $result instanceof WP_Error ) {
			return $this->errors->normalize( $result );
		}
		$response = rest_ensure_response( array( 'id' => $result ) );
		$response->set_status( 201 );

		return $response;
	}

	public function link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$source_id = (int) $request['id'];
		$target_id = (int) $request['target_id'];
		$language  = (string) $request['language'];
		$valid     = $this->errors->require_language( $language );
		if ( $valid instanceof WP_Error ) {
			return $valid;
		}
		if ( ! Translation_Member_State::allows_mutation( $this->resources->post_member_state( $target_id ) ) ) {
			return $this->unavailable();
		}
		$authorize = $this->authorizer();
		try {
			$this->translations->coordinated_replace(
				$source_id,
				$target_id,
				$language,
				(string) $request['confirmation_token'],
				$authorize,
				fn(): mixed => $this->prepare_target_language( $target_id, $language )
			);
		} catch ( Post_Link_Confirmation_Required $error ) {
			return $this->errors->create(
				'pwmlang_confirmation_required',
				__( 'Confirm the affected translation-group changes.', 'presswow-multilanguage' ),
				409,
				array(
					'effects'            => $error->effects,
					'confirmation_token' => $this->confirmation->issue(
						$source_id,
						$target_id,
						$language,
						$error->effects,
						$error->fingerprint
					),
				)
			);
		} catch ( \PressWOW\MultiLanguage\Content\Post_Language_Change_Exception $error ) {
			return $this->errors->normalize( Post_Language_Change_Error_Mapper::map( $error ) );
		} catch ( Translation_Authorization ) {
			return $this->errors->create( 'pwmlang_forbidden', __( 'You cannot edit every affected object.', 'presswow-multilanguage' ), 403 );
		} catch ( Translation_Operation_Failed $error ) {
			return $this->errors->normalize( $error->error );
		} catch ( Translation_Conflict $error ) {
			return $error->requires_confirmation()
			? $this->errors->create( 'pwmlang_translation_exists', __( 'The target language already has a translation.', 'presswow-multilanguage' ), 409 )
			: $this->errors->create( 'pwmlang_group_conflict', __( 'The translation group changed.', 'presswow-multilanguage' ), 409 );
		}

		return $this->mutation_response( $target_id );
	}

	private function prepare_target_language( int $target_id, string $language ): mixed {
		$current = pwmlang_get_post_language( $target_id );
		if ( '' !== $current && ! $this->languages->is_registered_storage_readable( $current ) ) {
			return $this->errors->create(
				'pwmlang_invalid_assignment',
				__( 'The target object has an invalid language assignment.', 'presswow-multilanguage' ),
				400
			);
		}
		if ( '' !== $current && $this->languages->codes_match( $current, $language ) ) {
			return true;
		}

		return $this->language_changer->change( $target_id, $language );
	}

	public function unlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		try {
			$this->translations->unlink( $id, $this->authorizer() );
		} catch ( Translation_Authorization ) {
			return $this->errors->create( 'pwmlang_forbidden', __( 'You cannot edit every affected object.', 'presswow-multilanguage' ), 403 );
		} catch ( Throwable ) {
			return $this->errors->create( 'pwmlang_group_conflict', __( 'The translation group changed.', 'presswow-multilanguage' ), 409 );
		}

		return $this->mutation_response( $id );
	}

	public function read_permission( WP_REST_Request $request ): true|WP_Error {
		if ( ! $this->is_linked_post( (int) $request['id'] ) ) {
			return $this->unavailable();
		}
		if ( 'edit' === (string) $request['context'] ) {
			if (
				! is_user_logged_in()
				|| ! $this->visibility->post_is_editor_accessible( (int) $request['id'] )
			) {
				return $this->errors->create( 'pwmlang_forbidden', __( 'The requested object is unavailable.', 'presswow-multilanguage' ), 404 );
			}
			return true;
		}

		return $this->visibility->post_is_visible( (int) $request['id'] )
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
			! $this->is_linked_post( $id )
			|| ! Translation_Member_State::allows_mutation( $this->resources->post_member_state( $id ) )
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

	private function is_linked_post( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof \WP_Post && $this->types->is_linked_post_type( $post->post_type );
	}

	private function unavailable(): WP_Error {
		return $this->errors->create(
			'pwmlang_forbidden',
			__( 'The requested object is unavailable.', 'presswow-multilanguage' ),
			404
		);
	}

	private function mutation_response( int $post_id ): WP_REST_Response {
		$translations = $this->visibility->post_is_linked( $post_id )
		? $this->visibility->public_post_ids( $this->translations->get_map( $post_id )->translations() )
		: array();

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
	private function add_edit_resources( array $resources ): array {
		foreach ( $resources as &$resource ) {
			$id       = (int) $resource['id'];
			$editable = current_user_can( 'edit_post', $id );
			$edit_url = $editable ? get_edit_post_link( $id, 'raw' ) : false;

			$resource['editable'] = $editable && is_string( $edit_url ) && '' !== $edit_url;
			$resource['edit_url'] = $resource['editable'] ? $edit_url : null;
		}
		unset( $resource );

		return $resources;
	}

	private function authorizer(): callable {
		return static function ( array $members ): bool {
			foreach ( $members as $member_id ) {
				if ( ! current_user_can( 'edit_post', $member_id ) ) {
					return false;
				}
			}

			return true;
		};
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
	public function get_candidates_schema(): array {
		return Translation_Schemas::candidates();
	}

	/** @return array<string, mixed> */
	public function get_mutation_schema(): array {
		return Translation_Schemas::mutation();
	}
}
