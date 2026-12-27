<?php
/**
 * Capability policy for language-wide editing contexts.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use WP_Post_Type;
use WP_Taxonomy;

/**
 * Accepts users who can edit at least one enabled multilingual content type.
 */
final class Content_Editor_Access {

	public function __construct( private \PressWOW\MultiLanguage\Modes\Content_Mode_Registry $types ) {}

	public function allowed(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		foreach ( $this->types->linked_post_types() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( $object instanceof WP_Post_Type && current_user_can( $object->cap->edit_posts ) ) {
				return true;
			}
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( $object instanceof WP_Taxonomy && current_user_can( $object->cap->edit_terms ) ) {
				return true;
			}
		}

		return false;
	}
}
