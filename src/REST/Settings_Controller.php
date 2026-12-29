<?php
/**
 * REST multilingual settings mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use DomainException;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Settings_Controller extends REST_Controller {

	protected $rest_base = 'settings';

	private const REQUIRED = array(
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

	public function __construct( private Language_Catalog $languages, private Content_Mode_Registry $modes, private Settings_Commands $commands ) {}

	public function register_routes(): void {
		$perm = fn(): true|WP_Error => $this->manage_options_permission( __( 'You are not allowed to view multilingual settings.', 'presswow-multilanguage' ) );
		$this->route( '', $this->endpoint( 'GET', 'get_settings', $perm ), $this->endpoint( 'POST', 'update_settings', $perm, REST_Schemas::settings_mutation_args() ) );
	}

	public function get_settings(): WP_REST_Response {
		$pt  = array_fill_keys( $this->modes->linked_post_types(), Content_Mode::LINKED->value ) + array_fill_keys( $this->modes->integrated_post_types(), Content_Mode::INTEGRATED->value );
		$tax = array_fill_keys( $this->modes->linked_taxonomies(), Content_Mode::LINKED->value ) + array_fill_keys( $this->modes->integrated_taxonomies(), Content_Mode::INTEGRATED->value );
		ksort( $pt );
		ksort( $tax );
		return rest_ensure_response(
			array(
				'languages'        => array_map( static fn( $l ): array => $l->to_array(), array_values( $this->languages->all( false ) ) ),
				'default_language' => $this->languages->default()->code ?? '',
				'post_type_modes'  => $pt,
				'taxonomy_modes'   => $tax,
			)
		);
	}

	public function update_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$action   = (string) $request['action'];
		$required = self::REQUIRED[ $action ] ?? null;
		if ( null === $required || ! array_all( $required, static fn( string $p ): bool => $request->has_param( $p ) ) ) {
			return $this->error( 'pwmlang_invalid_assignment', null === $required ? __( 'The settings action is invalid.', 'presswow-multilanguage' ) : __( 'The settings action is missing required data.', 'presswow-multilanguage' ), 400 );
		}
		try {
			$mode = static fn(): ?Content_Mode => 'off' === (string) $request['mode'] ? null : Content_Mode::from( (string) $request['mode'] );
			match ( $action ) {
				'add_language'       => $this->commands->add_language( (array) $request['language'] ),
				'update_language'    => $this->commands->update_language( (string) $request['code'], (array) $request['language'] ),
				'activate_language'  => $this->commands->activate_language( (string) $request['code'], (bool) $request['active'] ),
				'set_default'        => $this->commands->set_default_language( (string) $request['code'] ),
				'reorder_languages'  => $this->commands->reorder_languages( (array) $request['codes'] ),
				'change_code'        => $this->commands->change_language_code( (string) $request['code'], (string) $request['target_code'] ),
				'delete_language'    => $this->commands->delete_language( (string) $request['code'], (string) $request['replacement'] ),
				'set_post_type_mode' => $this->commands->transition_post_type( (string) $request['object_type'], $mode() ),
				'set_taxonomy_mode'  => $this->commands->transition_taxonomy( (string) $request['object_type'], $mode() ),
			};
		} catch ( DomainException $error ) {
			return $this->error( 'pwmlang_invalid_assignment', $error->getMessage(), 400 );
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_job_failed', __( 'The settings change could not be persisted.', 'presswow-multilanguage' ), 500 );
		}
		return $this->get_settings();
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::settings_item();
	}
}
