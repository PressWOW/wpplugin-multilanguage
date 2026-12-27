<?php
/**
 * Language-aware hierarchical page resolution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use WP_Post;
use WP_Query;
use wpdb;

/**
 * Replaces WordPress's preliminary page-path ID with the language-owned page.
 */
final class Hierarchical_Page_Resolver {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Query_Context $context,
		private wpdb $wpdb
	) {}

	/**
	 * @param array<string, string> $clauses SQL clauses.
	 */
	public function resolve( array &$clauses, WP_Query $query, string $language ): void {
		$pagename = $query->query['pagename'] ?? $query->get( 'pagename' );
		if (
			is_admin()
			|| ! $this->types->is_linked_post_type( 'page' )
			|| ! is_string( $pagename )
		) {
			return;
		}
		$path = trim( $pagename, '/' );
		if ( '' === $path ) {
			return;
		}
		$table      = preg_quote( $this->wpdb->posts, '/' );
		$current_id = absint( $query->get( 'page_id' ) );
		if (
			0 === $current_id
			&& 1 === preg_match( '/\b' . $table . '\.ID\s*=\s*[\'\"]?(\d+)[\'\"]?/', $clauses['where'], $matches )
		) {
			$current_id = absint( $matches[1] );
		}
		if ( 0 === $current_id ) {
			return;
		}
		$current_language_sql = $this->wpdb->prepare(
			'SELECT language FROM %i WHERE ID = %d',
			$this->wpdb->posts,
			$current_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$current_language = (string) $this->wpdb->get_var( $current_language_sql );
		if ( in_array( $current_language, $this->context->storage_codes( $language ), true ) ) {
			return;
		}

		$segments      = array_map( 'sanitize_title_for_query', explode( '/', $path ) );
		$storage_codes = $this->context->storage_codes( $language );
		$names         = array_values( array_unique( $segments ) );
		$name_slots    = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$code_slots    = implode( ', ', array_fill( 0, count( $storage_codes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic placeholder lists are prepared with the complete argument array.
		$path_sql = $this->wpdb->prepare(
			"SELECT ID, post_parent, post_name FROM %i WHERE post_type = %s AND post_name IN ({$name_slots}) AND language IN ({$code_slots}) ORDER BY ID ASC",
			array_merge( array( $this->wpdb->posts, 'page' ), $names, $storage_codes )
		);
		// phpcs:enable
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The dynamic placeholder lists are passed through prepare() above.
		$rows = $this->wpdb->get_results( $path_sql );

		$children = array();
		foreach ( $rows as $row ) {
			$parent_id = absint( $row->post_parent );
			$name      = (string) $row->post_name;
			$children[ $parent_id ][ $name ][ (int) $row->ID ] = true;
		}

		$matching = array_keys( $children[0][ $segments[0] ] ?? array() );
		foreach ( array_slice( $segments, 1 ) as $segment ) {
			$next = array();
			foreach ( $matching as $parent_id ) {
				foreach ( array_keys( $children[ $parent_id ][ $segment ] ?? array() ) as $child_id ) {
					$next[ $child_id ] = true;
				}
			}
			$matching = array_keys( $next );
			if ( empty( $matching ) ) {
				return;
			}
		}
		$candidate_id = absint( reset( $matching ) );
		if ( 0 === $candidate_id ) {
			return;
		}

		$candidate = get_post( $candidate_id );
		if ( ! $candidate instanceof WP_Post ) {
			return;
		}

		$query->set( 'page_id', $candidate_id );
		$query->queried_object    = $candidate;
		$query->queried_object_id = $candidate_id;

		$where            = '/(\b' . $table . '\.ID\s*=\s*[\'\"]?)' . $current_id . '([\'\"]?)/';
		$clauses['where'] = (string) preg_replace(
			$where,
			'${1}' . $candidate_id . '${2}',
			$clauses['where'],
			1
		);
	}
}
