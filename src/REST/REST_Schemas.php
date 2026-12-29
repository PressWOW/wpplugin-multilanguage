<?php
/**
 * Shared REST argument definitions and response schemas.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

/** Centralizes argument validation and frozen JSON Schemas for pwmlang/v1 routes. */
final class REST_Schemas {

	public const CODE_PATTERN = '^[a-z]{2}$';
	public const SLUG_PATTERN = '^[a-z][a-z0-9_-]{0,31}$';
	private const DRAFT       = 'http://json-schema.org/draft-04/schema#';
	private const LANG_KEYS   = array( 'code', 'locale', 'name', 'native_name', 'direction', 'position', 'active', 'flag' );

	/**
	 * @param array<string, mixed> $items Key-value pairs to filter.
	 * @return array<string, mixed>
	 */
	private static function compact_options( array $items ): array {
		return array_filter( $items, static fn( mixed $v ): bool => null !== $v );
	}

	/**
	 * @param string|array<string, mixed> $spec Shorthand type or raw schema.
	 * @return array<string, mixed>
	 */
	public static function type( string|array $spec ): array {
		return is_array( $spec ) ? $spec : match ( $spec ) {
			'str'      => array( 'type' => 'string' ),
			'bool'     => array( 'type' => 'boolean' ),
			'str?'     => array( 'type' => array( 'string', 'null' ) ),
			'code'     => self::str( pattern: self::CODE_PATTERN ),
			'opt_code' => self::str( pattern: '^(?:[a-z]{2})?$' ),
			'slug'     => self::str( pattern: self::SLUG_PATTERN ),
			'uri'      => self::str( format: 'uri' ),
			'uri?'     => self::str( format: 'uri', type: array( 'string', 'null' ) ),
			'dir'      => self::str( values: array( 'ltr', 'rtl' ) ),
			'kind'     => self::str( values: array( 'post', 'term' ) ),
			'int0'     => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'int1'     => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			default    => throw new \InvalidArgumentException( 'Unknown schema type shorthand.' ),
		};
	}

	/**
	 * @param array<int, string>|null   $values Allowed string values.
	 * @param string|array<int, string> $type   JSON Schema type.
	 * @return array<string, mixed>
	 */
	public static function str( ?string $pattern = null, ?array $values = null, ?int $min = null, ?int $max = null, ?string $format = null, string|array $type = 'string', ?string $description = null ): array {
		return self::compact_options(
			array(
				'type'        => $type,
				'pattern'     => $pattern,
				'enum'        => $values,
				'minLength'   => $min,
				'maxLength'   => $max,
				'format'      => $format,
				'description' => $description,
			)
		);
	}

	/**
	 * @param string|array<string, mixed> $schema Base schema shorthand or array.
	 * @return array<string, mixed>
	 */
	private static function arg( string|array $schema, string|callable $sanitize, string|callable $validate = 'rest_validate_request_arg', ?bool $required = null, mixed $fallback = null ): array {
		return self::type( $schema ) + self::compact_options(
			array(
				'sanitize_callback' => $sanitize,
				'validate_callback' => $validate,
				'required'          => $required,
				'default'           => $fallback,
			)
		);
	}

	/**
	 * @param array<string, string|array<string, mixed>> $properties Object properties.
	 * @param array<int, string>|null                    $required   Required keys.
	 * @return array<string, mixed>
	 */
	public static function obj( array $properties, ?array $required = null, bool $with_required = true, ?string $title = null ): array {
		return self::compact_options(
			array(
				'$schema'              => null !== $title ? self::DRAFT : null,
				'title'                => $title,
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array_map( array( self::class, 'type' ), $properties ),
				'required'             => $with_required ? ( $required ?? array_keys( $properties ) ) : null,
			)
		);
	}

