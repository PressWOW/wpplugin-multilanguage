<?php
/**
 * Authorizes WordPress's exact direct old-relationship query.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use stdClass;
use WeakMap;
use WP_Term_Query;

/** Shares an unforgeable, query-local capability between assignment and query adapters. */
final class Authoritative_Relationship_Query_Authorization {

	/**
	 * @var WeakMap<object,array{object_ids:array<int,int>,taxonomies:array<int,string>}>
	 */
	private WeakMap $tokens;

	public function __construct() {
		$this->tokens = new WeakMap();
	}

	/**
	 * @param array<string,mixed> $args Query arguments.
	 * @param array<int,int>      $object_ids Object IDs.
	 * @param array<int,string>   $taxonomies Taxonomies.
	 * @return array<string,mixed>
	 */
	public function authorize( array $args, array $object_ids, array $taxonomies ): array {
		$object_ids = array_values( array_map( 'absint', $object_ids ) );
		$taxonomies = array_values( array_map( 'strval', $taxonomies ) );
		$this->invalidate_outstanding( $object_ids, $taxonomies );
		$token = new stdClass();

		$this->tokens[ $token ] = array(
			'object_ids' => $object_ids,
			'taxonomies' => $taxonomies,
		);

		$args['_pwmlang_authoritative_relationships'] = $token;

		return $args;
	}

	/**
	 * Revoke a retained token before a later core read can substitute it.
	 *
	 * @param array<int,int>    $object_ids Object IDs.
	 * @param array<int,string> $taxonomies Taxonomies.
	 */
	private function invalidate_outstanding( array $object_ids, array $taxonomies ): void {
		foreach ( $this->tokens as $token => $shape ) {
			if ( $shape['object_ids'] === $object_ids && $shape['taxonomies'] === $taxonomies ) {
				unset( $this->tokens[ $token ] );
			}
		}
	}

	/** Consume authority before any later pre_get_terms callback can observe it. */
	public function consume( WP_Term_Query $query ): bool {
		$token = $query->query_vars['_pwmlang_authoritative_relationships'] ?? null;
		if ( ! is_object( $token ) ) {
			unset( $query->query_vars['_pwmlang_authoritative_relationships'] );

			return false;
		}
		if ( ! isset( $this->tokens[ $token ] ) ) {
			return false;
		}
		unset( $query->query_vars['_pwmlang_authoritative_relationships'] );
		if ( ! $this->has_direct_core_stack() ) {
			return false;
		}
		$shape = $this->tokens[ $token ];
		unset( $this->tokens[ $token ] );

		return $this->matches( $query, $shape );
	}

	/**
	 * @param array{object_ids:array<int,int>,taxonomies:array<int,string>} $shape Authorized query shape.
	 */
	private function matches( WP_Term_Query $query, array $shape ): bool {
		$object_ids = array_values( array_map( 'absint', (array) ( $query->query_vars['object_ids'] ?? array() ) ) );
		$taxonomies = array_values( array_map( 'strval', (array) ( $query->query_vars['taxonomy'] ?? array() ) ) );

		return $shape['object_ids'] === $object_ids
		&& $shape['taxonomies'] === $taxonomies
		&& 'tt_ids' === ( $query->query_vars['fields'] ?? null )
		&& 'none' === ( $query->query_vars['orderby'] ?? null )
		&& false === ( $query->query_vars['update_term_meta_cache'] ?? null );
	}

	/** Require the exact direct WordPress construction path, with no nested callback frame. */
	private function has_direct_core_stack(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Core exposes no query identity hook before this boundary.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 24 );
		foreach ( $trace as $index => $frame ) {
			if ( WP_Term_Query::class !== ( $frame['class'] ?? '' ) || 'get_terms' !== $frame['function'] ) {
				continue;
			}
			if ( ! isset( $trace[ $index + 4 ] ) ) {
				return false;
			}

			return WP_Term_Query::class === ( $trace[ $index + 1 ]['class'] ?? '' )
			&& 'query' === $trace[ $index + 1 ]['function']
			&& $this->is_global_core_taxonomy_frame( $trace[ $index + 2 ], 'get_terms' )
			&& $this->is_global_core_taxonomy_frame( $trace[ $index + 3 ], 'wp_get_object_terms' )
			&& $this->is_global_function_frame( $trace[ $index + 4 ], 'wp_set_object_terms' );
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $frame Backtrace frame.
	 */
	private function is_global_core_taxonomy_frame( array $frame, string $expected_function ): bool {
		return $this->is_global_function_frame( $frame, $expected_function )
		&& wp_normalize_path( (string) ( $frame['file'] ?? '' ) ) === wp_normalize_path( ABSPATH . 'wp-includes/taxonomy.php' );
	}

	/**
	 * @param array<string,mixed> $frame Backtrace frame.
	 */
	private function is_global_function_frame( array $frame, string $expected_function ): bool {
		return ( $frame['function'] ?? null ) === $expected_function
		&& ! array_key_exists( 'class', $frame )
		&& ! array_key_exists( 'type', $frame );
	}
}
