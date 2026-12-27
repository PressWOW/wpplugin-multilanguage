<?php
/**
 * Post query language filtering hooks and SQL clause construction.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use Closure;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Routing\Exact_Request_Path;
use PressWOW\MultiLanguage\Routing\Hierarchical_Page_Resolver;
use WP_Query;
use wpdb;

/**
 * Resolves early post query context and appends safe direct-column language predicates.
 */
final class Post_Query_Filter implements Hookable {

	/** @var (Closure(mixed): bool)|null */
	private ?Closure $sitemap_authorizer;

	private Exact_Request_Path $exact_paths;

	/**
	 * @param (callable(mixed): bool)|null $sitemap_authorizer Internal authorizer for core sitemap queries.
	 */
	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Query_Context $context,
		private Query_Guard $guard,
		private wpdb $wpdb,
		private Backfill_Coordination_Repository $backfills,
		private Hierarchical_Page_Resolver $hierarchical_pages,
		?callable $sitemap_authorizer = null,
		?Exact_Request_Path $exact_paths = null
	) {
		$this->sitemap_authorizer = null === $sitemap_authorizer ? null : Closure::fromCallable( $sitemap_authorizer );
		$this->exact_paths        = $exact_paths ?? new Exact_Request_Path();
	}

	public function register_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'prepare_query' ), 1 );
		add_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10, 2 );
	}

	/**
	 * Resolve language before WordPress generates the persistent query cache key.
	 */
	public function prepare_query( mixed $query ): void {
		if ( ! $query instanceof WP_Query || $query->get( 'suppress_filters' ) || $this->guard->is_filtering_disabled() ) {
			return;
		}
		if ( null !== $this->sitemap_authorizer && ( $this->sitemap_authorizer )( $query->get( '_pwmlang_sitemap_active_languages' ) ) ) {
			$query->set( '_pwmlang_context', true );
			$query->set( '_pwmlang_all', false );
			$query->set( '_pwmlang_active_languages', true );
			$query->set( '_pwmlang_language', implode( ',', $this->context->active_codes() ) );
			$query->set( '_pwmlang_inactive', false );
			$query->set( '_pwmlang_can_edit', false );
			$query->set( '_pwmlang_admin', false );
			return;
		}

		$has_value = array_key_exists( 'language', $query->query_vars );
		$rest      = (bool) $query->get( '_pwmlang_rest_request' ) || $this->is_rest_request();
		$can_edit  = $this->can_edit( $query );
		$context   = $this->context->resolve( $has_value, $query->get( 'language' ), $rest, $can_edit );
		$query->set( '_pwmlang_context', true );
		$query->set( '_pwmlang_all', $context->all_languages );
		$query->set( '_pwmlang_language', $context->code ?? '' );
		$query->set( '_pwmlang_inactive', ! $this->context->is_active( $context ) );
		$query->set( '_pwmlang_can_edit', $can_edit );
		$query->set( '_pwmlang_admin', is_admin() && ! $rest && $can_edit );
	}

	public function filter_clauses( mixed $clauses, mixed $query = null ): mixed {
		if (
			! is_array( $clauses )
			|| ! $query instanceof WP_Query
			|| ! $query->get( '_pwmlang_context' )
			|| $query->get( '_pwmlang_all' )
			|| $query->get( 'suppress_filters' )
			|| $this->guard->is_filtering_disabled()
			|| $this->bypasses_language_filter( $query )
		) {
			return $clauses;
		}

		$enabled = $this->linked_types( $query );
		if ( empty( $enabled ) ) {
			return $clauses;
		}

		if ( $query->get( '_pwmlang_active_languages' ) ) {
			$codes           = $this->context->active_storage_codes();
			$reject_enabled  = array() === $codes;
			$language_clause = $reject_enabled ? '1 = 0' : $this->in_clause( $this->wpdb->posts . '.language', $codes );
			$include_default = ! $reject_enabled && '' !== $this->context->default_code();
		} else {
			$language = (string) $query->get( '_pwmlang_language' );
			$this->hierarchical_pages->resolve( $clauses, $query, $language );
			$reject_enabled  = '' === $language
			|| (
					$query->get( '_pwmlang_inactive' )
					&& ! $query->get( '_pwmlang_admin' )
					&& ! $this->can_read_exact_object( $query )
					&& ! ( $query->get( '_pwmlang_can_edit' ) && $query->is_singular() )
				);
			$language_clause = $reject_enabled ? '1 = 0' : $this->language_clause( $language );
			$include_default = ! $reject_enabled && $this->context->default_code() === $language;
		}
		if ( $include_default ) {
			$backfilling = array_values(
				array_filter( $enabled, fn( string $type ): bool => $this->backfills->is_backfilling_cached( Linked_Object_Type::post_type( $type ) ) )
			);
			if ( ! empty( $backfilling ) ) {
				$language_clause = '(' . $language_clause . ' OR (' . $this->wpdb->prepare( '%i.language IS NULL', $this->wpdb->posts )
				. ' AND ' . $this->in_clause( $this->wpdb->posts . '.post_type', $backfilling ) . '))';
			}
		}

		if ( $this->can_include_unlinked_types( $query, $enabled ) ) {
			$clauses['where'] .= ' AND (' . $this->not_in_clause( $this->wpdb->posts . '.post_type', $enabled )
			. ' OR (' . $this->in_clause( $this->wpdb->posts . '.post_type', $enabled ) . ' AND ' . $language_clause . '))';
		} else {
			$clauses['where'] .= ' AND ' . $language_clause;
		}

		return $clauses;
	}

	private function bypasses_language_filter( WP_Query $query ): bool {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_singular() ) {
			return false;
		}
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			$post_id = absint( $query->get( $key ) );
			if ( 0 === $post_id ) {
				continue;
			}
			if ( $query->get( '_pwmlang_inactive' ) && ! current_user_can( 'edit_post', $post_id ) ) {
				return false;
			}
			if ( $query->is_preview() ) {
				$valid_preview = $this->exact_paths->is_valid_preview( $post_id );

				return $valid_preview && current_user_can( 'edit_post', $post_id );
			}

			return $this->exact_paths->matches_current();
		}

		return false;
	}

	/** @return array<int, string> */
	private function linked_types( WP_Query $query ): array {
		$enabled = $this->types->linked_post_types();
		$queried = $this->queried_types( $query );
		if ( null === $queried ) {
			return $enabled;
		}

		return array_values( array_intersect( $enabled, $queried ) );
	}

	/** @param array<int, string> $linked_types Linked types represented by the query. */
	private function can_include_unlinked_types( WP_Query $query, array $linked_types ): bool {
		$queried = $this->queried_types( $query );
		if ( null === $queried ) {
			return true;
		}

		return ! empty( array_diff( $queried, $linked_types ) );
	}

	private function can_edit( WP_Query $query ): bool {
		$queried = $this->queried_types( $query ) ?? $this->types->linked_post_types();
		$enabled = array_values( array_intersect( $queried, $this->types->linked_post_types() ) );
		if ( empty( $enabled ) || ! is_user_logged_in() ) {
			return false;
		}
		foreach ( $enabled as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( null === $object || ! current_user_can( $object->cap->edit_posts ) ) {
				return false;
			}
		}

		return true;
	}

	private function can_read_exact_object( WP_Query $query ): bool {
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			$id = absint( $query->get( $key ) );
			if ( 0 < $id ) {
				return current_user_can( 'edit_post', $id );
			}
		}
		$included = array_values( array_filter( array_map( 'absint', (array) $query->get( 'post__in' ) ) ) );
		if ( 1 === count( $included ) ) {
			return current_user_can( 'edit_post', $included[0] );
		}

		return false;
	}

	/**
	 * Return explicit/core-inferred types, or null for `any`.
	 *
	 * @return array<int, string>|null
	 */
	private function queried_types( WP_Query $query ): ?array {
		$queried = $query->get( 'post_type' );
		if ( 'any' === $queried ) {
			return null;
		}
		if ( ! empty( $queried ) ) {
			return array_values( array_unique( array_map( 'strval', (array) $queried ) ) );
		}
		$taxonomies = $this->queried_taxonomies( $query );
		if ( ! empty( $taxonomies ) ) {
			return array_values(
				array_filter(
					get_post_types( array(), 'names' ),
					static function ( string $post_type ) use ( $taxonomies ): bool {
						foreach ( $taxonomies as $taxonomy ) {
							if ( is_object_in_taxonomy( $post_type, $taxonomy ) ) {
								return true;
							}
						}

						return false;
					}
				)
			);
		}
		if ( $query->is_search() ) {
			return array_values( get_post_types( array( 'exclude_from_search' => false ), 'names' ) );
		}
		foreach ( get_post_types( array(), 'objects' ) as $post_type => $object ) {
			$query_var = is_string( $object->query_var ) ? $object->query_var : '';
			if ( '' !== $query_var && $query->get( $query_var ) ) {
				return array( $post_type );
			}
		}
		if ( $query->is_page() || $query->get( 'page_id' ) || $query->get( 'pagename' ) ) {
			return array( 'page' );
		}
		if ( $query->is_attachment() || $query->get( 'attachment_id' ) || $query->get( 'attachment' ) ) {
			return array( 'attachment' );
		}

		return array( 'post' );
	}

	/** @return array<int, string> */
	private function queried_taxonomies( WP_Query $query ): array {
		$taxonomies = array();
		if ( is_object( $query->tax_query ) ) {
			foreach ( $query->tax_query->queries as $clause ) {
				if ( is_array( $clause ) && is_string( $clause['taxonomy'] ?? null ) ) {
					$taxonomies[] = $clause['taxonomy'];
				}
			}
		}
		$taxonomy = $query->get( 'taxonomy' );
		if ( is_string( $taxonomy ) && '' !== $taxonomy ) {
			$taxonomies[] = $taxonomy;
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $object ) {
			$query_var = is_string( $object->query_var ) ? $object->query_var : '';
			if ( '' !== $query_var && $query->get( $query_var ) ) {
				$taxonomies[] = $object->name;
			}
		}

		return array_values( array_unique( $taxonomies ) );
	}

	private function language_clause( string $language ): string {
		$codes = $this->context->storage_codes( $language );
		if ( 1 === count( $codes ) ) {
			return $this->wpdb->prepare( '%i.language = %s', $this->wpdb->posts, $codes[0] );
		}

		return $this->in_clause( $this->wpdb->posts . '.language', $codes );
	}

	/** @param array<int, string> $values Values. */
	private function in_clause( string $column, array $values ): string {
		$identifier = $this->qualified_identifier( $column );
		$values     = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $identifier . ' IN (' . implode( ', ', $values ) . ')';
	}

	/** @param array<int, string> $values Values. */
	private function not_in_clause( string $column, array $values ): string {
		$identifier = $this->qualified_identifier( $column );
		$values     = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $identifier . ' NOT IN (' . implode( ', ', $values ) . ')';
	}

	private function qualified_identifier( string $identifier ): string {
		$parts = explode( '.', $identifier, 2 );
		if ( 2 === count( $parts ) ) {
			return $this->wpdb->prepare( '%i.%i', $parts[0], $parts[1] );
		}

		return $this->wpdb->prepare( '%i', $identifier );
	}

	private function is_rest_request(): bool {
		return function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
	}
}
