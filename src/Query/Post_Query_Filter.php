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
use PressWOW\MultiLanguage\Routing\Hierarchical_Page_Resolver;
use PressWOW\MultiLanguage\Routing\Request_Context;
use WP_Query;
use wpdb;

/** Resolves early post query context and appends safe direct-column language predicates. */
final class Post_Query_Filter implements Hookable {

	/** @var (Closure(mixed): bool)|null */
	private ?Closure $sitemap_authorizer;

	/** @param (callable(mixed): bool)|null $sitemap_authorizer Internal authorizer for core sitemap queries. */
	public function __construct( private Content_Mode_Registry $types, private Language_Query_Context $context, private Query_Guard $guard, private wpdb $wpdb, private Backfill_Coordination_Repository $backfills, private Hierarchical_Page_Resolver $hierarchical_pages, ?callable $sitemap_authorizer = null, private ?Request_Context $request = null ) {
		$this->sitemap_authorizer = null === $sitemap_authorizer ? null : $sitemap_authorizer( ... );
	}

	public function register_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'prepare_query' ), 1 );
		add_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10, 2 );
	}

	public function prepare_query( mixed $query ): void {
		if ( ! $query instanceof WP_Query || $query->get( 'suppress_filters' ) || $this->guard->is_filtering_disabled() ) {
			return;
		}
		if ( null !== $this->sitemap_authorizer && ( $this->sitemap_authorizer )( $query->get( '_pwmlang_sitemap_active_languages' ) ) ) {
			$this->apply_vars( $query, false, true, implode( ',', $this->context->active_codes() ), false, false, false );
			return;
		}
		$rest     = (bool) $query->get( '_pwmlang_rest_request' ) || wp_is_serving_rest_request();
		$can_edit = $this->context->can_edit_all( $this->types->linked_post_types(), $this->queried_types( $query ) );
		$ctx      = $this->context->resolve( array_key_exists( 'language', $query->query_vars ), $query->get( 'language' ), $rest, $can_edit );
		$this->apply_vars( $query, $ctx->all_languages, null, $ctx->code ?? '', ! $this->context->is_active( $ctx ), $can_edit, is_admin() && ! $rest && $can_edit );
	}

	public function filter_clauses( mixed $clauses, mixed $query = null ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query || ! $query->get( '_pwmlang_context' ) || $query->get( '_pwmlang_all' ) || $query->get( 'suppress_filters' ) || $this->guard->is_filtering_disabled() || $this->bypasses_language_filter( $query ) ) {
			return $clauses;
		}
		$linked  = $this->types->linked_post_types();
		$queried = $this->queried_types( $query );
		$enabled = null === $queried ? $linked : array_values( array_intersect( $linked, $queried ) );
		if ( array() === $enabled ) {
			return $clauses;
		}
		$active   = (bool) $query->get( '_pwmlang_active_languages' );
		$language = $active ? '' : (string) $query->get( '_pwmlang_language' );
		if ( ! $active ) {
			$this->hierarchical_pages->resolve( $clauses, $query, $language );
		}
		$reject_inactive   = ! $active && (bool) $query->get( '_pwmlang_inactive' ) && ! $query->get( '_pwmlang_admin' ) && ! $this->can_read_exact_object( $query ) && ! ( $query->get( '_pwmlang_can_edit' ) && $query->is_singular() );
		$clauses['where'] .= ' AND ' . $this->context->scoped_predicate( $this->wpdb, $this->wpdb->posts . '.language', $this->wpdb->posts . '.post_type', $enabled, null === $queried || array() !== array_diff( $queried, $enabled ), $active, $language, $reject_inactive, fn( string $type ): bool => $this->backfills->is_backfilling_cached( Linked_Object_Type::post_type( $type ) ) );
		return $clauses;
	}

	private function apply_vars( WP_Query $query, bool $all, ?bool $active_languages, string $language, bool $inactive, bool $can_edit, bool $admin ): void {
		$query->set( '_pwmlang_context', true );
		$query->set( '_pwmlang_all', $all );
		if ( null !== $active_languages ) {
			$query->set( '_pwmlang_active_languages', $active_languages );
		}
		$query->set( '_pwmlang_language', $language );
		$query->set( '_pwmlang_inactive', $inactive );
		$query->set( '_pwmlang_can_edit', $can_edit );
		$query->set( '_pwmlang_admin', $admin );
	}

	private function bypasses_language_filter( WP_Query $query ): bool {
		$post_id = ( ! is_admin() && $query->is_main_query() && $query->is_singular() ) ? $this->exact_post_id( $query ) : 0;
		if ( 0 === $post_id || ( $query->get( '_pwmlang_inactive' ) && ! current_user_can( 'edit_post', $post_id ) ) ) {
			return false;
		}
		return $query->is_preview() ? ( Request_Context::is_valid_preview( $post_id ) && current_user_can( 'edit_post', $post_id ) ) : ( $this->request?->matches_exact_id_path() ?? Request_Context::matches_current_exact_id_path() );
	}

	private function can_read_exact_object( WP_Query $query ): bool {
		$id = $this->exact_post_id( $query );
		if ( 0 < $id ) {
			return current_user_can( 'edit_post', $id );
		}
		$included = array_values( array_filter( array_map( 'absint', (array) $query->get( 'post__in' ) ) ) );
		return 1 === count( $included ) && current_user_can( 'edit_post', $included[0] );
	}

	private function exact_post_id( WP_Query $query ): int {
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			$id = absint( $query->get( $key ) );
			if ( 0 < $id ) {
				return $id;
			}
		}
		return 0;
	}

	/** @return array<int, string>|null */
	private function queried_types( WP_Query $query ): ?array {
		$queried = $query->get( 'post_type' );
		if ( 'any' === $queried ) {
			return null;
		}
		if ( ! empty( $queried ) ) {
			return array_values( array_unique( array_map( 'strval', (array) $queried ) ) );
		}
		$taxonomies = array();
		foreach ( is_object( $query->tax_query ) ? $query->tax_query->queries : array() as $clause ) {
			if ( is_array( $clause ) && is_string( $clause['taxonomy'] ?? null ) ) {
				$taxonomies[] = $clause['taxonomy'];
			}
		}
		$taxonomy = $query->get( 'taxonomy' );
		if ( is_string( $taxonomy ) && '' !== $taxonomy ) {
			$taxonomies[] = $taxonomy;
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $object ) {
			if ( is_string( $object->query_var ) && '' !== $object->query_var && $query->get( $object->query_var ) ) {
				$taxonomies[] = $object->name;
			}
		}
		if ( array() !== $taxonomies ) {
			$taxonomies = array_values( array_unique( $taxonomies ) );
			return array_values( array_filter( get_post_types( array(), 'names' ), static fn( string $type ): bool => array_any( $taxonomies, static fn( string $tax ): bool => is_object_in_taxonomy( $type, $tax ) ) ) );
		}
		if ( $query->is_search() ) {
			return array_values( get_post_types( array( 'exclude_from_search' => false ), 'names' ) );
		}
		foreach ( get_post_types( array(), 'objects' ) as $post_type => $object ) {
			if ( is_string( $object->query_var ) && '' !== $object->query_var && $query->get( $object->query_var ) ) {
				return array( $post_type );
			}
		}
		if ( $query->is_page() || $query->get( 'page_id' ) || $query->get( 'pagename' ) ) {
			return array( 'page' );
		}
		return ( $query->is_attachment() || $query->get( 'attachment_id' ) || $query->get( 'attachment' ) ) ? array( 'attachment' ) : array( 'post' );
	}
}
