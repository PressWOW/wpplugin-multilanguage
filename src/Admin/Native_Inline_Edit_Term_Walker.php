<?php
/**
 * Canonical language markers for native taxonomy checklist items.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use Walker_Category_Checklist;

final class Native_Inline_Edit_Term_Walker extends Walker_Category_Checklist {

	public function __construct( private Language_Availability $availability ) {}

	/** {@inheritDoc} */
	public function start_el( &$output, $data_object, $depth = 0, $args = array(), $current_object_id = 0 ): void {
		$item = '';
		parent::start_el( $item, $data_object, $depth, $args, $current_object_id );
		$language = List_Table_Support::canonical_language( $this->availability, (string) ( get_object_vars( $data_object )['language'] ?? '' ) );
		$output  .= preg_replace( '/<li\b/', '<li data-pwmlang-language="' . esc_attr( $language ) . '"', $item, 1 ) ?? $item;
	}
}
