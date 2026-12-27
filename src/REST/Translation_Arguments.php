<?php
/**
 * Shared REST arguments for translation routes.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

/**
 * Defines the small, stable request-argument contract shared by translation controllers.
 */
final class Translation_Arguments {

	/** @return array<string, array<string, mixed>> */
	public static function id(): array {
		return array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function kind(): array {
		return array(
			'kind' => array(
				'type'              => 'string',
				'enum'              => array( 'post', 'term' ),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function language(): array {
		return array(
			'language' => array(
				'required'          => true,
				'type'              => 'string',
				'pattern'           => '^[a-z]{2}$',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => static fn( mixed $value ): bool => is_string( $value )
					&& 1 === preg_match( '/^[a-z]{2}$/D', $value ),
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function taxonomy( bool $required = false ): array {
		return array(
			'taxonomy' => array(
				'required'          => $required,
				'type'              => 'string',
				'pattern'           => '^[a-z][a-z0-9_-]{0,31}$',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && taxonomy_exists( $value ),
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function lookup_context( bool $allow_edit ): array {
		return array(
			'context' => array(
				'type'              => 'string',
				'enum'              => array( 'view', 'edit' ),
				'default'           => 'view',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => static function ( mixed $value ) use ( $allow_edit ): bool {
					return 'view' === $value || ( $allow_edit && 'edit' === $value );
				},
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function search(): array {
		return array(
			'search' => array(
				'required'          => true,
				'type'              => 'string',
				'minLength'         => 1,
				'maxLength'         => 100,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function link(): array {
		return array(
			'target_id' => array(
				'required'          => true,
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'confirmed' => array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/** @return array<string, array<string, mixed>> */
	public static function post_link(): array {
		return array(
			'target_id'          => array(
				'required'          => true,
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'confirmation_token' => array(
				'type'              => 'string',
				'default'           => '',
				'pattern'           => '^[a-f0-9]{64}$|^$',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}
