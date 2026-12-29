<?php
/**
 * REST languages collection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use WP_REST_Request;
use WP_REST_Response;

final class Languages_Controller extends REST_Controller {

	protected $rest_base = 'languages';

	public function __construct( private Language_Availability $availability ) {}

	public function register_routes(): void {
		$this->route( '', $this->endpoint( 'GET', 'list_languages', args: REST_Schemas::arg_set( 'active' ) ) );
	}

	public function list_languages( WP_REST_Request $request ): WP_REST_Response {
		$active_only = (bool) $request['active'] || ! current_user_can( 'manage_options' );
		return rest_ensure_response( array_map( fn( array $l ): array => $l + array( 'writable' => $this->availability->accepts_content_writes( (string) $l['code'] ) ), array_values( pwmlang_get_languages( $active_only ) ) ) );
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::schema( 'language' );
	}
}
