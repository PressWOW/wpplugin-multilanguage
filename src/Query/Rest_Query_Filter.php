<?php
/**
 * Core REST collection language arguments.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_Term;
use wpdb;

/**
 * Adds one validated language argument to enabled core collections.
 */
final class Rest_Query_Filter implements Hookable {

	/** @var array<int, array{post_type: string, language: string}> */
	private array $parent_collections = array();

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Post_Language_Reader $post_languages,
		private wpdb $wpdb
	) {}

	public function register_hooks(): void {
		if ( function_exists( 'did_action' ) && did_action( 'init' ) ) {
			$this->register_collection_hooks();
		} else {
			add_action( 'init', array( $this, 'register_collection_hooks' ), 101 );
		}
		add_filter( 'posts_clauses', array( $this, 'parent_collection_clauses' ), 9, 2 );
	}

	/**
	 * Register only hooks for currently registered and enabled object types.
	 */
	public function register_collection_hooks(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $post_type ) {
			add_filter( "rest_{$post_type}_collection_params", array( $this, 'collection_params' ) );
			add_filter( "rest_{$post_type}_query", array( $this, 'query_args' ), 10, 2 );
		}
		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'names' ) as $taxonomy ) {
			add_filter( "rest_{$taxonomy}_collection_params", array( $this, 'collection_params' ) );
			add_filter( "rest_{$taxonomy}_query", array( $this, 'query_args' ), 10, 2 );
		}
		add_filter( 'rest_comment_collection_params', array( $this, 'collection_params' ) );
		add_filter( 'rest_comment_query', array( $this, 'query_args' ), 10, 2 );
	}

	public function collection_params( mixed $params ): mixed {
		if ( ! is_array( $params ) || ! $this->current_collection_is_linked() ) {
			return $params;
		}

		$params['language'] = array(
			'description'       => __( 'Limit the collection to one registered language.', 'presswow-multilanguage' ),
			'type'              => 'string',
			'pattern'           => '^(?:[a-z]{2}|all)?$',
			'sanitize_callback' => static fn( mixed $value ): string => sanitize_key( (string) $value ),
			'validate_callback' => array( $this, 'validate_language' ),
		);

		return $params;
	}

	/**
	 * Admit inactive languages only for an authenticated edit-context request
	 * targeting one exact object the current user may edit.
	 */
	public function validate_language( mixed $value, mixed $request = null ): bool {
		if ( ! is_string( $value ) || ! $request instanceof WP_REST_Request ) {
			return false;
		}
		$code = strtolower( trim( $value ) );
		if ( in_array( $code, array( '', 'all' ), true ) ) {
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
			return in_array( $code, $this->accepted_language_codes(), true );
		}
		if ( ! is_user_logged_in() || 'edit' !== $request->get_param( 'context' ) ) {
			return false;
		}
		$include = $this->exact_include( $request->get_param( 'include' ) );
		if ( null === $include ) {
			return false;
		}

		return $this->can_edit_exact_route_object( $request->get_route(), $include );
	}

	public function query_args( mixed $args, mixed $request = null ): mixed {
		if ( ! is_array( $args ) || ! $request instanceof WP_REST_Request ) {
			return $args;
		}
		$enabled = $this->current_collection_is_linked();
		if ( $enabled ) {
			$args['_pwmlang_rest_request'] = true;
		}
		if ( $enabled && $request->has_param( 'language' ) ) {
			$args['language'] = $request->get_param( 'language' );
		}
		$parent_language = $this->parent_collection_language( $request );
		if ( null !== $parent_language ) {
			$request->set_param( 'language', $parent_language );
			$args['language'] = $parent_language;
			$post_id          = $this->exact_include( $request->get_param( 'parent_exclude' ) ) ?? 0;
			$post_type        = $this->current_linked_post_type();
			if ( 0 < $post_id && null !== $post_type ) {
				$this->parent_collections[ $post_id ] = array(
					'post_type' => $post_type,
					'language'  => $parent_language,
				);
			}
		}

		return $args;
	}

	public function parent_collection_clauses( mixed $clauses, mixed $query = null ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query ) {
			return $clauses;
		}
		$post_types = array_map( 'strval', (array) $query->get( 'post_type' ) );
		$excluded   = array_map( 'absint', (array) $query->get( 'post__not_in' ) );
		$parents    = array_map( 'absint', (array) $query->get( 'post_parent__not_in' ) );
		foreach ( $this->parent_collections as $post_id => $collection ) {
			if (
				! in_array( $collection['post_type'], $post_types, true )
				|| ! in_array( $post_id, $excluded, true )
				|| ! in_array( $post_id, $parents, true )
			) {
				continue;
			}
			unset( $this->parent_collections[ $post_id ] );
			$codes        = $this->availability->storage_codes( $collection['language'] );
			$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic language placeholders exactly match the storage-code list.
			$language_sql = $this->wpdb->prepare(
				"%i.language IN ({$placeholders})",
				array_merge( array( $this->wpdb->posts ), $codes )
			);
			// phpcs:enable
			$clauses['where'] .= ' AND ' . $language_sql;
			break;
		}

		return $clauses;
	}

	/** Resolve Gutenberg's hierarchical parent collection to the edited post language. */
	private function parent_collection_language( WP_REST_Request $request ): ?string {
		$post_type = $this->current_linked_post_type();
		if ( null === $post_type || ! is_post_type_hierarchical( $post_type ) ) {
			return null;
		}
		$post_id = $this->exact_include( $request->get_param( 'parent_exclude' ) );
		if ( null === $post_id ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || $post_type !== $post->post_type ) {
			return null;
		}
		$language = $this->post_languages->language( $post_id );

		return '' === $language ? null : $language;
	}

	private function current_linked_post_type(): ?string {
		if ( 1 !== preg_match( '/^rest_(.+)_query$/D', current_filter(), $matches ) ) {
			return null;
		}
		$post_type = (string) $matches[1];

		return $this->types->is_linked_post_type( $post_type ) ? $post_type : null;
	}

	/**
	 * Check the post type or taxonomy encoded in the current core hook.
	 */
	private function current_collection_is_linked(): bool {
		$hook = current_filter();
		if ( str_starts_with( $hook, 'rest_comment_' ) ) {
			return true;
		}
		if ( 1 !== preg_match( '/^rest_(.+)_(?:collection_params|query)$/D', $hook, $matches ) ) {
			return false;
		}
		$type = (string) $matches[1];

		return $this->types->is_linked_post_type( $type ) || $this->types->is_linked_taxonomy( $type );
	}

	/**
	 * Expose active public codes and their temporary migration storage aliases.
	 *
	 * @return array<int, string>
	 */
	private function accepted_language_codes(): array {
		$codes = array();
		foreach ( array_keys( $this->languages->all( true ) ) as $code ) {
			foreach ( $this->availability->storage_codes( $code ) as $storage_code ) {
				$codes[ $storage_code ] = true;
			}
		}

		return array_keys( $codes );
	}

	private function exact_include( mixed $include_value ): ?int {
		if ( is_string( $include_value ) ) {
			$include_value = explode( ',', $include_value );
		}
		if ( ! is_array( $include_value ) || 1 !== count( $include_value ) ) {
			return null;
		}
		$value = reset( $include_value );
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) {
			return null;
		}
		$object_id = (int) $value;

		return 0 < $object_id ? $object_id : null;
	}

	private function can_edit_exact_route_object( string $route, int $object_id ): bool {
		foreach ( $this->types->linked_post_types() as $post_type ) {
			$object    = get_post_type_object( $post_type );
			$base      = null === $object
			? ''
			: ( is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $post_type );
			$namespace = null === $object
			? ''
			: ( is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2' );
			if ( '/' . trim( $namespace, '/' ) . '/' . $base !== $route ) {
				continue;
			}
			$post = get_post( $object_id );

			return $post instanceof WP_Post
			&& $post_type === $post->post_type
			&& current_user_can( 'edit_post', $object_id );
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$object    = get_taxonomy( $taxonomy );
			$base      = false === $object
			? ''
			: ( is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $taxonomy );
			$namespace = false === $object
			? ''
			: ( is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2' );
			if ( '/' . trim( $namespace, '/' ) . '/' . $base !== $route ) {
				continue;
			}
			$term = get_term( $object_id, $taxonomy );

			return $term instanceof WP_Term && current_user_can( 'edit_term', $object_id );
		}

		return false;
	}
}
