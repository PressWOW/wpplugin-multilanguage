<?php
/**
 * REST synchronization field registry.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Options\Option_Definition;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

final class Fields_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'fields';

	public function __construct(
		private Field_Registry $fields,
		private Attachment_Field_Registry $attachments,
		private Option_Registry $options
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_fields' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'kind' => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'post', 'term', 'attachment', 'option' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'type' => array(
						'required'          => false,
						'type'              => 'string',
						'pattern'           => '^[a-z][a-z0-9_-]{0,31}$',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
				'schema'              => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	public function list_fields( WP_REST_Request $request ): WP_REST_Response {
		$kind = (string) $request['kind'];
		if ( 'option' === $kind ) {
			$items = array_map( array( $this, 'prepare_option' ), array_values( $this->options->all() ) );
			return rest_ensure_response( $items );
		}
		if ( '' === (string) $request['type'] ) {
			return rest_ensure_response( array() );
		}
		if ( 'term' === $kind ) {
			$definitions = $this->fields->term_fields( (string) $request['type'] );
		} elseif ( 'attachment' === $kind ) {
			$definitions = $this->attachments->available();
		} else {
			$definitions = $this->fields->post_fields( (string) $request['type'] );
		}
		$items = array_map( array( $this, 'prepare_definition' ), array_values( $definitions ) );

		return rest_ensure_response( $items );
	}

	public function permission(): true|WP_Error {
		return current_user_can( 'manage_options' )
		? true
		: new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to inspect multilingual fields.', 'presswow-multilanguage' ), array( 'status' => is_user_logged_in() ? 403 : 401 ) );
	}

	/** @return array<string, mixed> */
	private function prepare_definition( Field_Definition $definition ): array {
		return array(
			'key'         => $definition->key(),
			'label'       => $definition->label(),
			'copy'        => $definition->copy_allowed(),
			'link'        => $definition->link_allowed(),
			'object_kind' => $definition->object_kind(),
		);
	}

	/** @return array<string, mixed> */
	private function prepare_option( Option_Definition $definition ): array {
		return array(
			'key'         => $definition->key(),
			'option'      => $definition->option(),
			'path'        => $definition->path(),
			'type'        => $definition->type(),
			'object_kind' => 'option',
		);
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-field',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'key', 'object_kind' ),
			'properties'           => array(
				'key'         => array( 'type' => 'string' ),
				'label'       => array( 'type' => 'string' ),
				'copy'        => array( 'type' => 'boolean' ),
				'link'        => array( 'type' => 'boolean' ),
				'object_kind' => array( 'type' => 'string' ),
				'option'      => array( 'type' => 'string' ),
				'path'        => array( 'type' => 'string' ),
				'type'        => array( 'type' => 'string' ),
			),
		);
	}
}
