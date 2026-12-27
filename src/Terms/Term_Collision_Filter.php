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

/**
 * Restricts core name and slug collision checks to the active write language.
 */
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

	/**
	 * Keep core's race check for the same language while allowing another language.
	 *
	 * @param mixed $duplicate        Duplicate row found by core.
	 * @param mixed $term             Submitted term name.
	 * @param mixed $taxonomy         Taxonomy slug.
	 * @param mixed $args             Original insert arguments.
	 * @param mixed $term_taxonomy_id Existing term taxonomy ID.
	 */
	public function filter_confidence_check(
		mixed $duplicate,
		mixed $term = '',
		mixed $taxonomy = '',
		mixed $args = array(),
		mixed $term_taxonomy_id = 0
	): mixed {
		unset( $term, $args, $term_taxonomy_id );
		if ( ! is_object( $duplicate ) || ! is_string( $taxonomy ) || ! isset( $duplicate->term_id ) || ! is_numeric( $duplicate->term_id ) ) {
			return $duplicate;
		}
		$language = $this->lifecycle->current_language();
		if ( null === $language || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $duplicate;
		}
		$existing_language = $this->lifecycle->language( (int) $duplicate->term_id );

		return '' !== $existing_language && $this->lifecycle->codes_match( $language, $existing_language )
		? $duplicate
		: null;
	}

	/**
	 * Restrict core existence queries to the active write language.
	 *
	 * @param mixed $args        Core existence-query arguments.
	 * @param mixed $term        Term name, slug, or ID.
	 * @param mixed $taxonomy    Taxonomy slug.
	 * @param mixed $parent_term Parent term ID or empty string.
	 */
	public function scope_exists_query( mixed $args, mixed $term = '', mixed $taxonomy = '', mixed $parent_term = null ): mixed {
		unset( $term, $taxonomy, $parent_term );
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$language = $this->lifecycle->current_language();
		if ( null !== $language ) {
			$args['language']        = $language;
			$args['suppress_filter'] = false;
		}

		return $args;
	}

	/**
	 * Make every core existence/parent query inside a scoped write see that language.
	 */
	public function scope_core_query( mixed $query ): void {
		if ( ! $query instanceof WP_Term_Query ) {
			return;
		}
		$language = $this->lifecycle->current_language();
		$taxonomy = isset( $query->query_vars['taxonomy'] ) ? (array) $query->query_vars['taxonomy'] : array();
		if ( null !== $language && ( empty( $taxonomy ) || ( is_string( $taxonomy[0] ?? null ) && $this->types->is_linked_taxonomy( $taxonomy[0] ) ) ) ) {
			$query->query_vars['language'] = $language;
			$parent                        = $this->lifecycle->current_parent();
			if (
				null !== $parent
				&& (
					! empty( $query->query_vars['slug'] )
					|| ! empty( $query->query_vars['name'] )
				)
			) {
				$query->query_vars['parent'] = $parent;
			}
		}
	}

	/**
	 * Reject the exact taxonomy/parent/language collision before core's global check.
	 *
	 * @param mixed $term     Term name or error.
	 * @param mixed $taxonomy Taxonomy slug.
	 * @param mixed $args     Insert arguments.
	 */
	public function reject_direct_collision( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		$language = $this->lifecycle->current_language();
		if ( ! is_string( $term ) || ! is_string( $taxonomy ) || null === $language || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $term;
		}
		$args   = is_array( $args ) ? $args : array();
		$name   = trim( wp_unslash( $term ) );
		$slug   = sanitize_title( isset( $args['slug'] ) && is_scalar( $args['slug'] ) ? (string) $args['slug'] : $name );
		$parent = isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0;
		$codes  = $this->lifecycle->storage_codes( $language );
		$locked = $this->lifecycle->reserve_insert( $taxonomy, $parent, $language );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$this->lifecycle->cleanup_after_explicit_write(
			function () use ( $taxonomy, $parent, $language ): void {
				$this->lifecycle->release_insert_reservation( $taxonomy, $parent, $language );
			}
		);
		$existing = $this->lifecycle->collision_term_id( 0, $taxonomy, $parent, $codes, $name, $slug );
		if ( 0 < $existing ) {
			$this->lifecycle->release_insert_reservation( $taxonomy, $parent, $language );
			$this->lifecycle->clear_implicit_scope();
			return new WP_Error(
				'term_exists',
				__( 'A term with that name or slug already exists in this language.', 'presswow-multilanguage' ),
				$existing
			);
		}

		return $term;
	}

	/**
	 * Release a reservation when a later pre-insert validator rejects the write.
	 *
	 * @param mixed $term     Filtered term name or error.
	 * @param mixed $taxonomy Taxonomy slug.
	 * @param mixed $args     Insert arguments.
	 */
	public function release_rejected_insert( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		if ( $term instanceof WP_Error && is_string( $taxonomy ) ) {
			$args = is_array( $args ) ? $args : array();
			$this->lifecycle->release_insert_reservation(
				$taxonomy,
				isset( $args['parent'] ) && is_numeric( $args['parent'] ) ? (int) $args['parent'] : 0,
				$this->lifecycle->current_language()
			);
			$this->lifecycle->clear_implicit_scope();
		}

		return $term;
	}

	public function release_all_locks(): void {
		$this->lifecycle->release_all_collision_locks();
	}

	/**
	 * Add a language predicate to collision queries.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 */
	public function scope_collision_query( mixed $clauses, mixed $taxonomies = array(), mixed $args = array() ): mixed {
		unset( $args );
		if ( ! is_array( $clauses ) || ! is_array( $taxonomies ) ) {
			return $clauses;
		}
		$language = $this->lifecycle->current_language();
		if (
			null === $language
			|| ( 1 === count( $taxonomies ) && ( ! is_string( $taxonomies[0] ?? null ) || ! $this->types->is_linked_taxonomy( $taxonomies[0] ) ) )
		) {
			return $clauses;
		}
		$codes            = $this->lifecycle->storage_codes( $language );
		$predicate        = $this->lifecycle->language_predicate( $codes );
		$where            = trim( is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '' );
		$clauses['where'] = '' === $where ? $predicate : $where . ' AND ' . $predicate;

		return $clauses;
	}

	/**
	 * Preserve an identical slug when only another language occupies it.
	 */
	public function restore_cross_language_slug( mixed $slug, mixed $term = null, mixed $original_slug = '' ): mixed {
		if ( ! is_string( $slug ) || ! is_object( $term ) || ! is_string( $original_slug ) ) {
			return $slug;
		}
		$language = $this->lifecycle->current_language();
		$taxonomy = isset( $term->taxonomy ) && is_string( $term->taxonomy ) ? $term->taxonomy : '';
		if ( null === $language || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return $slug;
		}
		$term_id   = isset( $term->term_id ) && is_numeric( $term->term_id ) ? (int) $term->term_id : 0;
		$parent    = isset( $term->parent ) && is_numeric( $term->parent ) ? (int) $term->parent : 0;
		$codes     = $this->lifecycle->storage_codes( $language );
		$collision = $this->lifecycle->has_slug_collision( $term_id, $taxonomy, $parent, $codes, $original_slug );

		return $collision ? $slug : $original_slug;
	}
}
