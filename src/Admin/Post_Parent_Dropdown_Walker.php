<?php
/**
 * Language metadata for native page-parent dropdown options.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use Walker_PageDropdown;

final class Post_Parent_Dropdown_Walker extends Walker_PageDropdown {

	/** {@inheritDoc} */
	public function start_el( &$output, $data_object, $depth = 0, $args = array(), $current_object_id = 0 ): void {
		$option = '';
		parent::start_el( $option, $data_object, $depth, $args, $current_object_id );
		$language = sanitize_key( (string) ( get_object_vars( $data_object )['language'] ?? '' ) );
		$output  .= preg_replace( '/^\t<option /', "\t<option data-pwmlang-language=\"" . esc_attr( $language ) . '" ', $option, 1 ) ?? $option;
	}
}
