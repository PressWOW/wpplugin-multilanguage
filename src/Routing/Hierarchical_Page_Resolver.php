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

/** Replaces WordPress's preliminary page-path ID with the language-owned page. */
final class Hierarchical_Page_Resolver {

	public function __construct( private Content_Mode_Registry $types, private Language_Query_Context $context, private wpdb $wpdb ) {}

	/** @param array<string, string> $clauses SQL clauses. */
	public function resolve( array &$clauses, WP_Query $query, string $language ): void {
		$pagename = $query->query['pagename'] ?? $query->get( 'pagename' );
		$path     = ( ! is_admin() && $this->types->is_linked_post_type( 'page' ) && is_string( $pagename ) ) ? trim( $pagename, '/' ) : '';
		if ( '' === $path ) {
			return;
		}
		$wpdb       = $this->wpdb;
		$table      = preg_quote( $wpdb->posts, '/' );
		$current_id = absint( $query->get( 'page_id' ) );
		if ( 0 === $current_id && 1 === preg_match( '/\b' . $table . '\.ID\s*=\s*[\'\"]?(\d+)[\'\"]?/', $clauses['where'], $matches ) ) {
			$current_id = absint( $matches[1] );
		}
		if ( 0 === $current_id ) {
			return;
		}
		$current_post  = get_post( $current_id );
		$cached_lang   = $current_post instanceof WP_Post ? ( get_object_vars( $current_post )['language'] ?? null ) : null;
		$current_lang  = is_string( $cached_lang ) && '' !== $cached_lang ? $cached_lang : (string) $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $current_id ) );
		$storage_codes = $this->context->storage_codes( $language );
		if ( in_array( $current_lang, $storage_codes, true ) ) {
			return;
		}
		$segments   = array_map( 'sanitize_title_for_query', explode( '/', $path ) );
		$names      = array_values( array_unique( $segments ) );
		$name_slots = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$code_slots = implode( ', ', array_fill( 0, count( $storage_codes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic placeholder lists match merged arguments.
		$path_sql = $wpdb->prepare( "SELECT ID, post_parent, post_name FROM %i WHERE post_type = %s AND post_name IN ({$name_slots}) AND language IN ({$code_slots}) ORDER BY ID ASC", array_merge( array( $wpdb->posts, 'page' ), $names, $storage_codes ) );
		// phpcs:enable
		$children = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		foreach ( $wpdb->get_results( $path_sql ) as $row ) {
			$children[ absint( $row->post_parent ) ][ (string) $row->post_name ][ (int) $row->ID ] = true;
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
			if ( array() === $matching ) {
				return;
			}
		}
		$candidate_id = absint( reset( $matching ) );
		$candidate    = 0 < $candidate_id ? get_post( $candidate_id ) : null;
		if ( ! $candidate instanceof WP_Post ) {
			return;
		}
		$query->set( 'page_id', $candidate_id );
		$query->queried_object    = $candidate;
		$query->queried_object_id = $candidate_id;
		$clauses['where']         = (string) preg_replace( '/(\b' . $table . '\.ID\s*=\s*[\'\"]?)' . $current_id . '([\'\"]?)/', '${1}' . $candidate_id . '${2}', $clauses['where'], 1 );
	}
}
