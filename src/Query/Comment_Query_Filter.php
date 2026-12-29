<?php
/**
 * Comment query language filtering.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Comment_Query;
use WP_Post;
use WP_Query;
use wpdb;

/** Gives global comment queries isolated language predicates and cache domains. */
final class Comment_Query_Filter implements Hookable {

	public function __construct( private Language_Query_Context $context, private Query_Guard $guard, private wpdb $wpdb, private Content_Mode_Registry $types ) {}

	public function register_hooks(): void {
		add_action( 'pre_get_comments', array( $this, 'prepare_query' ), 1 );
		add_filter( 'comments_clauses', array( $this, 'filter_clauses' ), 10, 2 );
		add_filter( 'comment_feed_where', array( $this, 'filter_feed_where' ), 10, 2 );
	}

	public function prepare_query( mixed $query ): void {
		if ( ! $query instanceof WP_Comment_Query || ! empty( $query->query_vars['suppress_filters'] ) || $this->guard->is_filtering_disabled() ) {
			return;
		}
		$has_value = array_key_exists( 'language', $query->query_vars );
		$rest      = ! empty( $query->query_vars['_pwmlang_rest_request'] ) || wp_is_serving_rest_request();
		$can_edit  = is_user_logged_in() && current_user_can( 'moderate_comments' );
		$context   = $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, $rest, $can_edit );
		$invalid   = ( $has_value && ! is_string( $query->query_vars['language'] ?? null ) ) || 'invalid' === $context->source;
		$code      = $invalid ? '' : ( $context->code ?? '' );
		$all       = ! $invalid && ( $context->all_languages || null === $context->code );
		$linked    = $this->types->linked_post_types();
		$is_admin  = is_admin() && ! $rest && $can_edit;

		$query->query_vars['_pwmlang_context']           = true;
		$query->query_vars['_pwmlang_all']               = $all;
		$query->query_vars['_pwmlang_language']          = $code;
		$query->query_vars['_pwmlang_inactive']          = $invalid || ! $this->context->is_active( $context );
		$query->query_vars['_pwmlang_admin']             = $is_admin;
		$query->query_vars['_pwmlang_linked_post_types'] = $linked;
		$query->query_vars['cache_domain']               = (string) ( $query->query_vars['cache_domain'] ?? 'core' ) . ':pwmlang:' . ( $all ? 'all' : ( '' === $code ? 'invalid' : $code ) ) . ':' . ( $is_admin ? 'admin' : 'public' ) . ':types:' . md5( implode( ',', $linked ) );
	}

	public function filter_clauses( mixed $clauses, mixed $query = null ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Comment_Query ) {
			return $clauses;
		}
		$args   = $query->query_vars;
		$linked = ( ! empty( $args['_pwmlang_context'] ) && empty( $args['_pwmlang_all'] ) && empty( $args['suppress_filters'] ) && ! $this->guard->is_filtering_disabled() ) ? array_values( array_filter( (array) ( $args['_pwmlang_linked_post_types'] ?? array() ), 'is_string' ) ) : array();
		if ( array() === $linked || $this->targets_only_unlinked_types( $args, $linked ) ) {
			return $clauses;
		}
		$language        = (string) ( $args['_pwmlang_language'] ?? '' );
		$predicate       = ( '' === $language || ( ! empty( $args['_pwmlang_inactive'] ) && empty( $args['_pwmlang_admin'] ) ) ) ? '1 = 0' : $this->language_predicate( $language );
		$exact_post_type = $this->exact_post_type( $args );
		if ( null !== $exact_post_type ) {
			if ( in_array( $exact_post_type, $linked, true ) ) {
				$clauses['where'] .= ' AND ' . $predicate;
			}
			return $clauses;
		}
		$post_table = $this->wpdb->posts;
		if ( str_contains( $clauses['join'], 'pwmlang_comment_posts' ) ) {
			$post_table = 'pwmlang_comment_posts';
		} elseif ( ! str_contains( $clauses['join'], 'JOIN ' . $this->wpdb->posts . ' ON' ) ) {
			$post_table       = 'pwmlang_comment_posts';
			$clauses['join'] .= $this->wpdb->prepare( ' LEFT JOIN %i AS %i ON %i.ID = %i.comment_post_ID', $this->wpdb->posts, $post_table, $post_table, $this->wpdb->comments );
		}
		$clauses['where'] .= ' AND (' . $this->wpdb->prepare( '%i.ID IS NULL', $post_table ) . ' OR ' . $this->context->not_in_clause( $this->wpdb, $post_table . '.post_type', $linked ) . ' OR (' . $this->context->in_clause( $this->wpdb, $post_table . '.post_type', $linked ) . ' AND ' . $predicate . '))';
		return $clauses;
	}

	public function filter_feed_where( mixed $where, mixed $query = null ): mixed {
		if ( ! is_string( $where ) || ! $query instanceof WP_Query || $this->guard->is_filtering_disabled() || ! empty( $query->query_vars['suppress_filters'] ) ) {
			return $where;
		}
		$has_value = array_key_exists( 'language', $query->query_vars );
		$context   = ( $has_value && ! is_string( $query->query_vars['language'] ?? null ) ) ? null : $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, false, false );
		$invalid   = null === $context || 'invalid' === $context->source;
		$linked    = ( $invalid || ( ! $context->all_languages && null !== $context->code ) ) ? $this->types->linked_post_types() : array();
		if ( array() === $linked ) {
			return $where;
		}
		$predicate = ( $invalid || ! $this->context->is_active( $context ) ) ? '1 = 0' : $this->language_predicate( $context->code );
		$post      = $query->posts[0] ?? null;
		if ( $query->is_singular() && $post instanceof WP_Post ) {
			return in_array( $post->post_type, $linked, true ) ? $where . ' AND ' . $predicate : $where;
		}
		return $where . ' AND ' . $this->context->mixed_type_clause( $this->wpdb, $this->wpdb->posts . '.post_type', $linked, $predicate );
	}

	/** @param array<string, mixed> $args Query arguments. */
	private function exact_post_type( array $args ): ?string {
		$post_id   = absint( $args['post_id'] ?? 0 );
		$post_ids  = 0 === $post_id ? wp_parse_id_list( $args['post__in'] ?? array() ) : array();
		$post_id   = 0 < $post_id ? $post_id : ( 1 === count( $post_ids ) ? $post_ids[0] : 0 );
		$post_type = 0 < $post_id ? get_post_type( $post_id ) : false;
		return is_string( $post_type ) ? $post_type : null;
	}

	/**
	 * @param array<string, mixed> $args   Query arguments.
	 * @param array<int, string>   $linked Linked post types.
	 */
	private function targets_only_unlinked_types( array $args, array $linked ): bool {
		$raw   = $args['post_type'] ?? array();
		$types = ( empty( $raw ) || 'any' === $raw ) ? array() : array_values( array_filter( array_map( 'strval', is_array( $raw ) ? $raw : explode( ',', (string) $raw ) ) ) );
		return array() !== $types && array() === array_intersect( $types, $linked );
	}

	private function language_predicate( string $language ): string {
		$predicate = $this->context->language_clause( $this->wpdb, $this->wpdb->comments . '.language', $language );
		return $this->context->default_code() === $language ? '(' . $predicate . ' OR ' . $this->wpdb->prepare( '%i.language IS NULL', $this->wpdb->comments ) . ')' : $predicate;
	}
}
