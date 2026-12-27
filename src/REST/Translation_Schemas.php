<?php
/**
 * Shared response schemas for translation REST routes.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

/**
 * Defines the frozen response shapes shared by focused translation controllers.
 */
final class Translation_Schemas {

	/** @return array<string, mixed> */
	public static function lookup(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-translations',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'kind', 'id', 'language', 'grouped', 'members', 'translations' ),
			'properties'           => array(
				'kind'         => array(
					'type' => 'string',
					'enum' => array( 'post', 'term' ),
				),
				'id'           => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'language'     => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'grouped'      => array(
					'type'        => array( 'boolean', 'null' ),
					'description' => __( 'Whether the editable post has stored translation-group membership; null outside post edit context.', 'presswow-multilanguage' ),
				),
				'members'      => array(
					'type'        => 'array',
					'description' => __( 'Derived translation-member lifecycle states in post edit context.', 'presswow-multilanguage' ),
					'items'       => self::member_entry(),
				),
				'translations' => array(
					'type'  => 'array',
					'items' => self::translation_entry(),
				),
			),
		);
	}

	/** @return array<string, mixed> */
	public static function creation(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-created-translation',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
	}

	/** @return array<string, mixed> */
	public static function candidates(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-post-link-candidates',
			'type'                 => 'array',
			'additionalProperties' => false,
			'required'             => array(),
			'items'                => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'id', 'title', 'language', 'language_name', 'flag_url', 'in_other_group' ),
				'properties'           => array(
					'id'             => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'title'          => array( 'type' => 'string' ),
					'language'       => array(
						'type'    => 'string',
						'pattern' => '^(?:[a-z]{2})?$',
					),
					'language_name'  => array( 'type' => 'string' ),
					'flag_url'       => array( 'type' => 'string' ),
					'in_other_group' => array( 'type' => 'boolean' ),
				),
			),
		);
	}

	/** @return array<string, mixed> */
	public static function mutation(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-group-mutation',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'translations' ),
			'properties'           => array(
				'translations' => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			),
		);
	}

	/** @return array<string, mixed> */
	public static function language_mutation(): array {
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-language-mutation',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'language' ),
			'properties'           => array(
				'language' => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private static function translation_entry(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'language', 'id', 'url', 'editable', 'edit_url' ),
			'properties'           => array(
				'language' => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'id'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'url'      => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'editable' => array( 'type' => 'boolean' ),
				'edit_url' => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'uri',
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private static function member_entry(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'language', 'state' ),
			'properties'           => array(
				'language' => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'state'    => array(
					'type' => 'string',
					'enum' => array( 'active_editable', 'active_viewable', 'occupied_hidden', 'trashed', 'stale_missing_object' ),
				),
				'id'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'url'      => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'editable' => array( 'type' => 'boolean' ),
				'edit_url' => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'uri',
				),
			),
		);
	}
}
