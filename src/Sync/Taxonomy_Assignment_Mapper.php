<?php
/**
 * Batch taxonomy-assignment translation mapper.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use wpdb;

/**
 * Maps assigned term IDs through normalized translation groups in one query.
 */
final class Taxonomy_Assignment_Mapper {

	public function __construct( private wpdb $wpdb, private Language_Availability $languages ) {}

	/**
	 * @param array<string, array<int, int>> $assignments Source assignments.
	 * @return array<string, array<int, int>>
	 */
	public function map( array $assignments, string $language ): array {
		$term_ids    = array();
		$taxonomies  = array();
		$source_sets = array();
		$mapped      = array();
		foreach ( $assignments as $taxonomy => $ids ) {
			$source_sets[ $taxonomy ] = array_fill_keys( array_map( 'intval', $ids ), true );
			$mapped[ $taxonomy ]      = array();
			$taxonomies[]             = $taxonomy;
			$term_ids                 = array_merge( $term_ids, array_keys( $source_sets[ $taxonomy ] ) );
		}
		$term_ids   = array_values( array_unique( array_filter( $term_ids ) ) );
		$taxonomies = array_values( array_unique( $taxonomies ) );
		if ( array() === $term_ids || array() === $taxonomies ) {
			return $mapped;
		}

		$id_placeholders       = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		$taxonomy_placeholders = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		$language_codes        = $this->languages->storage_codes( $language );
		$language_placeholders = implode( ', ', array_fill( 0, count( $language_codes ), '%s' ) );
		$sql                   = "SELECT source_tt.taxonomy, source_tt.term_id AS source_term_id,
			target_tt.term_id AS target_term_id
			FROM %i AS source_tt
			INNER JOIN %i AS source_map ON source_map.term_taxonomy_id = source_tt.term_taxonomy_id
			INNER JOIN %i AS target_map ON target_map.group_id = source_map.group_id AND target_map.language IN ({$language_placeholders})
			INNER JOIN %i AS target_tt ON target_tt.term_taxonomy_id = target_map.term_taxonomy_id
			WHERE source_tt.term_id IN ({$id_placeholders})
			AND source_tt.taxonomy IN ({$taxonomy_placeholders})
			ORDER BY source_tt.taxonomy, source_tt.term_id, target_tt.term_id";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic placeholder counts; every identifier and value is bound below.
		$query = $this->wpdb->prepare(
			$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains placeholders only.
			array_merge(
				array(
					$this->wpdb->term_taxonomy,
					$this->wpdb->prefix . 'pwmlang_term_translations',
					$this->wpdb->prefix . 'pwmlang_term_translations',
				),
				$language_codes,
				array( $this->wpdb->term_taxonomy ),
				$term_ids,
				$taxonomies
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above from fixed tables and placeholders.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
			throw new \RuntimeException( 'Taxonomy assignments could not be mapped; retry the synchronization.' );
		}
		foreach ( $rows as $row ) {
			$taxonomy = (string) $row['taxonomy'];
			$source   = (int) $row['source_term_id'];
			$target   = (int) $row['target_term_id'];
			if ( isset( $source_sets[ $taxonomy ][ $source ] ) && 0 < $target ) {
				$mapped[ $taxonomy ][] = $target;
			}
		}
		foreach ( $mapped as $taxonomy => $ids ) {
			$mapped[ $taxonomy ] = array_values( array_unique( $ids ) );
		}

		return $mapped;
	}
}
