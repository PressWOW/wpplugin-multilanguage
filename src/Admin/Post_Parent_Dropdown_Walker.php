<?php
/**
 * Language metadata for native page-parent dropdown options.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use WP_Post;

/** Adds the authoritative page language to each native dropdown option. */
final class Post_Parent_Dropdown_Walker extends \Walker_PageDropdown {

	/**
	 * @param string               $output            Dropdown output.
	 * @param WP_Post              $data_object       Candidate parent.
	 * @param int                  $depth             Hierarchy depth.
	 * @param array<string, mixed> $args              Dropdown arguments.
	 * @param int                  $current_object_id Current object ID.
	 */
	public function start_el( &$output, $data_object, $depth = 0, $args = array(), $current_object_id = 0 ): void {
		$option = '';
		parent::start_el( $option, $data_object, $depth, $args, $current_object_id );
		$values   = get_object_vars( $data_object );
		$language = sanitize_key( (string) ( $values['language'] ?? '' ) );
		$option   = preg_replace(
			'/^\t<option /',
			"\t<option data-pwmlang-language=\"" . esc_attr( $language ) . '" ',
			$option,
			1
		) ?? $option;
		$output  .= $option;
	}
}
