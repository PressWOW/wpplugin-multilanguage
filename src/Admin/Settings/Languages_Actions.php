<?php
/**
 * Language settings form actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings_Validator;
use PressWOW\MultiLanguage\Settings\Settings_Commands;

final class Languages_Actions implements Tab_Action_Handler {

	public function __construct(
		private Settings_Commands $commands,
		private Settings_Validator $validator,
		private Language_Preset_Catalog $presets = new Language_Preset_Catalog()
	) {}

	public function process( string $action ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		if ( 'add_language' === $action ) {
			$raw_input = $_POST['language'] ?? array();
			$input     = is_array( $raw_input ) ? wp_unslash( $raw_input ) : array();
			$raw_key   = $input['preset'] ?? '';
			$preset    = $this->presets->find( is_scalar( $raw_key ) ? sanitize_key( (string) $raw_key ) : '' );
			if ( null !== $preset ) {
				foreach ( $preset as $key => $value ) {
					if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) || '' === trim( (string) $input[ $key ] ) ) {
						$input[ $key ] = $value;
					}
				}
			}
			$this->commands->add_language( $this->validator->language( $input ) );
			return;
		}
		if ( 'save_languages' === $action ) {
			$this->save_languages();
			return;
		}
		if ( str_starts_with( $action, 'delete_' ) ) {
			$code         = substr( $action, 7 );
			$replacements = isset( $_POST['replacement'] ) && is_array( $_POST['replacement'] ) ? wp_unslash( $_POST['replacement'] ) : array();
			$raw_replace  = $replacements[ $code ] ?? '';
			$replacement  = is_scalar( $raw_replace ) ? sanitize_key( (string) $raw_replace ) : '';
			$this->commands->delete_language( $code, $replacement );
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		throw new DomainException( esc_html__( 'The requested language action is invalid.', 'presswow-multilanguage' ) );
	}

	private function save_languages(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$raw_submitted = $_POST['languages'] ?? array();
		$submitted     = is_array( $raw_submitted ) ? wp_unslash( $raw_submitted ) : array();
		$records       = array();
		$changes       = array();
		foreach ( $submitted as $raw_code => $raw_input ) {
			if ( ! is_scalar( $raw_code ) || ! is_array( $raw_input ) ) {
				continue;
			}
			$code             = sanitize_key( (string) $raw_code );
			$raw_target       = $raw_input['code'] ?? $code;
			$target           = is_scalar( $raw_target ) ? sanitize_key( (string) $raw_target ) : $code;
			$records[ $code ] = array(
				'locale'      => is_scalar( $raw_input['locale'] ?? null ) ? sanitize_text_field( (string) $raw_input['locale'] ) : '',
				'name'        => is_scalar( $raw_input['name'] ?? null ) ? sanitize_text_field( (string) $raw_input['name'] ) : '',
				'native_name' => is_scalar( $raw_input['native_name'] ?? null ) ? sanitize_text_field( (string) $raw_input['native_name'] ) : '',
				'direction'   => 'rtl' === ( $raw_input['direction'] ?? '' ) ? 'rtl' : 'ltr',
				'flag'        => is_scalar( $raw_input['flag'] ?? null ) ? sanitize_key( (string) $raw_input['flag'] ) : '',
			);
			if ( $target !== $code ) {
				$changes[ $code ] = $target;
			}
		}
		$raw_order    = isset( $_POST['language_order'] ) && is_array( $_POST['language_order'] ) ? wp_unslash( $_POST['language_order'] ) : array();
		$raw_active   = isset( $_POST['active'] ) && is_array( $_POST['active'] ) ? wp_unslash( $_POST['active'] ) : array();
		$raw_default  = $_POST['default_language'] ?? '';
		$raw_snapshot = $_POST['language_settings_snapshot'] ?? '';
		$order        = array_values(
			array_map(
				static fn( mixed $item ): string => sanitize_key( (string) $item ),
				array_filter( $raw_order, 'is_scalar' )
			)
		);
		$active       = array_values(
			array_map(
				static fn( mixed $item ): string => sanitize_key( (string) $item ),
				array_filter( $raw_active, 'is_scalar' )
			)
		);
		$default_code = is_scalar( $raw_default ) ? sanitize_key( wp_unslash( (string) $raw_default ) ) : '';
		$snapshot     = is_scalar( $raw_snapshot ) ? sanitize_text_field( wp_unslash( (string) $raw_snapshot ) ) : '';
		$this->commands->apply_language_settings( $records, $order, $active, $default_code, $changes, $snapshot );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
