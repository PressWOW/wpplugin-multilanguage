<?php
/**
 * WordPress 7.2 Abilities API registration for PressWOW Multi-Language.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types = 1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use WP_Error;
use WP_Post;

/**
 * Registers PressWOW Multi-Language abilities via the WordPress 7.2 Abilities API.
 */
final class Abilities_Registrar implements Hookable {

	public const CATEGORY = 'presswow-multilanguage';

	public function __construct(
		private Language_Availability $availability
	) {}

	public function register_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_categories(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'PressWOW Multi-Language', 'presswow-multilanguage' ),
				'description' => __( 'Abilities for reading configured site languages, post language assignments, and translation links.', 'presswow-multilanguage' ),
			)
		);
	}

	public function register_abilities(): void {
		wp_register_ability(
			'presswow-multilanguage/get-languages',
			array(
				'label'                 => __( 'Get Languages', 'presswow-multilanguage' ),
				'description'           => __( 'Returns configured languages, write availability, and the default language code.', 'presswow-multilanguage' ),
				'category'              => self::CATEGORY,
				'input_schema'          => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'active_only' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'Restrict results to active public languages unless true is false for administrators.', 'presswow-multilanguage' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'default_language' => array( 'type' => 'string' ),
						'languages'        => array( 'type' => 'array' ),
					),
				),
				'execute_callback'      => array( $this, 'execute_get_languages' ),
				'permission_callback'   => array( $this, 'can_read_languages' ),
				'required_capabilities' => array( 'edit_posts' ),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'presswow-multilanguage/get-post-language',
			array(
				'label'                 => __( 'Get Post Language', 'presswow-multilanguage' ),
				'description'           => __( 'Returns the assigned language code and multilingual mode for a post.', 'presswow-multilanguage' ),
				'category'              => self::CATEGORY,
				'input_schema'          => array(
					'type'                 => 'object',
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Target post ID.', 'presswow-multilanguage' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'post_id'   => array( 'type' => 'integer' ),
						'post_type' => array( 'type' => 'string' ),
						'mode'      => array( 'type' => 'string' ),
						'language'  => array( 'type' => 'string' ),
					),
				),
				'execute_callback'      => array( $this, 'execute_get_post_language' ),
				'permission_callback'   => array( $this, 'can_read_post' ),
				'required_capabilities' => array( 'edit_posts' ),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'presswow-multilanguage/get-translations',
			array(
				'label'                 => __( 'Get Translations', 'presswow-multilanguage' ),
				'description'           => __( 'Returns readable linked post translations indexed by language code for a post.', 'presswow-multilanguage' ),
				'category'              => self::CATEGORY,
				'input_schema'          => array(
					'type'                 => 'object',
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Target post ID.', 'presswow-multilanguage' ),
						),
					),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'post_id'      => array( 'type' => 'integer' ),
						'language'     => array( 'type' => 'string' ),
						'translations' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
						),
					),
				),
				'execute_callback'      => array( $this, 'execute_get_translations' ),
				'permission_callback'   => array( $this, 'can_read_post' ),
				'required_capabilities' => array( 'edit_posts' ),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);
	}

	public function can_read_languages( mixed $input = null ): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}

		if ( is_array( $input ) && array_key_exists( 'active_only', $input ) && false === (bool) $input['active_only'] ) {
			return current_user_can( 'manage_options' );
		}

		return true;
	}

	public function can_read_post( mixed $input = null ): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}

		if ( ! is_array( $input ) || ! isset( $input['post_id'] ) ) {
			return true;
		}

		$post = get_post( absint( $input['post_id'] ) );
		if ( ! $post instanceof WP_Post ) {
			return true;
		}

		return current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * @param mixed $input Validated ability input.
	 * @return array<string, mixed>
	 */
	public function execute_get_languages( mixed $input = array() ): array {
		$input       = is_array( $input ) ? $input : array();
		$active_only = (bool) ( $input['active_only'] ?? true ) || ! current_user_can( 'manage_options' );
		$languages   = array_map(
			fn( array $language ): array => $language + array(
				'writable' => $this->availability->accepts_content_writes( (string) $language['code'] ),
			),
			array_values( pwmlang_get_languages( $active_only ) )
		);

		return array(
			'default_language' => pwmlang_get_default_language(),
			'languages'        => $languages,
		);
	}

	/**
	 * @param array<string, mixed> $input Validated ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_get_post_language( array $input ): array|WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = 0 < $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error(
				'pwmlang_post_not_found',
				__( 'The requested post was not found.', 'presswow-multilanguage' ),
				array( 'status' => 404 )
			);
		}

		return array(
			'post_id'   => $post->ID,
			'post_type' => $post->post_type,
			'mode'      => pwmlang_get_post_type_mode( $post->post_type ),
			'language'  => pwmlang_get_post_language( $post->ID ),
		);
	}

	/**
	 * @param array<string, mixed> $input Validated ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_get_translations( array $input ): array|WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = 0 < $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error(
				'pwmlang_post_not_found',
				__( 'The requested post was not found.', 'presswow-multilanguage' ),
				array( 'status' => 404 )
			);
		}

		$translations = array();
		foreach ( pwmlang_get_post_translations( $post->ID ) as $language => $translated_id ) {
			$translated = get_post( (int) $translated_id );
			if ( ! $translated instanceof WP_Post ) {
				continue;
			}
			if ( current_user_can( 'edit_post', $translated->ID ) || is_post_publicly_viewable( $translated ) ) {
				$translations[ (string) $language ] = $translated->ID;
			}
		}

		return array(
			'post_id'      => $post->ID,
			'language'     => pwmlang_get_post_language( $post->ID ),
			'translations' => $translations,
		);
	}
}
