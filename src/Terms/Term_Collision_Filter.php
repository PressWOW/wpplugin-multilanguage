<?php
/**
 * Language-aware term uniqueness.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Error;
use WP_Term_Query;

final class Term_Collision_Filter implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Language_Hooks $lifecycle
	) {}

	public function register_hooks(): void {
		add_action( 'pre_get_terms', array( $this, 'scope_core_query' ), 0 );
		add_filter( 'pre_insert_term', array( $this, 'reject_direct_collision' ), PHP_INT_MIN + 1, 3 );
		add_filter( 'pre_insert_term', array( $this, 'release_rejected_insert' ), PHP_INT_MAX, 3 );
		add_filter( 'term_exists_default_query_args', array( $this, 'scope_exists_query' ), 10, 4 );
		add_filter( 'wp_insert_term_duplicate_term_check', array( $this, 'filter_confidence_check' ), 10, 5 );
		add_filter( 'terms_clauses', array( $this, 'scope_collision_query' ), 1, 3 );
		add_filter( 'wp_unique_term_slug', array( $this, 'restore_cross_language_slug' ), PHP_INT_MAX, 3 );
		add_action( 'shutdown', array( $this, 'release_all_locks' ), PHP_INT_MAX );
	}

	public function filter_confidence_check( mixed $duplicate, mixed $term = '', mixed $taxonomy = '', mixed $args = array(), mixed $term_taxonomy_id = 0 ): mixed {
		unset( $term, $args, $term_taxonomy_id );
		$language = is_object( $duplicate ) && is_string( $taxonomy ) && isset( $duplicate->term_id ) && is_numeric( $duplicate->term_id ) && $this->types->is_linked_taxonomy( $taxonomy ) ? $this->lifecycle->current_language() : null;
		return null === $language || $this->lifecycle->term_matches_language( (int) $duplicate->term_id, $language ) ? $duplicate : null;
	}

	public function scope_exists_query( mixed $args, mixed $term = '', mixed $taxonomy = '', mixed $parent_term = null ): mixed {
		unset( $term, $taxonomy, $parent_term );
		$language = is_array( $args ) ? $this->lifecycle->current_language() : null;
		if ( null !== $language ) {
			$args['language']        = $language;
			$args['suppress_filter'] = false;
		}
		return $args;
	}

	public function scope_core_query( mixed $query ): void {
		$scope = $query instanceof WP_Term_Query ? $this->lifecycle->active_write_scope() : null;
		if ( null === $scope ) {
			return;
		}
		$taxonomy = isset( $query->query_vars['taxonomy'] ) ? (array) $query->query_vars['taxonomy'] : array();
		if ( array() !== $taxonomy && ( ! is_string( $taxonomy[0] ?? null ) || ! $this->types->is_linked_taxonomy( $taxonomy[0] ) ) ) {
			return;
		}
		$query->query_vars['language'] = $scope[0];
		if ( null !== $scope[1] && ( ! empty( $query->query_vars['slug'] ) || ! empty( $query->query_vars['name'] ) ) ) {
			$query->query_vars['parent'] = $scope[1];
		}
	}

	public function reject_direct_collision( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		$language = $this->lifecycle->current_language();
		if ( ! is_string( $term ) || ! is_string( $taxonomy ) || null === $language || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $term;
		}
		$args   = is_array( $args ) ? $args : array();
		$name   = trim( wp_unslash( $term ) );
		$slug   = sanitize_title( isset( $args['slug'] ) && is_scalar( $args['slug'] ) ? (string) $args['slug'] : $name );
		$parent = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$locked = $this->lifecycle->reserve_insert( $taxonomy, $parent, $language );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$this->lifecycle->cleanup_after_explicit_write( fn() => $this->lifecycle->release_insert_reservation( $taxonomy, $parent, $language ) );
		$existing = $this->lifecycle->collision_term_id( 0, $taxonomy, $parent, $language, $slug, $name );
		if ( 0 < $existing ) {
			$this->lifecycle->release_insert_reservation( $taxonomy, $parent, $language );
			$this->lifecycle->clear_implicit_scope();
			return new WP_Error( 'term_exists', __( 'A term with that name or slug already exists in this language.', 'presswow-multilanguage' ), $existing );
		}
		return $term;
	}

	public function release_rejected_insert( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		if ( $term instanceof WP_Error && is_string( $taxonomy ) ) {
			$parent = is_array( $args ) && isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
			$this->lifecycle->release_insert_reservation( $taxonomy, $parent, $this->lifecycle->current_language() );
			$this->lifecycle->clear_implicit_scope();
		}
		return $term;
	}

	public function release_all_locks(): void {
		$this->lifecycle->release_all_collision_locks();
	}

	public function scope_collision_query( mixed $clauses, mixed $taxonomies = array(), mixed $args = array() ): mixed {
		unset( $args );
		$language = is_array( $clauses ) && is_array( $taxonomies ) ? $this->lifecycle->current_language() : null;
		if ( null === $language || ( 1 === count( $taxonomies ) && ( ! is_string( $taxonomies[0] ?? null ) || ! $this->types->is_linked_taxonomy( $taxonomies[0] ) ) ) ) {
			return $clauses;
		}
		$predicate        = $this->lifecycle->language_predicate( $language );
		$where            = trim( is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '' );
		$clauses['where'] = '' === $where ? $predicate : $where . ' AND ' . $predicate;
		return $clauses;
	}

	public function restore_cross_language_slug( mixed $slug, mixed $term = null, mixed $original_slug = '' ): mixed {
		$language = is_string( $slug ) && is_object( $term ) && is_string( $original_slug ) ? $this->lifecycle->current_language() : null;
		$taxonomy = is_object( $term ) && isset( $term->taxonomy ) && is_string( $term->taxonomy ) ? $term->taxonomy : '';
		if ( null === $language || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $slug;
		}
		$term_id = isset( $term->term_id ) && is_numeric( $term->term_id ) ? (int) $term->term_id : 0;
		$parent  = isset( $term->parent ) && is_numeric( $term->parent ) ? (int) $term->parent : 0;
		return 0 < $this->lifecycle->collision_term_id( $term_id, $taxonomy, $parent, $language, $original_slug ) ? $slug : $original_slug;
	}
}
