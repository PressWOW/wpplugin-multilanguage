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
use WP_Query;
use wpdb;

/**
 * Gives global comment queries isolated language predicates and cache domains.
 */
final class Comment_Query_Filter implements Hookable {

	private wpdb $wpdb;

	private Content_Mode_Registry $types;

	public function __construct(
		private Language_Query_Context $context,
		private Query_Guard $guard,
		wpdb $database,
		Content_Mode_Registry $types
	) {
		$this->wpdb  = $database;
		$this->types = $types;
	}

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
		$rest      = ! empty( $query->query_vars['_pwmlang_rest_request'] ) || $this->is_rest_request();
		$can_edit  = is_user_logged_in() && current_user_can( 'moderate_comments' );
		$context   = $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, $rest, $can_edit );
		$invalid   = ( $has_value && ! is_string( $query->query_vars['language'] ?? null ) ) || 'invalid' === $context->source;
		$code      = $invalid ? '' : ( $context->code ?? '' );
		$all       = ! $invalid && ( $context->all_languages || null === $context->code );

		$query->query_vars['_pwmlang_context']  = true;
		$query->query_vars['_pwmlang_all']      = $all;
		$query->query_vars['_pwmlang_language'] = $code;
		$query->query_vars['_pwmlang_inactive'] = $invalid || ! $this->context->is_active( $context );
		$query->query_vars['_pwmlang_admin']    = is_admin() && ! $rest && $can_edit;
		$linked                                 = $this->types->linked_post_types();
		$query->query_vars['_pwmlang_linked_post_types'] = $linked;
		$cache_language                                  = $all ? 'all' : ( '' === $code ? 'invalid' : $code );
		$cache_scope                                     = $query->query_vars['_pwmlang_admin'] ? 'admin' : 'public';
		$cache_domain                                    = (string) ( $query->query_vars['cache_domain'] ?? 'core' );
		$mode_signature                                  = md5( implode( ',', $linked ) );
		$query->query_vars['cache_domain']               = $cache_domain . ':pwmlang:' . $cache_language . ':' . $cache_scope . ':types:' . $mode_signature;
	}

	public function filter_clauses( mixed $clauses, mixed $query = null ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Comment_Query ) {
			return $clauses;
		}
		$args = $query->query_vars;
		if (
			empty( $args['_pwmlang_context'] )
			|| ! empty( $args['_pwmlang_all'] )
			|| ! empty( $args['suppress_filters'] )
			|| $this->guard->is_filtering_disabled()
		) {
			return $clauses;
		}

		$language = (string) ( $args['_pwmlang_language'] ?? '' );
		$linked   = array_values(
			array_filter(
				(array) ( $args['_pwmlang_linked_post_types'] ?? array() ),
				'is_string'
			)
		);
		if ( empty( $linked ) || $this->query_targets_only_unlinked_types( $args, $linked ) ) {
			return $clauses;
		}

		$language_predicate = (
			'' === $language
			|| ( ! empty( $args['_pwmlang_inactive'] ) && empty( $args['_pwmlang_admin'] ) )
		)
		? '1 = 0'
		: $this->language_predicate( $language );

		$exact_post_type = $this->exact_post_type( $args );
		if ( null !== $exact_post_type ) {
			if ( in_array( $exact_post_type, $linked, true ) ) {
				$clauses['where'] .= ' AND ' . $language_predicate;
			}

			return $clauses;
		}

		$post_table = $this->wpdb->posts;
		if ( str_contains( $clauses['join'], 'pwmlang_comment_posts' ) ) {
			$post_table = 'pwmlang_comment_posts';
		} elseif ( ! str_contains( $clauses['join'], 'JOIN ' . $this->wpdb->posts . ' ON' ) ) {
			$post_table       = 'pwmlang_comment_posts';
			$clauses['join'] .= $this->wpdb->prepare(
				' LEFT JOIN %i AS %i ON %i.ID = %i.comment_post_ID',
				$this->wpdb->posts,
				$post_table,
				$post_table,
				$this->wpdb->comments
			);
		}
		$clauses['where'] .= ' AND ('
		. $this->wpdb->prepare( '%i.ID IS NULL', $post_table )
		. ' OR ' . $this->not_in_clause( $post_table . '.post_type', $linked )
		. ' OR (' . $this->in_clause( $post_table . '.post_type', $linked ) . ' AND ' . $language_predicate . '))';

		return $clauses;
	}

	/**
	 * Filter core's raw-SQL global and singular comment feed queries.
	 */
	public function filter_feed_where( mixed $where, mixed $query = null ): mixed {
		if ( ! is_string( $where ) || ! $query instanceof WP_Query || $this->guard->is_filtering_disabled() || ! empty( $query->query_vars['suppress_filters'] ) ) {
			return $where;
		}

		$has_value = array_key_exists( 'language', $query->query_vars );
		if ( $has_value && ! is_string( $query->query_vars['language'] ?? null ) ) {
			$context = null;
		} else {
			$context = $this->context->resolve( $has_value, $query->query_vars['language'] ?? null, false, false );
		}
		$invalid = null === $context || 'invalid' === $context->source;
		if ( ! $invalid && ( $context->all_languages || null === $context->code ) ) {
			return $where;
		}
		if ( $invalid || ! $this->context->is_active( $context ) ) {
			$language_predicate = '1 = 0';
		} else {
			$language_predicate = $this->language_predicate( $context->code );
		}

		$linked = $this->types->linked_post_types();
		if ( empty( $linked ) ) {
			return $where;
		}

		$post = $query->posts[0] ?? null;
		if ( $query->is_singular() && $post instanceof \WP_Post ) {
			return in_array( $post->post_type, $linked, true )
			? $where . ' AND ' . $language_predicate
			: $where;
		}

		return $where . ' AND ('
		. $this->not_in_clause( $this->wpdb->posts . '.post_type', $linked )
		. ' OR (' . $this->in_clause( $this->wpdb->posts . '.post_type', $linked )
		. ' AND ' . $language_predicate . '))';
	}

	/**
	 * Return one exact post type without scanning a result set.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 */
	private function exact_post_type( array $args ): ?string {
		$post_id = absint( $args['post_id'] ?? 0 );
		if ( 0 === $post_id ) {
			$post_ids = wp_parse_id_list( $args['post__in'] ?? array() );
			$post_id  = 1 === count( $post_ids ) ? $post_ids[0] : 0;
		}
		if ( 0 === $post_id ) {
			return null;
		}

		$post_type = get_post_type( $post_id );

		return is_string( $post_type ) ? $post_type : null;
	}

	/**
	 * Whether an explicit post-type query contains no linked type.
	 *
	 * @param array<string, mixed> $args   Query arguments.
	 * @param array<int, string>   $linked Linked post types.
	 */
	private function query_targets_only_unlinked_types( array $args, array $linked ): bool {
		$post_types = $args['post_type'] ?? array();
		if ( empty( $post_types ) || 'any' === $post_types ) {
			return false;
		}
		$post_types = is_array( $post_types ) ? $post_types : explode( ',', (string) $post_types );
		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );

		return ! empty( $post_types ) && empty( array_intersect( $post_types, $linked ) );
	}

	private function language_predicate( string $language ): string {
		$codes = $this->context->storage_codes( $language );
		if ( 1 === count( $codes ) ) {
			$predicate = $this->wpdb->prepare( '%i.language = %s', $this->wpdb->comments, $codes[0] );
		} else {
			$values    = array_map( fn( string $code ): string => $this->wpdb->prepare( '%s', $code ), $codes );
			$predicate = $this->wpdb->prepare( '%i.language', $this->wpdb->comments ) . ' IN (' . implode( ', ', $values ) . ')';
		}
		if ( $this->is_default( $language ) ) {
			$predicate = '(' . $predicate . ' OR ' . $this->wpdb->prepare( '%i.language IS NULL', $this->wpdb->comments ) . ')';
		}

		return $predicate;
	}

	private function is_default( string $language ): bool {
		return $this->context->default_code() === $language;
	}

	/**
	 * @param array<int, string> $values Values.
	 */
	private function in_clause( string $column, array $values ): string {
		$column = $this->qualified_identifier( $column );
		$values = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $column . ' IN (' . implode( ', ', $values ) . ')';
	}

	/**
	 * @param array<int, string> $values Values.
	 */
	private function not_in_clause( string $column, array $values ): string {
		$column = $this->qualified_identifier( $column );
		$values = array_map( fn( string $value ): string => $this->wpdb->prepare( '%s', $value ), $values );

		return $column . ' NOT IN (' . implode( ', ', $values ) . ')';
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
