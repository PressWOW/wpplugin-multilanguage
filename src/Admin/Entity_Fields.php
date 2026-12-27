<?php
/**
 * WordPress 7.2 Entity Fields registration for DataViews language columns.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types = 1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

/**
 * Registers DataViews `language` entity fields for REST-exposed linked post types.
 */
final class Entity_Fields implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $catalog
	) {}

	public function register_hooks(): void {
		add_action( 'wp_entity_fields_api_init', array( $this, 'register_fields' ) );
	}

	public function register_fields(): void {
		$elements = array();
		foreach ( $this->catalog->all( true ) as $language ) {
			$elements[] = array(
				'value' => $language->code,
				'label' => $language->name,
			);
		}

		if ( array() === $elements ) {
			return;
		}

		$rest_post_types = array_flip( get_post_types( array( 'show_in_rest' => true ), 'names' ) );
		foreach ( $this->types->linked_post_types() as $post_type ) {
			if ( ! isset( $rest_post_types[ $post_type ] ) ) {
				continue;
			}

			wp_register_entity_fields(
				'presswow-multilanguage',
				'postType',
				$post_type,
				array(
					array(
						'id'            => 'language',
						'type'          => 'text',
						'label'         => __( 'Language', 'presswow-multilanguage' ),
						'enableSorting' => false,
						'elements'      => $elements,
					),
				)
			);
		}
	}
}
