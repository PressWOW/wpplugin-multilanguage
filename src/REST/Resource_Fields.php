<?php
/**
 * Core REST resource language fields and collection priming.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\REST;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;
use WP_Term;

/** Adapts translation projections to enabled core REST resources. */
final class Resource_Fields implements Hookable {

	/** @var array<string, array<int, string>> */
	private array $languages = array();
	/** @var array<string, array<int, array<string, int>>> */
	private array $maps   = array();
	private bool $priming = false;

	public function __construct( private Content_Mode_Registry $types, private Translation_Visibility_Policy $visibility, private Translation_Resource_Projector $resources, private Object_Language_Reader $term_language_reader, private Translation_Group_Read_Model $translation_groups ) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'reset_request_cache' ), 1 );
		add_filter( 'the_posts', array( $this, 'prime_rest_post_collection' ), 10, 2 );
		add_filter( 'get_terms', array( $this, 'prime_rest_term_collection' ), 10, 3 );
	}

	public function reset_request_cache( mixed $result ): mixed {
		$this->languages = array();
		$this->maps      = array();
		return $result;
	}

	public function register_fields(): void {
		$meta    = array(
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		$schemas = array(
			'language'     => $meta + REST_Schemas::str(
				pattern: REST_Schemas::CODE_PATTERN,
				type: array( 'string', 'null' ),
				description: __( 'Exact two-character content language.', 'presswow-multilanguage' )
			),
			'translations' => $meta + REST_Schemas::arr(
				REST_Schemas::obj(
					array(
						'language' => 'code',
						'id'       => 'int1',
						'url'      => 'uri',
					)
				),
				description: __( 'Visible translation resources.', 'presswow-multilanguage' )
			),
		);
		$bind    = static function ( string $rest_type, callable $language, callable $translations ) use ( $schemas ): void {
			$callbacks = array(
				'language'     => $language,
				'translations' => $translations,
			);
			foreach ( $callbacks as $field => $get ) {
				register_rest_field(
					$rest_type,
					$field,
					array(
						'get_callback' => $get,
						'schema'       => $schemas[ $field ],
					)
				);
			}
		};
		foreach ( $this->types->linked_post_types() as $post_type ) {
			$bind( $post_type, fn( array $d ): string => $this->languages['post'][ (int) ( $d['id'] ?? 0 ) ] ?? pwmlang_get_post_language( (int) ( $d['id'] ?? 0 ) ), fn( array $d ): array => $this->resources->public_posts( $this->maps['post'][ (int) ( $d['id'] ?? 0 ) ] ?? $this->translation_groups->post_translations( (int) ( $d['id'] ?? 0 ) ) ) );
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			// Core's WP_REST_Terms_Controller::get_object_type() maps 'post_tag' to 'tag'.
			$bind( 'post_tag' === $taxonomy ? 'tag' : $taxonomy, fn( array $d ): ?string => $this->term_language( (int) ( $d['id'] ?? 0 ) ), fn( array $d ): array => $this->term_translations( (int) ( $d['id'] ?? 0 ), $taxonomy ) );
		}
	}

	public function prime_rest_post_collection( mixed $posts, mixed $query = null ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || $this->priming || empty( $query->query_vars['_pwmlang_rest_request'] ) || empty( $posts ) ) {
			return $posts;
		}
		$types   = $this->types->linked_post_types();
		$enabled = array_values( array_filter( $posts, static fn( mixed $p ): bool => $p instanceof WP_Post && in_array( $p->post_type, $types, true ) ) );
		$this->prime_once(
			true,
			array() !== $enabled,
			function () use ( $enabled ): array {
				$maps = $this->translation_groups->post_translation_maps( array_map( static fn( WP_Post $p ): int => $p->ID, $enabled ) );
				foreach ( $enabled as $post ) {
					$lang                                 = get_object_vars( $post )['language'] ?? '';
					$this->languages['post'][ $post->ID ] = $this->visibility->canonical_language( is_string( $lang ) ? $lang : '' );
					$this->maps['post'][ $post->ID ]      = $maps[ $post->ID ] ?? array();
				}
				return $maps;
			}
		);
		return $posts;
	}

	public function prime_rest_term_collection( mixed $terms, mixed $taxonomies = null, mixed $args = array() ): mixed {
		$linked = $this->types->linked_taxonomies();
		if ( ! is_array( $terms ) || ! is_array( $args ) || $this->priming || empty( $args['_pwmlang_rest_request'] ) || empty( $terms ) || ! is_array( $taxonomies ) || array() === array_intersect( array_filter( $taxonomies, 'is_string' ), $linked ) ) {
			return $terms;
		}
		$enabled = array_values( array_filter( $terms, static fn( mixed $t ): bool => $t instanceof WP_Term && in_array( $t->taxonomy, $linked, true ) ) );
		$this->prime_once(
			false,
			array() !== $enabled,
			function () use ( $enabled ): array {
				$langs = $this->term_language_reader->languages( array_map( static fn( WP_Term $t ): int => $t->term_id, $enabled ) );
				$maps  = $this->translation_groups->term_translation_maps( array_map( static fn( WP_Term $t ): int => $t->term_taxonomy_id, $enabled ) );
				foreach ( $enabled as $term ) {
					$this->languages['term'][ $term->term_id ] = $this->visibility->canonical_language( $langs[ $term->term_id ] ?? '' );
					$this->maps['term'][ $term->term_id ]      = $maps[ $term->term_taxonomy_id ] ?? array();
				}
				return $maps;
			}
		);
		return $terms;
	}

	/** @param callable(): array<int, array<string, int>> $loader Loads translation maps. */
	private function prime_once( bool $is_post, bool $has_items, callable $loader ): void {
		if ( ! $has_items ) {
			return;
		}
		$this->priming = true;
		try {
			$ids = array_unique( array_merge( array(), ...array_map( 'array_values', $loader() ) ) );
			if ( array() === $ids ) {
				return;
			}
			if ( $is_post ) {
				_prime_post_caches( $ids, false, false );
			} else {
				_prime_term_caches( $ids, false );
			}
		} finally {
			$this->priming = false;
		}
	}

	private function term_language( int $term_id ): ?string {
		return isset( $this->languages['term'] ) && array_key_exists( $term_id, $this->languages['term'] )
		? ( '' === $this->languages['term'][ $term_id ] ? null : $this->languages['term'][ $term_id ] )
		: ( get_term( $term_id ) instanceof WP_Term ? pwmlang_get_term_language( $term_id ) : null );
	}

	/** @return array<int, array<string, mixed>> */
	private function term_translations( int $term_id, string $taxonomy ): array {
		$term = get_term( $term_id, $taxonomy );
		return $term instanceof WP_Term ? $this->resources->public_terms( $this->maps['term'][ $term->term_id ] ?? $this->translation_groups->term_translations( (int) $term->term_taxonomy_id ), $term->taxonomy ) : array();
	}
}
