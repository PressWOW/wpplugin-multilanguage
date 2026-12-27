<?php
/**
 * Core REST resource language fields and collection priming.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_Term_Query;

/**
 * Adapts translation projections to enabled core REST resources.
 */
final class Resource_Fields implements Hookable {

	/** @var array<int, string> */
	private array $post_languages = array();

	/** @var array<int, array<string, int>> */
	private array $post_maps = array();

	/** @var array<int, string> */
	private array $term_languages = array();

	/** @var array<int, array<string, int>> */
	private array $term_maps = array();

	private bool $priming = false;

	public function __construct(
		private Content_Mode_Registry $types,
		private Translation_Visibility_Policy $visibility,
		private Translation_Resource_Projector $resources,
		private Term_Language_Reader $term_language_reader,
		private Translation_Group_Read_Model $translation_groups
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'reset_request_cache' ), 1 );
		add_filter( 'the_posts', array( $this, 'prime_rest_post_collection' ), 10, 2 );
		add_filter( 'get_terms', array( $this, 'prime_rest_term_collection' ), 10, 4 );
	}

	public function reset_request_cache( mixed $result ): mixed {
		$this->post_languages = array();
		$this->post_maps      = array();
		$this->term_languages = array();
		$this->term_maps      = array();

		return $result;
	}

	public function register_fields(): void {
		foreach ( $this->types->linked_post_types() as $post_type ) {
			register_rest_field(
				$post_type,
				'language',
				array(
					'get_callback' => fn( array $data ): string => $this->rest_post_language( (int) ( $data['id'] ?? 0 ) ),
					'schema'       => $this->language_schema(),
				)
			);
			register_rest_field(
				$post_type,
				'translations',
				array(
					'get_callback' => fn( array $data ): array => $this->rest_post_translation_resources( (int) ( $data['id'] ?? 0 ) ),
					'schema'       => $this->translations_schema(),
				)
			);
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			register_rest_field(
				$taxonomy,
				'language',
				array(
					'get_callback' => fn( array $data ): ?string => $this->rest_term_language( (int) ( $data['id'] ?? 0 ) ),
					'schema'       => $this->language_schema(),
				)
			);
			register_rest_field(
				$taxonomy,
				'translations',
				array(
					'get_callback' => function ( array $data ) use ( $taxonomy ): array {
						$term = get_term( (int) ( $data['id'] ?? 0 ), $taxonomy );

						return $term instanceof WP_Term
						? $this->rest_term_translation_resources( $term )
						: array();
					},
					'schema'       => $this->translations_schema(),
				)
			);
		}
	}

	public function prime_rest_post_collection( mixed $posts, mixed $query = null ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || $this->priming || empty( $query->query_vars['_pwmlang_rest_request'] ) || empty( $posts ) ) {
			return $posts;
		}
		$enabled       = array();
		$enabled_types = $this->types->linked_post_types();
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && in_array( $post->post_type, $enabled_types, true ) ) {
				$enabled[] = $post;
			}
		}
		if ( empty( $enabled ) ) {
			return $posts;
		}

		$this->priming = true;
		try {
			$this->prime_posts( $enabled );
		} finally {
			$this->priming = false;
		}

		return $posts;
	}

	public function prime_rest_term_collection(
		mixed $terms,
		mixed $taxonomies = null,
		mixed $args = array(),
		mixed $query = null
	): mixed {
		unset( $query );
		if (
			! is_array( $terms )
			|| ! is_array( $args )
			|| $this->priming
			|| empty( $args['_pwmlang_rest_request'] )
			|| empty( $terms )
		) {
			return $terms;
		}
		$taxonomies        = is_array( $taxonomies ) ? array_values( array_filter( $taxonomies, 'is_string' ) ) : array();
		$enabled           = array();
		$linked_taxonomies = $this->types->linked_taxonomies();
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term && in_array( $term->taxonomy, $linked_taxonomies, true ) ) {
				$enabled[] = $term;
			}
		}
		if ( empty( $enabled ) || empty( array_intersect( $taxonomies, $linked_taxonomies ) ) ) {
			return $terms;
		}

		$this->priming = true;
		try {
			$this->prime_terms( $enabled );
		} finally {
			$this->priming = false;
		}

		return $terms;
	}

	/**
	 * @param array<int, WP_Post> $posts Selected enabled posts.
	 */
	private function prime_posts( array $posts ): void {
		$post_ids = array_map( static fn( WP_Post $post ): int => $post->ID, $posts );
		$maps     = $this->translation_groups->post_translation_maps( $post_ids );
		foreach ( $posts as $post ) {
			$fields                            = get_object_vars( $post );
			$language                          = is_string( $fields['language'] ?? null ) ? $fields['language'] : '';
			$this->post_languages[ $post->ID ] = $this->canonical_language( $language );
			$this->post_maps[ $post->ID ]      = $maps[ $post->ID ] ?? array();
		}
		$member_ids = array_unique( array_merge( ...array_map( 'array_values', $maps ) ) );
		if ( ! empty( $member_ids ) ) {
			_prime_post_caches( $member_ids, false, false );
		}
	}

	/**
	 * @param array<int, WP_Term> $terms Selected enabled terms.
	 */
	private function prime_terms( array $terms ): void {
		$term_ids     = array_map( static fn( WP_Term $term ): int => $term->term_id, $terms );
		$taxonomy_ids = array_map( static fn( WP_Term $term ): int => $term->term_taxonomy_id, $terms );
		$languages    = $this->term_language_reader->languages( $term_ids );
		$maps         = $this->translation_groups->term_translation_maps( $taxonomy_ids );
		foreach ( $terms as $term ) {
			$this->term_languages[ $term->term_id ] = $this->canonical_language( $languages[ $term->term_id ] ?? '' );
			$this->term_maps[ $term->term_id ]      = $maps[ $term->term_taxonomy_id ] ?? array();
		}
		$member_ids = array_unique( array_merge( ...array_map( 'array_values', $maps ) ) );
		if ( ! empty( $member_ids ) ) {
			_prime_term_caches( $member_ids, false );
		}
	}

	private function rest_post_language( int $post_id ): string {
		return array_key_exists( $post_id, $this->post_languages )
		? $this->post_languages[ $post_id ]
		: pwmlang_get_post_language( $post_id );
	}

	private function rest_term_language( int $term_id ): ?string {
		if ( array_key_exists( $term_id, $this->term_languages ) ) {
			return '' === $this->term_languages[ $term_id ] ? null : $this->term_languages[ $term_id ];
		}
		$term = get_term( $term_id );

		return $term instanceof WP_Term ? pwmlang_get_term_language( $term_id ) : null;
	}

	/** @return array<int, array{language: string, id: int, url: string}> */
	private function rest_post_translation_resources( int $post_id ): array {
		if ( ! array_key_exists( $post_id, $this->post_maps ) ) {
			return $this->resources->public_posts( $this->translation_groups->post_translations( $post_id ) );
		}

		return $this->resources->public_posts( $this->post_maps[ $post_id ] );
	}

	/** @return array<int, array{language: string, id: int, url: string}> */
	private function rest_term_translation_resources( WP_Term $selected ): array {
		if ( ! array_key_exists( $selected->term_id, $this->term_maps ) ) {
			return $this->resources->public_terms(
				$this->translation_groups->term_translations( (int) $selected->term_taxonomy_id ),
				$selected->taxonomy
			);
		}

		return $this->resources->public_terms( $this->term_maps[ $selected->term_id ], $selected->taxonomy );
	}

	private function canonical_language( string $language ): string {
		return $this->visibility->canonical_language( $language );
	}

	/** @return array<string, mixed> */
	private function language_schema(): array {
		return array(
			'description' => __( 'Exact two-character content language.', 'presswow-multilanguage' ),
			'type'        => array( 'string', 'null' ),
			'pattern'     => '^[a-z]{2}$',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);
	}

	/** @return array<string, mixed> */
	private function translations_schema(): array {
		return array(
			'description' => __( 'Visible translation resources.', 'presswow-multilanguage' ),
			'type'        => 'array',
			'readonly'    => true,
			'context'     => array( 'view', 'edit' ),
			'items'       => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'language', 'id', 'url' ),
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
				),
			),
		);
	}
}
