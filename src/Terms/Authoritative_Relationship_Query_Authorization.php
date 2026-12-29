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

final class Authoritative_Relationship_Query_Authorization {

	private static ?string $taxonomy_file = null;

	/** @var WeakMap<object, array{0: array<int, int>, 1: array<int, string>}> */
	private WeakMap $tokens;

	public function __construct() {
		$this->tokens = new WeakMap();
	}

	/**
	 * @param array<string, mixed> $args
	 * @param array<int, int>      $object_ids
	 * @param array<int, string>   $taxonomies
	 * @return array<string, mixed>
	 */
	public function authorize( array $args, array $object_ids, array $taxonomies ): array {
		$shape = self::shape( $object_ids, $taxonomies );
		$this->match_outstanding( $shape, true );
		$token                                        = new stdClass();
		$this->tokens[ $token ]                       = $shape;
		$args['_pwmlang_authoritative_relationships'] = $token;
		return $args;
	}

	/**
	 * @param array<string, mixed> $args
	 * @param array<int, int>      $object_ids
	 * @param array<int, string>   $taxonomies
	 * @return array<string, mixed>
	 */
	public function authorize_core_read( array $args, array $object_ids, array $taxonomies ): array {
		$shape = self::shape( $object_ids, $taxonomies );
		return $this->match_outstanding( $shape, false ) && ! $this->has_direct_core_relationship_read()
		? $args
		: $this->authorize( $args, $shape[0], $shape[1] );
	}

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
		return self::shape( (array) ( $query->query_vars['object_ids'] ?? array() ), (array) ( $query->query_vars['taxonomy'] ?? array() ) ) === $shape
		&& 'tt_ids' === ( $query->query_vars['fields'] ?? null )
		&& 'none' === ( $query->query_vars['orderby'] ?? null )
		&& false === ( $query->query_vars['update_term_meta_cache'] ?? null );
	}

	/** @param array<int, array<string, mixed>>|null $trace */
	public function has_direct_core_relationship_read( ?array $trace = null ): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Core exposes no pre-assignment hook before this boundary.
		$trace ??= debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );
		foreach ( $trace as $index => $frame ) {
			if ( 'wp_get_object_terms' === ( $frame['function'] ?? null ) ) {
				return self::is_frame( $frame, 'wp_get_object_terms', true ) && isset( $trace[ $index + 1 ] ) && self::is_frame( $trace[ $index + 1 ], 'wp_set_object_terms' );
			}
		}
		return false;
	}

	/**
	 * @param array<int, mixed> $object_ids
	 * @param array<int, mixed> $taxonomies
	 * @return array{0: array<int, int>, 1: array<int, string>}
	 */
	private static function shape( array $object_ids, array $taxonomies ): array {
		return array( array_values( array_map( 'absint', $object_ids ) ), array_values( array_map( 'strval', $taxonomies ) ) );
	}

	/** @param array{0: array<int, int>, 1: array<int, string>} $target */
	private function match_outstanding( array $target, bool $revoke ): bool {
		foreach ( $this->tokens as $token => $shape ) {
			if ( $shape === $target ) {
				if ( ! $revoke ) {
					return true;
				}
				unset( $this->tokens[ $token ] );
			}
		}
		return false;
	}

	private function has_direct_core_stack(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Core exposes no query identity hook before this boundary.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 24 );
		foreach ( $trace as $index => $frame ) {
			if ( WP_Term_Query::class === ( $frame['class'] ?? '' ) && 'get_terms' === $frame['function'] ) {
				return isset( $trace[ $index + 4 ] )
				&& WP_Term_Query::class === ( $trace[ $index + 1 ]['class'] ?? '' ) && 'query' === $trace[ $index + 1 ]['function']
				&& self::is_frame( $trace[ $index + 2 ], 'get_terms', true )
				&& self::is_frame( $trace[ $index + 3 ], 'wp_get_object_terms', true )
				&& self::is_frame( $trace[ $index + 4 ], 'wp_set_object_terms' );
			}
		}
		return false;
	}

	/** @param array<string, mixed> $frame */
	private static function is_frame( array $frame, string $expected, bool $core_taxonomy = false ): bool {
		if ( ( $frame['function'] ?? null ) !== $expected || array_key_exists( 'class', $frame ) || array_key_exists( 'type', $frame ) ) {
			return false;
		}
		self::$taxonomy_file ??= wp_normalize_path( ABSPATH . 'wp-includes/taxonomy.php' );
		return ! $core_taxonomy || wp_normalize_path( (string) ( $frame['file'] ?? '' ) ) === self::$taxonomy_file;
	}
}
