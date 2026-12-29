<?php
/**
 * Term query language filtering.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use Closure;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use WP_Post;
use WP_Term;
use WP_Term_Query;
use wpdb;

/** Filters enabled taxonomies directly through the terms language column. */
final class Term_Query_Filter implements Hookable {

	/** @var (Closure(mixed): bool)|null */
	private ?Closure $sitemap_authorizer;

	/** @param (callable(mixed): bool)|null $sitemap_authorizer Internal authorizer for core sitemap queries. */
	public function __construct( private Content_Mode_Registry $types, private Language_Query_Context $context, private Query_Guard $guard, private wpdb $wpdb, private Backfill_Coordination_Repository $backfills, private Authoritative_Relationship_Query_Authorization $relationship_query_authorization, ?callable $sitemap_authorizer = null ) {
		$this->sitemap_authorizer = null === $sitemap_authorizer ? null : $sitemap_authorizer( ... );
	}

	public function register_hooks(): void {
		add_action( 'pre_get_terms', array( $this, 'prepare_query' ), 1 );
		add_filter( 'terms_clauses', array( $this, 'filter_clauses' ), 10, 3 );
	}

	public function prepare_query( mixed $query ): void {
		if ( ! $query instanceof WP_Term_Query ) {
			return;
		}
		if ( $this->relationship_query_authorization->consume( $query ) ) {
			unset( $query->query_vars['_pwmlang_context'], $query->query_vars['_pwmlang_all'], $query->query_vars['_pwmlang_active_languages'], $query->query_vars['_pwmlang_language'], $query->query_vars['_pwmlang_inactive'], $query->query_vars['_pwmlang_admin'] );
			return;
		}
		if ( ! empty( $query->query_vars['suppress_filter'] ) || ! empty( $query->query_vars['_pwmlang_exact_identity'] ) || $this->guard->is_filtering_disabled() ) {
			return;
		}
		if ( null !== $this->sitemap_authorizer && ( $this->sitemap_authorizer )( $query->query_vars['_pwmlang_sitemap_active_languages'] ?? null ) ) {
			$this->apply_vars( $query, false, true, implode( ',', $this->context->active_codes() ), false, false );
			return;
		}
		$has_value = array_key_exists( 'language', $query->query_vars );
		$rest      = ! empty( $query->query_vars['_pwmlang_rest_request'] ) || wp_is_serving_rest_request();
		$can_edit  = $this->context->can_edit_all( $this->types->linked_taxonomies(), array_values( array_filter( (array) ( $query->query_vars['taxonomy'] ?? array() ), 'is_string' ) ), true );
		if ( $rest && ! $has_value && empty( $query->query_vars['_pwmlang_rest_request'] ) && $this->apply_rest_object_scope( $query, $can_edit ) ) {
			return;
		}
		$ctx = $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, $rest, $can_edit );
		$this->apply_vars( $query, $ctx->all_languages, null, $ctx->code ?? '', ! $this->context->is_active( $ctx ), is_admin() && ! $rest && $can_edit );
	}

	public function filter_clauses( mixed $clauses, mixed $taxonomies = array(), mixed $args = array() ): mixed {
		if ( ! is_array( $clauses ) || ! is_array( $taxonomies ) || ! is_array( $args ) || empty( $args['_pwmlang_context'] ) || ! empty( $args['_pwmlang_all'] ) || ! empty( $args['suppress_filter'] ) || $this->guard->is_filtering_disabled() ) {
			return $clauses;
		}
		$taxonomies = array_values( array_filter( $taxonomies, 'is_string' ) );
		$global     = array() === $taxonomies;
		$linked     = $this->types->linked_taxonomies();
		$enabled    = $global ? $linked : array_values( array_intersect( $linked, $taxonomies ) );
		if ( array() === $enabled ) {
			return $clauses;
		}
		$active           = ! empty( $args['_pwmlang_active_languages'] );
		$reject_inactive  = ! $active && ! empty( $args['_pwmlang_inactive'] ) && empty( $args['_pwmlang_admin'] ) && ! $this->can_read_exact_term( $args, $taxonomies );
		$predicate        = $this->context->scoped_predicate( $this->wpdb, 't.language', 'tt.taxonomy', $enabled, $global || array() !== array_diff( $taxonomies, $enabled ), $active, $active ? '' : (string) ( $args['_pwmlang_language'] ?? '' ), $reject_inactive, fn( string $taxonomy ): bool => $this->backfills->is_backfilling_cached( Linked_Object_Type::taxonomy( $taxonomy ) ) );
		$where            = trim( $clauses['where'] ?? '' );
		$clauses['where'] = '' === $where ? $predicate : $where . ' AND ' . $predicate;
		return $clauses;
	}

	private function apply_vars( WP_Term_Query $query, bool $all, ?bool $active_languages, string $language, bool $inactive, bool $admin ): void {
		$query->query_vars['_pwmlang_context'] = true;
		$query->query_vars['_pwmlang_all']     = $all;
		if ( null !== $active_languages ) {
			$query->query_vars['_pwmlang_active_languages'] = $active_languages;
		}
		$query->query_vars['_pwmlang_language'] = $language;
		$query->query_vars['_pwmlang_inactive'] = $inactive;
		$query->query_vars['_pwmlang_admin']    = $admin;
	}

	/**
	 * @param array<string, mixed> $args       Query arguments.
	 * @param array<int, string>   $taxonomies Queried taxonomies.
	 */
	private function can_read_exact_term( array $args, array $taxonomies ): bool {
		$include = array_values( array_filter( array_map( 'absint', (array) ( $args['include'] ?? array() ) ) ) );
		$term    = ( is_user_logged_in() && 1 === count( $include ) && 1 === count( $taxonomies ) ) ? get_term( $include[0], $taxonomies[0] ) : null;
		return $term instanceof WP_Term && $taxonomies[0] === $term->taxonomy && current_user_can( 'edit_term', $term->term_id );
	}

	private function apply_rest_object_scope( WP_Term_Query $query, bool $can_edit ): bool {
		$object_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $query->query_vars['object_ids'] ?? null ) ) ) ) );
		if ( array() === $object_ids ) {
			return false;
		}
		$languages = array();
		$missing   = array();
		foreach ( $object_ids as $object_id ) {
			$post = get_post( $object_id );
			if ( ! $post instanceof WP_Post || ! $this->types->is_linked_post_type( $post->post_type ) ) {
				return false;
			}
			$raw = get_object_vars( $post )['language'] ?? null;
			if ( is_string( $raw ) && 1 === preg_match( '/^[a-z]{2}$/D', $raw ) ) {
				$languages[ $object_id ] = $raw;
			} else {
				$missing[] = $object_id;
			}
		}
		if ( array() !== $missing ) {
			$languages += array_filter( ( new Post_Language_Reader( $this->wpdb ) )->languages( $missing ), static fn( string $code ): bool => '' !== $code );
		}
		$resolved = array();
		foreach ( array_unique( $languages ) as $code ) {
			$candidate = $this->context->resolve( true, $code, true, $can_edit );
			if ( null !== $candidate->code && '' !== $candidate->code ) {
				$resolved[ $candidate->code ] = $candidate;
			}
		}
		if ( array() === $resolved ) {
			return false;
		}
		$can_edit_objects = is_user_logged_in() && array_all( $object_ids, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) );
		if ( 1 === count( $resolved ) ) {
			$context  = reset( $resolved );
			$inactive = ! $this->context->is_active( $context );
			$this->apply_vars( $query, false, false, $context->code ?? '', $inactive, $inactive && $can_edit_objects );
		} elseif ( array_all( $resolved, $this->context->is_active( ... ) ) ) {
			$this->apply_vars( $query, false, true, implode( ',', $this->context->active_codes() ), false, false );
		} elseif ( $can_edit_objects ) {
			$this->apply_vars( $query, true, false, '', false, true );
		} else {
			return false;
		}
		return true;
	}
}
