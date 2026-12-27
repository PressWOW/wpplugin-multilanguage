<?php
/**
 * Multilingual settings REST schemas.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

/** Owns request argument and response schema declarations without transport behavior. */
final class Settings_REST_Schema {

	/** @return array<string, array<string, mixed>> */
	public function mutation_args(): array {
		$identifier = array(
			'type'              => 'string',
			'pattern'           => '^[a-z][a-z0-9_-]{0,31}$',
			'sanitize_callback' => 'sanitize_key',
			'validate_callback' => 'rest_validate_request_arg',
		);

		return array(
			'action'      => array(
				'required'          => true,
				'type'              => 'string',
				'enum'              => array( 'add_language', 'update_language', 'activate_language', 'set_default', 'reorder_languages', 'change_code', 'delete_language', 'set_post_type_mode', 'set_taxonomy_mode' ),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'code'        => $this->language_code(),
			'target_code' => $this->language_code(),
			'replacement' => $this->language_code(),
			'active'      => array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'object_type' => $identifier,
			'mode'        => array(
				'type'              => 'string',
				'enum'              => array( 'off', 'linked', 'integrated' ),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'codes'       => array(
				'type'              => 'array',
				'maxItems'          => 32,
				'uniqueItems'       => true,
				'items'             => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'sanitize_callback' => static fn( mixed $value ): array => array_map( 'sanitize_key', is_array( $value ) ? array_slice( $value, 0, 32 ) : array() ),
				'validate_callback' => 'rest_validate_request_arg',
			),
			'language'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'code'        => array(
						'type'    => 'string',
						'pattern' => '^[a-z]{2}$',
					),
					'locale'      => array(
						'type'      => 'string',
						'maxLength' => 32,
					),
					'name'        => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'native_name' => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'direction'   => array(
						'type' => 'string',
						'enum' => array( 'ltr', 'rtl' ),
					),
					'position'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 31,
					),
					'active'      => array( 'type' => 'boolean' ),
					'flag'        => array(
						'type'    => 'string',
						'pattern' => '^[a-z]{2}$',
					),
				),
				'sanitize_callback'    => array( $this, 'sanitize_language' ),
				'validate_callback'    => 'rest_validate_request_arg',
			),
		);
	}

	/** @return array<string, mixed> */
	public function item_schema(): array {
		$language = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' ),
			'properties'           => array(
				'code'        => array(
					'type'    => 'string',
					'pattern' => '^[a-z]{2}$',
				),
				'locale'      => array(
					'type'      => 'string',
					'minLength' => 2,
					'maxLength' => 32,
				),
				'name'        => array( 'type' => 'string' ),
				'native_name' => array( 'type' => 'string' ),
				'direction'   => array(
					'type' => 'string',
					'enum' => array( 'ltr', 'rtl' ),
				),
				'position'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'active'      => array( 'type' => 'boolean' ),
				'flag'        => array( 'type' => 'string' ),
			),
		);

		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'pwmlang-settings',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'languages', 'default_language', 'post_type_modes', 'taxonomy_modes' ),
			'properties'           => array(
				'languages'        => array(
					'type'  => 'array',
					'items' => $language,
				),
				'default_language' => array( 'type' => 'string' ),
				'post_type_modes'  => $this->mode_map_schema(),
				'taxonomy_modes'   => $this->mode_map_schema(),
			),
		);
	}

	/** @return array<string, mixed> */
	public function sanitize_language( mixed $value ): array {
		if ( ! is_array( $value ) || 8 < count( $value ) ) {
			return array();
		}
		$sanitized = array();
		foreach ( array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' ) as $key ) {
			if ( ! array_key_exists( $key, $value ) || ! is_scalar( $value[ $key ] ) ) {
				continue;
			}
			$sanitized[ $key ] = match ( $key ) {
				'position' => absint( $value[ $key ] ),
				'active'   => rest_sanitize_boolean( $value[ $key ] ),
				'code', 'flag', 'direction' => sanitize_key( (string) $value[ $key ] ),
				default => sanitize_text_field( (string) $value[ $key ] ),
			};
		}

		return $sanitized;
	}

	/** @return array<string, mixed> */
	private function language_code(): array {
		return array(
			'type'              => 'string',
			'pattern'           => '^[a-z]{2}$',
			'sanitize_callback' => 'sanitize_key',
			'validate_callback' => 'rest_validate_request_arg',
		);
	}

	/** @return array<string, mixed> */
	private function mode_map_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type' => 'string',
				'enum' => array( 'linked', 'integrated' ),
			),
		);
	}
}
