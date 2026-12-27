<?php
/**
 * REST multilingual settings mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use Throwable;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

final class Settings_Controller extends WP_REST_Controller implements Hookable {

	protected $namespace = 'pwmlang/v1';

	protected $rest_base = 'settings';

	public function __construct(
		private Language_Catalog $languages,
		private Content_Mode_Registry $modes,
		private Settings_Commands $commands,
		private Settings_REST_Schema $rest_schema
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
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'read_permission' ),
					'args'                => array(),
					'schema'              => array( $this, 'get_public_item_schema' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'mutation_permission' ),
					'args'                => $this->rest_schema->mutation_args(),
					'schema'              => array( $this, 'get_public_item_schema' ),
				),
			)
		);
	}

	public function get_settings(): WP_REST_Response {
		$default   = $this->languages->default();
		$languages = array();
		foreach ( $this->languages->all( false ) as $language ) {
			$languages[] = $language->to_array();
		}

		return rest_ensure_response(
			array(
				'languages'        => $languages,
				'default_language' => null === $default ? '' : $default->code,
				'post_type_modes'  => $this->mode_map( $this->modes->linked_post_types(), $this->modes->integrated_post_types() ),
				'taxonomy_modes'   => $this->mode_map( $this->modes->linked_taxonomies(), $this->modes->integrated_taxonomies() ),
			)
		);
	}

	public function update_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$action   = (string) $request['action'];
		$required = array(
			'add_language'       => array( 'language' ),
			'update_language'    => array( 'code', 'language' ),
			'activate_language'  => array( 'code', 'active' ),
			'set_default'        => array( 'code' ),
			'reorder_languages'  => array( 'codes' ),
			'change_code'        => array( 'code', 'target_code' ),
			'delete_language'    => array( 'code', 'replacement' ),
			'set_post_type_mode' => array( 'object_type', 'mode' ),
			'set_taxonomy_mode'  => array( 'object_type', 'mode' ),
		);
		foreach ( $required[ $action ] ?? array() as $parameter ) {
			if ( ! $request->has_param( $parameter ) ) {
				return new WP_Error( 'pwmlang_invalid_assignment', __( 'The settings action is missing required data.', 'presswow-multilanguage' ), array( 'status' => 400 ) );
			}
		}
		try {
			switch ( $action ) {
				case 'add_language':
					$this->commands->add_language( (array) $request['language'] );
					break;
				case 'update_language':
					$this->commands->update_language( (string) $request['code'], (array) $request['language'] );
					break;
				case 'activate_language':
					$this->commands->activate_language( (string) $request['code'], (bool) $request['active'] );
					break;
				case 'set_default':
					$this->commands->set_default_language( (string) $request['code'] );
					break;
				case 'reorder_languages':
					$this->commands->reorder_languages( (array) $request['codes'] );
					break;
				case 'change_code':
					$this->commands->change_language_code( (string) $request['code'], (string) $request['target_code'] );
					break;
				case 'delete_language':
					$this->commands->delete_language( (string) $request['code'], (string) $request['replacement'] );
					break;
				case 'set_post_type_mode':
					$this->commands->transition_post_type( (string) $request['object_type'], $this->mode( (string) $request['mode'] ) );
					break;
				case 'set_taxonomy_mode':
					$this->commands->transition_taxonomy( (string) $request['object_type'], $this->mode( (string) $request['mode'] ) );
					break;
				default:
					return new WP_Error( 'pwmlang_invalid_assignment', __( 'The settings action is invalid.', 'presswow-multilanguage' ), array( 'status' => 400 ) );
			}
		} catch ( DomainException $error ) {
			return new WP_Error( 'pwmlang_invalid_assignment', $error->getMessage(), array( 'status' => 400 ) );
		} catch ( Throwable ) {
			return new WP_Error( 'pwmlang_job_failed', __( 'The settings change could not be persisted.', 'presswow-multilanguage' ), array( 'status' => 500 ) );
		}

		return $this->get_settings();
	}

	public function read_permission(): true|WP_Error {
		return current_user_can( 'manage_options' )
		? true
		: new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to view multilingual settings.', 'presswow-multilanguage' ), array( 'status' => is_user_logged_in() ? 403 : 401 ) );
	}

	public function mutation_permission(): true|WP_Error {
		return $this->read_permission();
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return $this->rest_schema->item_schema();
	}

	private function mode( string $value ): ?Content_Mode {
		return 'off' === $value ? null : Content_Mode::from( $value );
	}

	/**
	 * @param array<int,string> $linked Linked types.
	 * @param array<int,string> $integrated Integrated types.
	 * @return array<string,string>
	 */
	private function mode_map( array $linked, array $integrated ): array {
		$modes = array_fill_keys( $linked, Content_Mode::LINKED->value );
		foreach ( $integrated as $type ) {
			$modes[ $type ] = Content_Mode::INTEGRATED->value;
		}
		ksort( $modes );

		return $modes;
	}
}
