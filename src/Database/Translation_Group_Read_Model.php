<?php
/**
 * Read-only translation-group projection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use wpdb;

/** Reads canonical post maps and taxonomy-safe public term maps without mutation services. */
final class Translation_Group_Read_Model {

	public function __construct(
		private wpdb $wpdb,
		private Language_Availability $languages,
		private Term_Identity_Reader $term_identities
	) {}

	/** @return array<string, int> */
	public function post_translations( int $post_id ): array {
		return $this->post_translation_maps( array( $post_id ) )[ $post_id ] ?? array();
	}

	/**
	 * @param array<int, int> $post_ids Anchor post IDs.
	 * @return array<int, array<string, int>>
	 */
	public function post_translation_maps( array $post_ids ): array {
		$post_ids = $this->positive_ids( $post_ids );
		$maps     = array_fill_keys( $post_ids, array() );
		if ( array() === $post_ids ) {
			return $maps;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		$table        = $this->wpdb->prefix . 'pwmlang_post_translations';
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholder count exactly matches the bounded anchor list.
		$query = $this->wpdb->prepare(
			"SELECT anchor.post_id AS anchor_id, member.language, member.post_id
			FROM %i AS anchor
			INNER JOIN %i AS member ON member.group_id = anchor.group_id
			WHERE anchor.post_id IN ({$placeholders})
			ORDER BY anchor.post_id, member.language, member.post_id",
			$table,
			$table,
			...$post_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$maps[ (int) $row['anchor_id'] ][ (string) $row['language'] ] = (int) $row['post_id'];
		}
		foreach ( $maps as $anchor_id => $map ) {
			$maps[ $anchor_id ] = $this->languages->canonicalize_map( $map );
		}

		return $maps;
	}

	/** @return array<string, int> Language to public term ID. */
	public function term_translations( int $term_taxonomy_id ): array {
		return $this->term_translation_maps( array( $term_taxonomy_id ) )[ $term_taxonomy_id ] ?? array();
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids Anchor term-taxonomy IDs.
	 * @return array<int, array<string, int>> Language to public term ID by input anchor.
	 */
	public function term_translation_maps( array $term_taxonomy_ids ): array {
		$term_taxonomy_ids = $this->positive_ids( $term_taxonomy_ids );
		$maps              = array_fill_keys( $term_taxonomy_ids, array() );
		if ( array() === $term_taxonomy_ids ) {
			return $maps;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) );
		$table        = $this->wpdb->prefix . 'pwmlang_term_translations';
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholder count exactly matches the bounded anchor list.
		$query = $this->wpdb->prepare(
			"SELECT anchor.term_taxonomy_id AS anchor_id, anchor.taxonomy AS anchor_taxonomy,
				member.language, member.term_taxonomy_id, member.taxonomy
			FROM %i AS anchor
			INNER JOIN %i AS member ON member.group_id = anchor.group_id
			WHERE anchor.term_taxonomy_id IN ({$placeholders})
			ORDER BY anchor.term_taxonomy_id, member.language, member.term_taxonomy_id",
			$table,
			$table,
			...$term_taxonomy_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows            = $this->wpdb->get_results( $query, ARRAY_A );
		$member_rows     = array();
		$ids_by_taxonomy = array();
		foreach ( $rows as $row ) {
			$taxonomy = (string) $row['anchor_taxonomy'];
			if ( $taxonomy !== (string) $row['taxonomy'] ) {
				continue;
			}
			$member_rows[]                  = $row;
			$ids_by_taxonomy[ $taxonomy ][] = (int) $row['term_taxonomy_id'];
		}
		$term_ids = array();
		foreach ( $ids_by_taxonomy as $taxonomy => $member_ids ) {
			$term_ids[ $taxonomy ] = $this->term_identities->term_ids( $member_ids, $taxonomy );
		}
		foreach ( $member_rows as $row ) {
			$taxonomy       = (string) $row['anchor_taxonomy'];
			$taxonomy_id    = (int) $row['term_taxonomy_id'];
			$public_term_id = $term_ids[ $taxonomy ][ $taxonomy_id ] ?? 0;
			if ( 0 < $public_term_id ) {
				$maps[ (int) $row['anchor_id'] ][ (string) $row['language'] ] = $public_term_id;
			}
		}
		foreach ( $maps as $anchor_id => $map ) {
			$maps[ $anchor_id ] = $this->languages->canonicalize_map( $map );
		}

		return $maps;
	}

	/**
	 * @param array<int, int> $ids Candidate IDs.
	 * @return array<int, int>
	 */
	private function positive_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => 0 < $id ) ) );
	}
}
