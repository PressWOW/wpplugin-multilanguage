<?php
/**
 * Core REST collection language arguments.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_Term;
use wpdb;

/** Adds one validated language argument to enabled core REST collections. */
final class Rest_Query_Filter implements Hookable {

	/** @var array<int, array{0: string, 1: string}> */
	private array $parent_collections = array();

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private Post_Language_Reader $post_languages, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		if ( did_action( 'init' ) ) {
			$this->register_collection_hooks();
		} else {
			add_action( 'init', array( $this, 'register_collection_hooks' ), 101 );
		}
		add_filter( 'posts_clauses', array( $this, 'parent_collection_clauses' ), 9, 2 );
	}

	public function register_collection_hooks(): void {
		foreach ( array_merge( get_post_types( array( 'show_in_rest' => true ), 'names' ), get_taxonomies( array( 'show_in_rest' => true ), 'names' ), array( 'comment' ) ) as $target ) {
			add_filter( "rest_{$target}_collection_params", array( $this, 'collection_params' ) );
			add_filter( "rest_{$target}_query", array( $this, 'query_args' ), 10, 2 );
		}
	}

	public function collection_params( mixed $params ): mixed {
		if ( is_array( $params ) && $this->current_collection_is_linked() ) {
			$params['language'] = array(
				'description'       => __( 'Limit the collection to one registered language.', 'presswow-multilanguage' ),
				'type'              => 'string',
				'pattern'           => '^(?:[a-z]{2}|all)?$',
				'sanitize_callback' => static fn( mixed $value ): string => sanitize_key( (string) $value ),
				'validate_callback' => array( $this, 'validate_language' ),
			);
		}
		return $params;
	}

	public function validate_language( mixed $value, mixed $request = null ): bool {
		if ( ! is_string( $value ) || ! $request instanceof WP_REST_Request ) {
			return false;
		}
		$code = strtolower( trim( $value ) );
		if ( '' === $code || 'all' === $code ) {
			return true;
		}
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return false;
		}
		try {
			$canonical = $this->availability->canonical_code( $code );
			$language  = $this->languages->get( $canonical );
		} catch ( \DomainException ) {
			return false;
		}
		if ( null === $language ) {
			return false;
		}
		if ( $language->active ) {
			return in_array( $code, $this->availability->storage_codes( $canonical ), true );
		}
		$include = ( is_user_logged_in() && 'edit' === $request->get_param( 'context' ) ) ? $this->exact_include( $request->get_param( 'include' ) ) : null;
		return null !== $include && $this->can_edit_exact_route_object( $request->get_route(), $include );
	}

	public function query_args( mixed $args, mixed $request = null ): mixed {
		if ( ! is_array( $args ) || ! $request instanceof WP_REST_Request ) {
			return $args;
		}
		if ( $this->current_collection_is_linked() ) {
			$args['_pwmlang_rest_request'] = true;
			if ( $request->has_param( 'language' ) ) {
				$args['language'] = $request->get_param( 'language' );
			}
		}
		$type    = 1 === preg_match( '/^rest_(.+)_query$/D', current_filter(), $matches ) ? (string) $matches[1] : null;
		$post_id = ( null !== $type && $this->types->is_linked_post_type( $type ) && is_post_type_hierarchical( $type ) ) ? $this->exact_include( $request->get_param( 'parent_exclude' ) ) : null;
		$post    = null !== $post_id ? get_post( $post_id ) : null;
		$lang    = ( $post instanceof WP_Post && $type === $post->post_type ) ? $this->post_languages->language( $post->ID ) : '';
		if ( $post instanceof WP_Post && '' !== $lang ) {
			$request->set_param( 'language', $lang );
			$args['language']                      = $lang;
			$this->parent_collections[ $post->ID ] = array( $post->post_type, $lang );
		}
		return $args;
	}

	public function parent_collection_clauses( mixed $clauses, mixed $query = null ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query || array() === $this->parent_collections ) {
			return $clauses;
		}
		$post_types = array_map( 'strval', (array) $query->get( 'post_type' ) );
		$excluded   = array_map( 'absint', (array) $query->get( 'post__not_in' ) );
		$parents    = array_map( 'absint', (array) $query->get( 'post_parent__not_in' ) );
		foreach ( $this->parent_collections as $post_id => list( $post_type, $language ) ) {
			if ( ! in_array( $post_type, $post_types, true ) || ! in_array( $post_id, $excluded, true ) || ! in_array( $post_id, $parents, true ) ) {
				continue;
			}
			unset( $this->parent_collections[ $post_id ] );
			$codes = $this->availability->storage_codes( $language );
			$slots = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic language placeholders match storage-code list.
			$clauses['where'] .= ' AND ' . $this->wpdb->prepare( "%i.language IN ({$slots})", $this->wpdb->posts, ...$codes );
			// phpcs:enable
			break;
		}
		return $clauses;
	}

	private function current_collection_is_linked(): bool {
		$type = 1 === preg_match( '/^rest_(.+)_(?:collection_params|query)$/D', current_filter(), $matches ) ? (string) $matches[1] : null;
		return 'comment' === $type || ( null !== $type && ( $this->types->is_linked_post_type( $type ) || $this->types->is_linked_taxonomy( $type ) ) );
	}

	private function exact_include( mixed $include_value ): ?int {
		$items = is_string( $include_value ) ? explode( ',', $include_value ) : $include_value;
		$value = ( is_array( $items ) && 1 === count( $items ) ) ? reset( $items ) : null;
		return ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) && 0 < (int) $value ? (int) $value : null;
	}

	private function can_edit_exact_route_object( string $route, int $object_id ): bool {
		$matches = static fn( string $def, mixed $base, mixed $ns ): bool => '/' . trim( is_string( $ns ) && '' !== $ns ? $ns : 'wp/v2', '/' ) . '/' . ( is_string( $base ) && '' !== $base ? $base : $def ) === $route;
		foreach ( $this->types->linked_post_types() as $post_type ) {
			$obj = get_post_type_object( $post_type );
			if ( null !== $obj && $matches( $post_type, $obj->rest_base, $obj->rest_namespace ) ) {
				$post = get_post( $object_id );
				return $post instanceof WP_Post && $post_type === $post->post_type && current_user_can( 'edit_post', $object_id );
			}
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$obj = get_taxonomy( $taxonomy );
			if ( false !== $obj && $matches( $taxonomy, $obj->rest_base, $obj->rest_namespace ) ) {
				return get_term( $object_id, $taxonomy ) instanceof WP_Term && current_user_can( 'edit_term', $object_id );
			}
		}
		return false;
	}
}
