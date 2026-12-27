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
use WP_Term;

/** Keeps core checklist markup and adds one language attribute per term. */
final class Native_Inline_Edit_Term_Walker extends Walker_Category_Checklist {

	public function __construct( private Language_Availability $availability ) {}

	/**
	 * @param string              $output            Checklist output, by reference.
	 * @param WP_Term             $data_object       Current term.
	 * @param int                 $depth             Hierarchy depth.
	 * @param array<string,mixed> $args              Checklist arguments.
	 * @param int                 $current_object_id Current object ID.
	 */
	public function start_el( &$output, $data_object, $depth = 0, $args = array(), $current_object_id = 0 ): void {
		$offset = strlen( $output );
		parent::start_el( $output, $data_object, $depth, $args, $current_object_id );
		$language = $this->canonical_language( (string) ( get_object_vars( $data_object )['language'] ?? '' ) );
		$segment  = substr( $output, $offset );
		$marked   = preg_replace( '/<li\b/', '<li data-pwmlang-language="' . esc_attr( $language ) . '"', $segment, 1 );
		if ( is_string( $marked ) ) {
			$output = substr( $output, 0, $offset ) . $marked;
		}
	}

	private function canonical_language( string $language ): string {
		if ( ! $this->availability->is_registered_storage_readable( $language ) ) {
			return '';
		}

		return $this->availability->canonical_code( $language );
	}
}