	/**
	 * @param string|array<string, mixed> $items Array item schema.
	 * @return array<string, mixed>
	 */
	public static function arr( string|array $items, ?int $max = null, bool $unique = false, ?string $description = null ): array {
		return self::compact_options(
			array(
				'type'        => 'array',
				'items'       => self::type( $items ),
				'maxItems'    => $max,
				'uniqueItems' => $unique ? true : null,
				'description' => $description,
			)
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function arg_set( string ...$names ): array {
		$args = array();
		foreach ( $names as $name ) {
			list( $key, $def ) = match ( $name ) {
				'id'                            => array( 'id', self::arg( 'int1', 'absint' ) ),
				'kind'                          => array( 'kind', self::arg( 'kind', 'sanitize_key' ) ),
				'language'                      => array( 'language', self::arg( 'code', 'sanitize_key', static fn( mixed $v ): bool => is_string( $v ) && 1 === preg_match( '/^[a-z]{2}$/D', $v ), true ) ),
				'taxonomy', 'taxonomy_required' => array( 'taxonomy', self::arg( 'slug', 'sanitize_key', static fn( mixed $v ): bool => is_string( $v ) && taxonomy_exists( $v ), 'taxonomy_required' === $name ) ),
				'post_context', 'term_context'  => array( 'context', self::arg( self::str( values: array( 'view', 'edit' ) ), 'sanitize_key', static fn( mixed $v ): bool => 'view' === $v || ( 'post_context' === $name && 'edit' === $v ), fallback: 'view' ) ),
				'search'                        => array( 'search', self::arg( self::str( min: 1, max: 100 ), 'sanitize_text_field', required: true ) ),
				'target_id'                     => array( 'target_id', self::arg( 'int1', 'absint', required: true ) ),
				'confirmation_token'            => array( 'confirmation_token', self::arg( self::str( pattern: '^[a-f0-9]{64}$|^$' ), 'sanitize_text_field', fallback: '' ) ),
				'confirmed', 'active'           => array( $name, self::arg( 'bool', 'rest_sanitize_boolean', fallback: 'active' === $name ) ),
				'context_language'              => array( 'language', self::arg( self::str( pattern: '^(?:[a-z]{2}|all)$' ), 'sanitize_key', required: true ) ),
				'field_kind'                    => array( 'kind', self::arg( self::str( values: array( 'post', 'term', 'attachment', 'option' ) ), 'sanitize_key', required: true ) ),
				'field_type'                    => array( 'type', self::arg( 'slug', 'sanitize_key', required: false ) ),
				'job_id'                        => array( 'id', self::arg( self::str( pattern: '^[A-Za-z0-9_-]{1,128}$' ), 'sanitize_text_field' ) ),
				default                         => throw new \InvalidArgumentException( 'Unknown REST argument name.' ),
			};
			$args[ $key ] = $def;
		}
		return $args;
	}

	/** @return array<string, array<string, mixed>> */
	public static function settings_mutation_args(): array {
		$code = self::arg( 'code', 'sanitize_key' );
		$lang = self::obj(
			array(
				'code'        => 'code',
				'locale'      => self::str( max: 32 ),
				'name'        => self::str( max: 100 ),
				'native_name' => self::str( max: 100 ),
				'direction'   => 'dir',
				'position'    => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 31,
				),
				'active'      => 'bool',
				'flag'        => 'opt_code',
			),
			with_required: false
		);
		return array(
			'action'      => self::arg(
				self::str(
					values: array( 'add_language', 'update_language', 'activate_language', 'set_default', 'reorder_languages', 'change_code', 'delete_language', 'set_post_type_mode', 'set_taxonomy_mode' )
				),
				'sanitize_key',
				required: true
			),
			'code'        => $code,
			'target_code' => $code,
			'replacement' => $code,
			'active'      => self::arg( 'bool', 'rest_sanitize_boolean' ),
			'object_type' => self::arg( 'slug', 'sanitize_key' ),
			'mode'        => self::arg( self::str( values: array( 'off', 'linked', 'integrated' ) ), 'sanitize_key' ),
			'codes'       => self::arg(
				self::arr( 'code', 32, true ),
				static fn( mixed $v ): array => array_map( 'sanitize_key', is_array( $v ) ? array_slice( $v, 0, 32 ) : array() )
			),
			'language'    => self::arg( $lang, array( self::class, 'sanitize_language' ) ),
		);
	}

	/** @return array<string, mixed> */
	public static function sanitize_language( mixed $value ): array {
		if ( ! is_array( $value ) || 8 < count( $value ) ) {
			return array();
		}
		$sanitized = array();
		foreach ( self::LANG_KEYS as $key ) {
			if ( array_key_exists( $key, $value ) && is_scalar( $value[ $key ] ) ) {
				$sanitized[ $key ] = match ( $key ) {
					'position'                  => absint( $value[ $key ] ),
					'active'                    => rest_sanitize_boolean( $value[ $key ] ),
					'code', 'flag', 'direction' => sanitize_key( (string) $value[ $key ] ),
					default                     => sanitize_text_field( (string) $value[ $key ] ),
				};
			}
		}
		return $sanitized;
	}

	/** @return array<string, mixed> */
	public static function settings_item(): array {
		return self::schema( 'settings' );
	}

	/** @return array<string, mixed> */
	public static function schema( string $name ): array {
		$lang  = array(
			'code'        => 'code',
			'locale'      => self::str( min: 2, max: 32 ),
			'name'        => 'str',
			'native_name' => 'str',
			'direction'   => 'dir',
			'position'    => 'int0',
			'active'      => 'bool',
			'flag'        => 'str',
		);
		$entry = array(
			'language' => 'code',
			'id'       => 'int1',
			'url'      => 'uri',
			'editable' => 'bool',
			'edit_url' => 'uri?',
		);
		$modes = array(
			'type'                 => 'object',
			'additionalProperties' => self::str( values: array( 'linked', 'integrated' ) ),
		);
		return match ( $name ) {
			'language'          => self::obj(
				array_merge(
					$lang,
					array(
						'writable' => 'bool',
						'flag_url' => 'uri',
						'home_url' => 'uri',
						'default'  => 'bool',
					)
				),
				title: 'pwmlang-language'
			),
			'settings'          => self::obj(
				array(
					'languages'        => self::arr( self::obj( $lang ) ),
					'default_language' => 'str',
					'post_type_modes'  => $modes,
					'taxonomy_modes'   => $modes,
				),
				title: 'pwmlang-settings'
			),
			'creation'          => self::obj( array( 'id' => 'int1' ), title: 'pwmlang-created-translation' ),
			'mutation'          => self::obj(
				array(
					'translations' => array(
						'type'                 => 'object',
						'additionalProperties' => self::type( 'int1' ),
					),
				),
				title: 'pwmlang-group-mutation'
			),
			'language_mutation' => self::obj( array( 'language' => 'code' ), title: 'pwmlang-language-mutation' ),
			'candidates'        => array(
				'$schema'              => self::DRAFT,
				'title'                => 'pwmlang-post-link-candidates',
				'type'                 => 'array',
				'additionalProperties' => false,
				'required'             => array(),
				'items'                => self::obj(
					array(
						'id'             => 'int1',
						'title'          => 'str',
						'language'       => 'opt_code',
						'language_name'  => 'str',
						'flag_url'       => 'str',
						'in_other_group' => 'bool',
					)
				),
			),
			'lookup'            => self::obj(
				array(
					'kind'         => 'kind',
					'id'           => 'int1',
					'language'     => 'code',
					'grouped'      => self::str(
						type: array( 'boolean', 'null' ),
						description: __( 'Whether the editable post has stored translation-group membership; null outside post edit context.', 'presswow-multilanguage' )
					),
					'members'      => self::arr(
						self::obj(
							array_merge(
								array(
									'language' => 'code',
									'state'    => self::str( values: array( 'active_editable', 'active_viewable', 'occupied_hidden', 'trashed', 'stale_missing_object' ) ),
								),
								$entry
							),
							array( 'language', 'state' )
						),
						description: __( 'Derived translation-member lifecycle states in post edit context.', 'presswow-multilanguage' )
					),
					'translations' => self::arr( self::obj( $entry ) ),
				),
				title: 'pwmlang-translations'
			),
			default             => throw new \InvalidArgumentException( 'Unknown REST schema name.' ),
		};
	}
}
