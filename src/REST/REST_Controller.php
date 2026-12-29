<?php
/**
 * Shared REST controller base.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use WP_Error;
use WP_Post;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/** Provides shared namespace, route registration, response, and authorization helpers for pwmlang/v1 controllers. */
abstract class REST_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * @param array<string, mixed> $args Route arguments.
	 * @return array<string, mixed>
	 */
	protected function endpoint( string $method, string $callback, string|callable $permission = '__return_true', array $args = array(), string|callable $schema = 'get_public_item_schema' ): array {
		return array(
			'methods'             => $method,
			'callback'            => array( $this, $callback ),
			'permission_callback' => is_string( $permission ) && '__return_true' !== $permission ? array( $this, $permission ) : $permission,
			'args'                => $args,
			'schema'              => is_string( $schema )
				? ( str_starts_with( $schema, 'get_' ) ? array( $this, $schema ) : static fn(): array => REST_Schemas::schema( $schema ) )
				: $schema,
		);
	}

	/**
	 * @param array<string, mixed> $first Endpoint definition.
	 * @param array<string, mixed> ...$more Additional endpoint definitions.
	 */
	protected function route( string $suffix, array $first, array ...$more ): void {
		register_rest_route( $this->namespace, '/' . $this->rest_base . $suffix, array() === $more ? $first : array( $first, ...$more ) );
	}

	/** @param array<string, mixed> $data Extra error data. */
	protected function error( string $code, string $message, int $status, array $data = array() ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) + $data );
	}

	protected function manage_options_permission( string $message ): true|WP_Error {
		return current_user_can( 'manage_options' ) ? true : $this->error( 'pwmlang_forbidden', $message, is_user_logged_in() ? 403 : 401 );
	}

	protected function unavailable(): WP_Error {
		return $this->error( 'pwmlang_forbidden', __( 'The requested object is unavailable.', 'presswow-multilanguage' ), 404 );
	}

	protected function forbidden_members(): WP_Error {
		return $this->error( 'pwmlang_forbidden', __( 'You cannot edit every affected object.', 'presswow-multilanguage' ), 403 );
	}

	protected function group_conflict(): WP_Error {
		return $this->error( 'pwmlang_group_conflict', __( 'The translation group changed.', 'presswow-multilanguage' ), 409 );
	}

	protected function created( int $id ): WP_REST_Response {
		return new WP_REST_Response( array( 'id' => $id ), 201 );
	}

	/** @param array<string, int> $translations Language-to-object-ID map. */
	protected function translations_response( array $translations ): WP_REST_Response {
		return rest_ensure_response( array( 'translations' => array() === $translations ? (object) array() : $translations ) );
	}

	protected function valid_language( Translation_REST_Errors $errors, WP_REST_Request $request ): string|WP_Error {
		$language = (string) $request['language'];
		$valid    = $errors->require_language( $language );
		return $valid instanceof WP_Error ? $valid : $language;
	}

	protected function can_mutate_post( int $id, ?Content_Mode_Registry $types = null ): bool {
		$post = get_post( $id );
		return $post instanceof WP_Post
		&& ( null === $types || $types->is_linked_post_type( $post->post_type ) )
		&& Translation_Member_State::allows_mutation( Translation_Member_State::project( true, 'trash' === $post->post_status, current_user_can( 'edit_post', $id ), false ) );
	}

	protected function require_edit( WP_REST_Request $request, Content_Mode_Registry $types, bool $is_post ): true|WP_Error {
		if ( ! is_user_logged_in() ) {
			return $this->error( 'pwmlang_forbidden', __( 'Authentication is required.', 'presswow-multilanguage' ), 401 );
		}
		$id = (int) $request['id'];
		$ok = $is_post ? $this->can_mutate_post( $id, $types ) : $types->is_linked_taxonomy( (string) $request['taxonomy'] ) && 0 < $id && current_user_can( 'edit_term', $id );
		return $ok ? true : $this->unavailable();
	}

	/** @param array<int, int> $seed Term-taxonomy IDs. */
	protected function require_edit_term_members( array $seed, Term_Translations $translations, Term_Identity_Reader $identities ): true|WP_Error {
		$members = array_unique( array_merge( $seed, ...array_map( static fn( int $id ): array => array_values( $translations->get_map( $id )->translations() ), $seed ) ) );
		foreach ( $members as $id ) {
			$term_id = $identities->term_id( $id );
			$term    = 0 < $term_id ? get_term( $term_id ) : null;
			if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
				return $this->forbidden_members();
			}
		}
		return true;
	}
}
