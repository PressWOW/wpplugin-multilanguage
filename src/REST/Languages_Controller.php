<?php
/**
 * REST languages collection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

final class Languages_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'languages';

	public function __construct( private Language_Availability $availability ) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list_languages' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'active' => array(
						'type'              => 'boolean',
						'default'           => true,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
				'schema'              => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	public function list_languages( WP_REST_Request $request ): WP_REST_Response {
		$active_only = (bool) $request['active'] || ! current_user_can( 'manage_options' );
		$items       = array_map(
			fn( array $language ): array => $language + array(
				'writable' => $this->availability->accepts_content_writes( (string) $language['code'] ),
			),
			array_values( pwmlang_get_languages( $active_only ) )
		);

		return rest_ensure_response( $items );
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-language',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'writable', 'flag', 'flag_url', 'home_url', 'default' ),
			'properties'           => array(
				'code'        => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'locale'      => array(
					'type'      => 'string',
					'minLength' => 2,
					'maxLength' => 32,
				),
				'name'        => array( 'type' => 'string' ),
				'native_name' => array( 'type' => 'string' ),
				'direction'   => array(
					'type' => 'string',
					'enum' => array( 'ltr', 'rtl' ),
				),
				'position'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'active'      => array( 'type' => 'boolean' ),
				'writable'    => array( 'type' => 'boolean' ),
				'flag'        => array( 'type' => 'string' ),
				'flag_url'    => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'home_url'    => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'default'     => array( 'type' => 'boolean' ),
			),
		);
	}
}
