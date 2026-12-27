<?php
/** Pure-unit composition for field registries. */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Field_Registry;

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {}
}

function pwmlang_unit_field_registry(
	?callable $filter = null,
	?callable $post_id_mapper = null,
	?callable $term_id_mapper = null,
	bool $allow_object_registrations = false,
	?callable $term_assignment_mapper = null,
	?Term_Identity_Reader $term_identities = null,
	?callable $taxonomy_is_linked = null
): Field_Registry {
	global $wpdb;
	$database          = $wpdb instanceof wpdb ? $wpdb : new wpdb();
	$term_identities ??= new Term_Identity_Reader( $database );

	return new Field_Registry(
		$database,
		$term_identities,
		$filter,
		$post_id_mapper,
		$term_id_mapper,
		$allow_object_registrations,
		$term_assignment_mapper,
		$taxonomy_is_linked
	);
}
