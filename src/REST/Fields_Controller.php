<?php
/**
 * REST synchronization field registry.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Options\Option_Definition;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Fields_Controller extends REST_Controller {

	protected $rest_base = 'fields';

	public function __construct( private Field_Registry $fields, private Option_Registry $options ) {}

	public function register_routes(): void {
		$perm = fn(): true|WP_Error => $this->manage_options_permission( __( 'You are not allowed to inspect multilingual fields.', 'presswow-multilanguage' ) );
		$this->route( '', $this->endpoint( 'GET', 'list_fields', $perm, REST_Schemas::arg_set( 'field_kind', 'field_type' ) ) );
	}

	public function list_fields( WP_REST_Request $request ): WP_REST_Response {
		$kind = (string) $request['kind'];
		if ( 'option' === $kind ) {
			return rest_ensure_response(
				array_map(
					static fn( Option_Definition $d ): array => array(
						'key'         => $d->key(),
						'option'      => $d->option(),
						'path'        => $d->path(),
						'type'        => $d->type(),
						'object_kind' => 'option',
					),
					array_values( $this->options->all() )
				)
			);
		}
		$type = (string) $request['type'];
		if ( '' === $type ) {
			return rest_ensure_response( array() );
		}
		$defs = match ( $kind ) {
			'term'       => $this->fields->term_fields( $type ),
			'attachment' => $this->fields->attachment_fields(),
			default      => $this->fields->post_fields( $type ),
		};
		return rest_ensure_response(
			array_map(
				static fn( Field_Definition $d ): array => array(
					'key'         => $d->key(),
					'label'       => $d->label(),
					'copy'        => $d->copy_allowed(),
					'link'        => $d->link_allowed(),
					'object_kind' => $d->object_kind(),
				),
				array_values( $defs )
			)
		);
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::obj(
			array(
				'key'         => 'str',
				'label'       => 'str',
				'copy'        => 'bool',
				'link'        => 'bool',
				'object_kind' => 'str',
				'option'      => 'str',
				'path'        => 'str',
				'type'        => 'str',
			),
			array( 'key', 'object_kind' ),
			title: 'pwmlang-field'
		);
	}
}
