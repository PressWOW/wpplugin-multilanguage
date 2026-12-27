<?php
/**
 * Term query language filtering.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use WP_Term;
use WP_Term_Query;
use wpdb;

/**
 * Filters enabled taxonomies directly through the terms language column.
 */
final class Term_Query_Filter implements Hookable {

	private wpdb $wpdb;

	private ?Closure $sitemap_authorizer;

	/**
	 * @param (callable(mixed): bool)|null $sitemap_authorizer Internal authorizer for core sitemap queries.
	 */
	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Query_Context $context,
		private Query_Guard $guard,
		wpdb $database,
		private Backfill_Coordination_Repository $backfills,
		private Authoritative_Relationship_Query_Authorization $relationship_query_authorization,
		?callable $sitemap_authorizer = null
	) {
		$this->wpdb               = $database;
		$this->sitemap_authorizer = null === $sitemap_authorizer ? null : Closure::fromCallable( $sitemap_authorizer );
	}

	public function register_hooks(): void {
		add_action( 'pre_get_terms', array( $this, 'prepare_query' ), 1 );
		add_filter( 'terms_clauses', array( $this, 'filter_clauses' ), 10, 3 );
	}

	public function prepare_query( mixed $query ): void {
		if ( ! $query instanceof WP_Term_Query ) {
			return;
		}
		$authoritative = $this->relationship_query_authorization->consume( $query );
		if ( $authoritative ) {
			unset(
				$query->query_vars['_pwmlang_context'],
				$query->query_vars['_pwmlang_all'],
				$query->query_vars['_pwmlang_active_languages'],
				$query->query_vars['_pwmlang_language'],
				$query->query_vars['_pwmlang_inactive'],
				$query->query_vars['_pwmlang_admin']
			);

			return;
		}
		if (
			! empty( $query->query_vars['suppress_filter'] )
			|| ! empty( $query->query_vars['_pwmlang_exact_identity'] )
			|| $this->guard->is_filtering_disabled()
		) {
			return;
		}
		if (
			null !== $this->sitemap_authorizer
			&& ( $this->sitemap_authorizer )( $query->query_vars['_pwmlang_sitemap_active_languages'] ?? null )
		) {
			$query->query_vars['_pwmlang_context']          = true;
			$query->query_vars['_pwmlang_all']              = false;
			$query->query_vars['_pwmlang_active_languages'] = true;
			$query->query_vars['_pwmlang_language']         = implode( ',', $this->context->active_codes() );
			$query->query_vars['_pwmlang_inactive']         = false;
			$query->query_vars['_pwmlang_admin']            = false;
			return;
		}
		$has_value                              = array_key_exists( 'language', $query->query_vars );
		$rest                                   = ! empty( $query->query_vars['_pwmlang_rest_request'] ) || $this->is_rest_request();
		$can_edit                               = $this->can_edit_taxonomies( (array) ( $query->query_vars['taxonomy'] ?? array() ) );
		$context                                = $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, $rest, $can_edit );
		$query->query_vars['_pwmlang_context']  = true;
		$query->query_vars['_pwmlang_all']      = $context->all_languages;
		$query->query_vars['_pwmlang_language'] = $context->code ?? '';
		$query->query_vars['_pwmlang_inactive'] = ! $this->context->is_active( $context );
		$query->query_vars['_pwmlang_admin']    = is_admin() && ! $rest && $can_edit;
	}

	public function filter_clauses( mixed $clauses, mixed $taxonomies = array(), mixed $args = array() ): mixed {
		if (
			! is_array( $clauses )
			|| ! is_array( $taxonomies )
			|| ! is_array( $args )
			|| empty( $args['_pwmlang_context'] )
			|| ! empty( $args['_pwmlang_all'] )
			|| ! empty( $args['suppress_filter'] )
			|| $this->guard->is_filtering_disabled()
		) {
			return $clauses;
		}
		$taxonomies = array_values( array_filter( $taxonomies, 'is_string' ) );

		$global  = empty( $taxonomies );
		$enabled = $global
		? $this->types->linked_taxonomies()
		: array_values( array_intersect( $this->types->linked_taxonomies(), $taxonomies ) );
		if ( empty( $enabled ) ) {
			return $clauses;
		}
		if ( ! empty( $args['_pwmlang_active_languages'] ) ) {
			$codes           = $this->context->active_storage_codes();
			$reject_enabled  = array() === $codes;
			$language_clause = $reject_enabled ? '1 = 0' : $this->in_clause( 't.language', $codes );
			$include_default = ! $reject_enabled && '' !== $this->context->default_code();
		} else {
			$language        = (string) ( $args['_pwmlang_language'] ?? '' );
			$reject_enabled  = '' === $language
			|| (
					! empty( $args['_pwmlang_inactive'] )
					&& empty( $args['_pwmlang_admin'] )
					&& ! $this->can_read_exact_term( $args, $taxonomies )
				);
			$language_clause = $reject_enabled ? '1 = 0' : $this->language_clause( $language );
			$include_default = ! $reject_enabled && $this->is_default( $language );
		}
		if ( $include_default ) {
			$backfilling = array_values(
				array_filter( $enabled, fn( string $taxonomy ): bool => $this->backfills->is_backfilling_cached( Linked_Object_Type::taxonomy( $taxonomy ) ) )
			);
			if ( ! empty( $backfilling ) ) {
				$language_clause = '(' . $language_clause . ' OR (t.language IS NULL AND '
				. $this->in_clause( 'tt.taxonomy', $backfilling ) . '))';
			}
		}

		if ( $global ) {
			$this->append_where(
				$clauses,
				'(' . $this->not_in_clause( 'tt.taxonomy', $enabled )
				. ' OR (' . $this->in_clause( 'tt.taxonomy', $enabled ) . ' AND ' . $language_clause . '))'
			);
		} elseif ( ! empty( array_diff( $taxonomies, $enabled ) ) ) {
			$this->append_where(
				$clauses,
				'(' . $this->not_in_clause( 'tt.taxonomy', $enabled )
				. ' OR (' . $this->in_clause( 'tt.taxonomy', $enabled ) . ' AND ' . $language_clause . '))'
			);
		} else {
			$this->append_where( $clauses, $language_clause );
		}

		return $clauses;
	}

	private function language_clause( string $language ): string {
		$codes = $this->context->storage_codes( $language );
		if ( 1 === count( $codes ) ) {
			return $this->wpdb->prepare( 't.language = %s', $codes[0] );
		}

		return $this->in_clause( 't.language', $codes );
	}

	private function is_default( string $language ): bool {
		return $this->context->default_code() === $language;
	}

	/**
	 * Permit a single inactive term only through its object capability.
	 *
	 * @param array<string, mixed> $args       Query arguments.
	 * @param array<int, string>   $taxonomies Queried taxonomies.
	 */
	private function can_read_exact_term( array $args, array $taxonomies ): bool {
		$include = array_values( array_filter( array_map( 'absint', (array) ( $args['include'] ?? array() ) ) ) );
		if ( ! is_user_logged_in() || 1 !== count( $include ) || 1 !== count( $taxonomies ) ) {
			return false;
		}
		$term = get_term( $include[0], $taxonomies[0] );

		return $term instanceof WP_Term
		&& $taxonomies[0] === $term->taxonomy
		&& current_user_can( 'edit_term', $term->term_id );
	}

	/**
	 * Require every relevant taxonomy's editing capability.
	 *
	 * @param array<int, string> $taxonomies Taxonomies, or empty for the global set.
	 */
	private function can_edit_taxonomies( array $taxonomies ): bool {
		$taxonomies = empty( $taxonomies ) ? $this->types->linked_taxonomies() : $taxonomies;
		$taxonomies = array_values( array_intersect( $taxonomies, $this->types->linked_taxonomies() ) );
		if ( empty( $taxonomies ) || ! is_user_logged_in() ) {
			return false;
		}
		foreach ( $taxonomies as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( false === $object || ! current_user_can( $object->cap->edit_terms ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, string> $values Values.
	 */
	private function in_clause( string $column, array $values ): string {
		$identifier = $this->qualified_identifier( $column );
		$values     = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $identifier . ' IN (' . implode( ', ', $values ) . ')';
	}

	/**
	 * @param array<int, string> $values Values.
	 */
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

	/**
	 * Append a predicate to WordPress's clause fragment, including empty global queries.
	 *
	 * @param array<string, string> $clauses Clauses, by reference.
	 */
	private function append_where( array &$clauses, string $predicate ): void {
		$where            = trim( $clauses['where'] ?? '' );
		$clauses['where'] = '' === $where ? $predicate : $where . ' AND ' . $predicate;
	}

	private function is_rest_request(): bool {
		return function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
	}
}
