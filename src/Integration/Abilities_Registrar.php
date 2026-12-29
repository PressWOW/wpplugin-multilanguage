<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use WP_Error;
use WP_Post;

final class Abilities_Registrar implements Hookable {

	public const CATEGORY = 'presswow-multilanguage';

	public function __construct( private Language_Availability $availability ) {}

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
		$post_in = $this->schema(
			array(
				'post_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Target post ID.', 'presswow-multilanguage' ),
				),
			),
			array( 'post_id' )
		);
		$lang_in = $this->schema(
			array(
				'active_only' => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => __( 'Restrict results to active public languages unless set to false by administrators.', 'presswow-multilanguage' ),
				),
			)
		);

		$this->register_read_ability(
			'get-languages',
			__( 'Get Languages', 'presswow-multilanguage' ),
			__( 'Returns configured languages, write availability, and the default language code.', 'presswow-multilanguage' ),
			$lang_in,
			array(
				'default_language' => 'string',
				'languages'        => 'array',
			),
			'execute_get_languages',
			'can_read_languages'
		);
		$this->register_read_ability(
			'get-post-language',
			__( 'Get Post Language', 'presswow-multilanguage' ),
			__( 'Returns the assigned language code and multilingual mode for a post.', 'presswow-multilanguage' ),
			$post_in,
			array(
				'post_id'   => 'integer',
				'post_type' => 'string',
				'mode'      => 'string',
				'language'  => 'string',
			),
			'execute_get_post_language',
			'can_read_post'
		);
		$this->register_read_ability(
			'get-translations',
			__( 'Get Translations', 'presswow-multilanguage' ),
			__( 'Returns readable linked post translations indexed by language code for a post.', 'presswow-multilanguage' ),
			$post_in,
			array(
				'post_id'      => 'integer',
				'language'     => 'string',
				'translations' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'integer' ),
				),
			),
			'execute_get_translations',
			'can_read_post'
		);
	}

	public function can_read_languages( mixed $input = null ): bool {
		return current_user_can( 'edit_posts' ) && ( ! is_array( $input ) || ! array_key_exists( 'active_only', $input ) || (bool) $input['active_only'] || current_user_can( 'manage_options' ) );
	}

	public function can_read_post( mixed $input = null ): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		$post = is_array( $input ) && isset( $input['post_id'] ) ? get_post( absint( $input['post_id'] ) ) : null;
		return ! $post instanceof WP_Post || current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * @param mixed $input
	 * @return array<string, mixed>
	 */
	public function execute_get_languages( mixed $input = array() ): array {
		$active_only = (bool) ( ( is_array( $input ) ? $input : array() )['active_only'] ?? true ) || ! current_user_can( 'manage_options' );
		$languages   = array_map( fn( array $lang ): array => $lang + array( 'writable' => $this->availability->accepts_content_writes( (string) $lang['code'] ) ), array_values( pwmlang_get_languages( $active_only ) ) );
		return array(
			'default_language' => pwmlang_get_default_language(),
			'languages'        => $languages,
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_get_post_language( array $input ): array|WP_Error {
		return $this->with_post(
			$input,
			static fn( WP_Post $p ): array => array(
				'post_id'   => $p->ID,
				'post_type' => $p->post_type,
				'mode'      => pwmlang_get_post_type_mode( $p->post_type ),
				'language'  => pwmlang_get_post_language( $p->ID ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_get_translations( array $input ): array|WP_Error {
		return $this->with_post(
			$input,
			static function ( WP_Post $post ): array {
				$translations = array_filter(
					pwmlang_get_post_translations( $post->ID ),
					static function ( int $id ): bool {
						$t = get_post( $id );
						return $t instanceof WP_Post && ( current_user_can( 'edit_post', $t->ID ) || is_post_publicly_viewable( $t ) );
					}
				);
				return array(
					'post_id'      => $post->ID,
					'language'     => pwmlang_get_post_language( $post->ID ),
					'translations' => $translations,
				);
			}
		);
	}

	/**
	 * @param array<string, mixed>                       $input
	 * @param array<string, string|array<string, mixed>> $out_props
	 */
	private function register_read_ability( string $slug, string $label, string $description, array $input, array $out_props, string $exec, string $perm ): void {
		wp_register_ability(
			self::CATEGORY . '/' . $slug,
			array(
				'label'                 => $label,
				'description'           => $description,
				'category'              => self::CATEGORY,
				'required_capabilities' => array( 'edit_posts' ),
				'input_schema'          => $input,
				'output_schema'         => $this->schema( $out_props ),
				'execute_callback'      => array( $this, $exec ),
				'permission_callback'   => array( $this, $perm ),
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

	/**
	 * @param array<string, string|array<string, mixed>> $properties
	 * @param array<int, string>                         $required
	 * @return array<string, mixed>
	 */
	private function schema( array $properties, array $required = array() ): array {
		$props  = array_map( static fn( string|array $spec ): array => is_string( $spec ) ? array( 'type' => $spec ) : $spec, $properties );
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $props,
		);
		if ( array() !== $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * @param array<string, mixed>                    $input
	 * @param callable(WP_Post): array<string, mixed> $callback
	 * @return array<string, mixed>|WP_Error
	 */
	private function with_post( array $input, callable $callback ): array|WP_Error {
		$id   = absint( $input['post_id'] ?? 0 );
		$post = 0 < $id ? get_post( $id ) : null;
		return $post instanceof WP_Post ? $callback( $post ) : new WP_Error( 'pwmlang_post_not_found', __( 'The requested post was not found.', 'presswow-multilanguage' ), array( 'status' => 404 ) );
	}
}
