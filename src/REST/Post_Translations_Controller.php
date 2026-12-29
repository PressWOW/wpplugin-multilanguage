<?php
/**
 * REST post translation lookup and mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Content\Post_Language_Change_Exception;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Link_Candidate_Search;
use PressWOW\MultiLanguage\Translations\Post_Link_Confirmation;
use PressWOW\MultiLanguage\Translations\Post_Link_Confirmation_Required;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Authorization;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Operation_Failed;
use Throwable;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/** Owns the post translation REST resource. */
final class Post_Translations_Controller extends REST_Controller {

	protected $rest_base = 'translations';

	public function __construct( private Content_Mode_Registry $types, private Language_Availability $languages, private Post_Translations $translations, private Post_Translation_Creator $creator, private Post_Language_Changer $language_changer, private Translation_Visibility_Policy $visibility, private Translation_Resource_Projector $resources, private Post_Link_Candidate_Search $candidate_search, private Post_Link_Confirmation $confirmation, private Translation_REST_Errors $errors ) {}

	public function register_routes(): void {
		$edit = fn( WP_REST_Request $r ): true|WP_Error => $this->require_edit( $r, $this->types, true );
		$base = REST_Schemas::arg_set( 'id', 'kind', 'taxonomy' );
		$this->route( '/post/(?P<id>[0-9]+)', $this->endpoint( 'GET', 'get_translations', 'read_permission', $base + REST_Schemas::arg_set( 'post_context' ), 'get_item_schema' ) );
		$this->route( '/post/(?P<id>[0-9]+)/candidates', $this->endpoint( 'GET', 'search_candidates', $edit, REST_Schemas::arg_set( 'id', 'search' ), 'candidates' ) );
		$this->route( '/posts/(?P<id>[0-9]+)/create', $this->endpoint( 'POST', 'create_translation', $edit, REST_Schemas::arg_set( 'id', 'language' ), 'creation' ) );
		$this->route( '/post/(?P<id>[0-9]+)/link', $this->endpoint( 'POST', 'link', $edit, $base + REST_Schemas::arg_set( 'language', 'target_id', 'confirmation_token' ), 'mutation' ), $this->endpoint( 'DELETE', 'unlink', $edit, $base, 'mutation' ) );
	}

	public function search_candidates( WP_REST_Request $request ): WP_REST_Response {
		return rest_ensure_response( $this->candidate_search->search( (int) $request['id'], (string) $request['search'] ) );
	}

	public function get_translations( WP_REST_Request $request ): WP_REST_Response {
		$id        = (int) $request['id'];
		$is_editor = 'edit' === (string) $request['context'];
		$group     = $this->translations->get_map( $id );
		$map       = $group->translations();
		$members   = $is_editor ? $this->resources->editor_post_members( $id, $map ) : array();
		$items     = $is_editor ? $this->resources->editor_posts( $id, $map, $members, true ) : $this->resources->public_posts( $this->visibility->post_is_linked( $id ) ? $map : array(), true );
		return rest_ensure_response(
			array(
				'kind'         => 'post',
				'id'           => $id,
				'language'     => pwmlang_get_post_language( $id ),
				'grouped'      => $is_editor ? null !== $group->group_id() : null,
				'members'      => $members,
				'translations' => $items,
			)
		);
	}

	public function create_translation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		$result = $this->creator->create( (int) $request['id'], $language );
		return $result instanceof WP_Error ? $this->errors->normalize( $result ) : $this->created( $result );
	}

	public function link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = $this->valid_language( $this->errors, $request );
		if ( $language instanceof WP_Error ) {
			return $language;
		}
		$source_id = (int) $request['id'];
		$target_id = (int) $request['target_id'];
		if ( ! $this->can_mutate_post( $target_id ) ) {
			return $this->unavailable();
		}
		try {
			$this->translations->coordinated_replace( $source_id, $target_id, $language, (string) $request['confirmation_token'], $this->authorizer(), fn(): mixed => $this->prepare_target_language( $target_id, $language ) );
		} catch ( Post_Link_Confirmation_Required $error ) {
			$data = array(
				'effects'            => $error->effects,
				'confirmation_token' => $this->confirmation->issue( $source_id, $target_id, $language, $error->effects, $error->fingerprint ),
			);
			return $this->errors->create( 'pwmlang_confirmation_required', __( 'Confirm the affected translation-group changes.', 'presswow-multilanguage' ), 409, $data );
		} catch ( Post_Language_Change_Exception $error ) {
			return $this->errors->normalize( Post_Language_Change_Error_Mapper::map( $error ) );
		} catch ( Translation_Authorization ) {
			return $this->forbidden_members();
		} catch ( Translation_Operation_Failed $error ) {
			return $this->errors->normalize( $error->error );
		} catch ( Translation_Conflict $error ) {
			return $error->requires_confirmation() ? $this->errors->create( 'pwmlang_translation_exists', __( 'The target language already has a translation.', 'presswow-multilanguage' ), 409 ) : $this->group_conflict();
		}
		return $this->mutation_response( $target_id );
	}

	public function unlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		try {
			$this->translations->unlink( $id, $this->authorizer() );
		} catch ( Translation_Authorization ) {
			return $this->forbidden_members();
		} catch ( Throwable ) {
			return $this->group_conflict();
		}
		return $this->mutation_response( $id );
	}

	public function read_permission( WP_REST_Request $request ): true|WP_Error {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		$ok   = $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) && ( 'edit' === (string) $request['context'] ? is_user_logged_in() && $this->visibility->post_is_editor_accessible( $id ) : $this->visibility->post_is_visible( $id ) );
		return $ok ? true : $this->unavailable();
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::schema( 'lookup' );
	}

	private function prepare_target_language( int $target_id, string $language ): mixed {
		$current = pwmlang_get_post_language( $target_id );
		if ( '' !== $current && ! $this->languages->is_registered_storage_readable( $current ) ) {
			return $this->errors->create( 'pwmlang_invalid_assignment', __( 'The target object has an invalid language assignment.', 'presswow-multilanguage' ), 400 );
		}
		return '' !== $current && $this->languages->codes_match( $current, $language ) ? true : $this->language_changer->change( $target_id, $language );
	}

	private function mutation_response( int $post_id ): WP_REST_Response {
		return $this->translations_response( $this->visibility->post_is_linked( $post_id ) ? $this->visibility->public_post_ids( $this->translations->get_map( $post_id )->translations() ) : array() );
	}

	private function authorizer(): callable {
		return static fn( array $members ): bool => array_all( $members, static fn( mixed $id ): bool => current_user_can( 'edit_post', (int) $id ) );
	}
}
