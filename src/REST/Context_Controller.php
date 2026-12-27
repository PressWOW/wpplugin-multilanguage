<?php
/**
 * REST request language context.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Content\Content_Editor_Access;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

final class Context_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'context';

	public function __construct(
		private Scoped_Context $context,
		private Language_Catalog $languages,
		private Content_Editor_Access $editor_access
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_context' ),
					'permission_callback' => '__return_true',
					'args'                => array(),
					'schema'              => array( $this, 'get_public_item_schema' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_context' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => array(
						'language' => array(
							'required'          => true,
							'type'              => 'string',
							'pattern'           => '^(?:[a-z]{2}|all)$',
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
					'schema'              => array( $this, 'get_public_item_schema' ),
				),
			)
		);
	}

	public function get_context(): WP_REST_Response {
		$current = $this->context->current();
		$default = $this->languages->default();

		return rest_ensure_response(
			array(
				'language'         => $current->code,
				'default_language' => null === $default ? '' : $default->code,
				'all_languages'    => $current->all_languages,
				'source'           => $current->source,
			)
		);
	}

	public function update_context( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = (string) $request['language'];
		if ( 'all' === $language ) {
			$this->context->replace( new Language_Context( null, true, 'rest' ) );
		} else {
			$record = $this->languages->get( $language );
			if ( null === $record || ! $record->active ) {
				return new WP_Error( 'pwmlang_invalid_language', __( 'The requested language is unavailable.', 'presswow-multilanguage' ), array( 'status' => 400 ) );
			}
			$this->context->replace( new Language_Context( $language, false, 'rest' ) );
		}

		return $this->get_context();
	}

	public function mutation_permission(): true|WP_Error {
		if ( ! $this->editor_access->allowed() ) {
			return new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to change language context.', 'presswow-multilanguage' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-context',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'language', 'default_language', 'all_languages', 'source' ),
			'properties'           => array(
				'language'         => array( 'type' => array( 'string', 'null' ) ),
				'default_language' => array( 'type' => 'string' ),
				'all_languages'    => array( 'type' => 'boolean' ),
				'source'           => array( 'type' => 'string' ),
			),
		);
	}
}
