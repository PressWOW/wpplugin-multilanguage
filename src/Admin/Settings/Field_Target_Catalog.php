<?php
/**
 * Settings field target catalog.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;

/**
 * Discovers enabled field targets and their available definitions.
 */
final class Field_Target_Catalog {

	public function __construct(
		private Content_Mode_Registry $types,
		private Field_Registry $fields,
		private Attachment_Field_Registry $attachment_fields
	) {}

	/**
	 * @return array<int, array{
	 *     kind: 'attachment'|'post'|'term',
	 *     type: string,
	 *     label: string,
	 *     definitions: array<string, Field_Definition>
	 * }>
	 */
	public function enabled_targets(): array {
		$targets = array();
		foreach ( $this->types->linked_post_types() as $type ) {
			$object    = get_post_type_object( $type );
			$kind      = 'attachment' === $type ? 'attachment' : 'post';
			$targets[] = array(
				'kind'        => $kind,
				'type'        => $type,
				'label'       => null === $object ? $type : $object->labels->name,
				'definitions' => 'attachment' === $kind
					? $this->attachment_fields->available()
					: $this->fields->post_fields( $type ),
			);
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$object    = get_taxonomy( $taxonomy );
			$targets[] = array(
				'kind'        => 'term',
				'type'        => $taxonomy,
				'label'       => false === $object ? $taxonomy : $object->labels->name,
				'definitions' => $this->fields->term_fields( $taxonomy ),
			);
		}

		return $targets;
	}
}
