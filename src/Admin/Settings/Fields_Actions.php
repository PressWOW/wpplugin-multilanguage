<?php
/**
 * Field synchronization settings form actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings_Validator;
use PressWOW\MultiLanguage\Settings\Settings_Commands;

final class Fields_Actions implements Tab_Action_Handler {

	public function __construct(
		private Settings_Commands $commands,
		private Field_Target_Catalog $field_targets,
		private Settings_Validator $validator
	) {}

	public function process( string $action ): void {
		if ( 'save_fields' !== $action ) {
			throw new DomainException( esc_html__( 'The requested field action is invalid.', 'presswow-multilanguage' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$updates   = array();
		$raw       = $_POST['fields'] ?? array();
		$submitted = is_array( $raw ) ? wp_unslash( $raw ) : array();
		foreach ( $this->field_targets->enabled_targets() as $target ) {
			$available = array();
			foreach ( $target['definitions'] as $key => $definition ) {
				$available[ $key ] = array(
					'copy' => $definition->copy_allowed(),
					'link' => $definition->link_allowed(),
				);
			}
			$input = (array) ( $submitted[ $target['kind'] ][ $target['type'] ] ?? array() );
			$updates[ $target['kind'] ][ $target['type'] ] = $this->validator->field_selections( $input, $available );
		}
		$this->commands->update_field_selections( $updates );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
