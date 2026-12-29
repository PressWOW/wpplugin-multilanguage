<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

final class Term_Identity_Reader {

	public function __construct( private wpdb $wpdb ) {}

	public function taxonomy_id( int $term_id, string $taxonomy ): int {
		return $this->taxonomy_ids( array( $term_id ), $taxonomy )[ $term_id ] ?? 0;
	}

	/**
	 * @param array<int, int> $term_ids
	 * @return array<int, int>
	 */
	public function taxonomy_ids( array $term_ids, string $taxonomy ): array {
		return '' === $taxonomy ? array() : $this->map_ids( $term_ids, 'term_id', 'term_taxonomy_id', $taxonomy );
	}

	public function term_id( int $term_taxonomy_id, string $taxonomy = '' ): int {
		return $this->term_ids( array( $term_taxonomy_id ), $taxonomy )[ $term_taxonomy_id ] ?? 0;
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids
	 * @return array<int, int>
	 */
	public function term_ids( array $term_taxonomy_ids, string $taxonomy = '' ): array {
		return $this->map_ids( $term_taxonomy_ids, 'term_taxonomy_id', 'term_id', $taxonomy );
	}

	/**
	 * @param array<int, int> $ids
	 * @return array<int, int>
	 */
	private function map_ids( array $ids, string $key_column, string $value_column, string $taxonomy ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => 0 < $id ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$taxonomy_sql = '' === $taxonomy ? '' : ' AND taxonomy = %s';
		$args         = '' === $taxonomy ? array( $key_column, $value_column, $this->wpdb->term_taxonomy, $key_column, ...$ids ) : array( $key_column, $value_column, $this->wpdb->term_taxonomy, $key_column, ...$ids, $taxonomy );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Fixed column allowlist, dynamic integer placeholders, and optional taxonomy clause.
		$query = $this->wpdb->prepare( "SELECT %i, %i FROM %i WHERE %i IN ({$placeholders}){$taxonomy_sql}", ...$args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return array_map( 'intval', array_column( $this->wpdb->get_results( $query, ARRAY_A ), $value_column, $key_column ) );
	}
}
