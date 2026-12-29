<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use wpdb;

final class Translation_Group_Read_Model {

	public function __construct(
		private wpdb $wpdb,
		private Language_Availability $languages,
		?Term_Identity_Reader $term_identities = null
	) {
		unset( $term_identities );
	}

	/** @return array<string, int> */
	public function post_translations( int $post_id ): array {
		return $this->post_translation_maps( array( $post_id ) )[ $post_id ] ?? array();
	}

	/**
	 * @param array<int, int> $post_ids
	 * @return array<int, array<string, int>>
	 */
	public function post_translation_maps( array $post_ids ): array {
		$table = $this->wpdb->prefix . 'pwmlang_post_translations';
		return $this->read_maps(
			$post_ids,
			'SELECT anchor.post_id AS anchor_id, member.language, member.post_id AS target_id FROM %i AS anchor INNER JOIN %i AS member ON member.group_id = anchor.group_id WHERE anchor.post_id IN (%s) ORDER BY anchor.post_id, member.language, member.post_id',
			array( $table, $table )
		);
	}

	/** @return array<string, int> */
	public function term_translations( int $term_taxonomy_id ): array {
		return $this->term_translation_maps( array( $term_taxonomy_id ) )[ $term_taxonomy_id ] ?? array();
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids
	 * @return array<int, array<string, int>>
	 */
	public function term_translation_maps( array $term_taxonomy_ids ): array {
		$table = $this->wpdb->prefix . 'pwmlang_term_translations';
		return $this->read_maps(
			$term_taxonomy_ids,
			'SELECT anchor.term_taxonomy_id AS anchor_id, member.language, tt.term_id AS target_id FROM %i AS anchor INNER JOIN %i AS member ON member.group_id = anchor.group_id AND member.taxonomy = anchor.taxonomy INNER JOIN %i AS tt ON tt.term_taxonomy_id = member.term_taxonomy_id AND tt.taxonomy = anchor.taxonomy WHERE anchor.term_taxonomy_id IN (%s) ORDER BY anchor.term_taxonomy_id, member.language, member.term_taxonomy_id',
			array( $table, $table, $this->wpdb->term_taxonomy )
		);
	}

	/**
	 * @param array<int, int>    $ids
	 * @param array<int, string> $tables
	 * @return array<int, array<string, int>>
	 */
	private function read_maps( array $ids, string $sql_template, array $tables ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => 0 < $id ) ) );
		$maps = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $maps;
		}
		$sql = str_replace( '(%s)', '(' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $sql_template );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Template uses fixed SQL and exact placeholder count.
		$query = $this->wpdb->prepare( $sql, ...array_merge( $tables, $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		foreach ( $this->wpdb->get_results( $query, ARRAY_A ) as $row ) {
			$target_id = (int) $row['target_id'];
			if ( 0 < $target_id ) {
				$maps[ (int) $row['anchor_id'] ][ (string) $row['language'] ] = $target_id;
			}
		}
		foreach ( $maps as $anchor_id => $map ) {
			$maps[ $anchor_id ] = $this->languages->canonicalize_map( $map );
		}
		return $maps;
	}
}
