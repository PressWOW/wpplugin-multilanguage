<?php
/**
 * REST request language context.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Content\Content_Editor_Access;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class Context_Controller extends REST_Controller {

	protected $rest_base = 'context';

	public function __construct( private Scoped_Context $context, private Language_Catalog $languages, private Content_Editor_Access $editor_access ) {}

	public function register_routes(): void {
		$perm = fn(): true|WP_Error => $this->editor_access->allowed() ? true : $this->error( 'pwmlang_forbidden', __( 'You are not allowed to change language context.', 'presswow-multilanguage' ), 403 );
		$this->route( '', $this->endpoint( 'GET', 'get_context' ), $this->endpoint( 'POST', 'update_context', $perm, REST_Schemas::arg_set( 'context_language' ) ) );
	}

	public function get_context(): WP_REST_Response {
		$c = $this->context->current();
		return rest_ensure_response(
			array(
				'language'         => $c->code,
				'default_language' => $this->languages->default()->code ?? '',
				'all_languages'    => $c->all_languages,
				'source'           => $c->source,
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
				return $this->error( 'pwmlang_invalid_language', __( 'The requested language is unavailable.', 'presswow-multilanguage' ), 400 );
			}
			$this->context->replace( new Language_Context( $language, false, 'rest' ) );
		}
		return $this->get_context();
	}

	/** @return array<string, mixed> */
	public function get_item_schema(): array {
		return REST_Schemas::obj(
			array(
				'language'         => 'str?',
				'default_language' => 'str',
				'all_languages'    => 'bool',
				'source'           => 'str',
			),
			title: 'pwmlang-context'
		);
	}
}
