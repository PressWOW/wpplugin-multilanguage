<?php
/**
 * Direct term-language reads.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

/** Reads authoritative term language values without mutation behavior. */
final class Term_Language_Reader {

	public function __construct( private wpdb $wpdb ) {}

	public function language( int $term_id ): string {
		return $this->languages( array( $term_id ) )[ $term_id ] ?? '';
	}

	/**
	 * @param array<int, int> $term_ids Term IDs.
	 * @return array<int, string>
	 */
	public function languages( array $term_ids ): array {
		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		if ( array() === $term_ids ) {
			return array();
		}
		$map          = array_fill_keys( $term_ids, '' );
		$placeholders = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The placeholder count exactly matches the bounded ID list.
		$query = $this->wpdb->prepare(
			"SELECT term_id, language FROM %i WHERE term_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders only.
			$this->wpdb->terms,
			...$term_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$language = (string) ( $row['language'] ?? '' );
			if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$map[ (int) $row['term_id'] ] = $language;
			}
		}

		return $map;
	}
}
