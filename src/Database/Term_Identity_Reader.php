<?php
/**
 * Taxonomy-safe term identity conversion.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

/** Converts public term IDs and internal term-taxonomy IDs without crossing taxonomies. */
final class Term_Identity_Reader {

	public function __construct( private wpdb $wpdb ) {}

	public function taxonomy_id( int $term_id, string $taxonomy ): int {
		return $this->taxonomy_ids( array( $term_id ), $taxonomy )[ $term_id ] ?? 0;
	}

	/**
	 * @param array<int, int> $term_ids Public term IDs.
	 * @return array<int, int> Public term ID to term-taxonomy ID.
	 */
	public function taxonomy_ids( array $term_ids, string $taxonomy ): array {
		$term_ids = $this->positive_ids( $term_ids );
		if ( array() === $term_ids || '' === $taxonomy ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The placeholder count exactly matches the bounded ID list.
		$query = $this->wpdb->prepare(
			"SELECT term_id, term_taxonomy_id FROM %i WHERE taxonomy = %s AND term_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders only.
			$this->wpdb->term_taxonomy,
			$taxonomy,
			...$term_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'term_taxonomy_id', 'term_id' ) );
	}

	public function term_id( int $term_taxonomy_id, string $taxonomy = '' ): int {
		return $this->term_ids( array( $term_taxonomy_id ), $taxonomy )[ $term_taxonomy_id ] ?? 0;
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids Internal term-taxonomy IDs.
	 * @return array<int, int> Term-taxonomy ID to public term ID.
	 */
	public function term_ids( array $term_taxonomy_ids, string $taxonomy = '' ): array {
		$term_taxonomy_ids = $this->positive_ids( $term_taxonomy_ids );
		if ( array() === $term_taxonomy_ids ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) );
		$taxonomy_sql = '' === $taxonomy ? '' : ' AND taxonomy = %s';
		$arguments    = array( $this->wpdb->term_taxonomy, ...$term_taxonomy_ids );
		if ( '' !== $taxonomy ) {
			$arguments[] = $taxonomy;
		}
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The placeholder count exactly matches the bounded ID list and optional taxonomy.
		$query = $this->wpdb->prepare(
			"SELECT term_taxonomy_id, term_id FROM %i WHERE term_taxonomy_id IN ({$placeholders}){$taxonomy_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders and fixed optional clause only.
			...$arguments
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'term_id', 'term_taxonomy_id' ) );
	}

	/**
	 * @param array<int, int> $ids Candidate IDs.
	 * @return array<int, int>
	 */
	private function positive_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => 0 < $id ) ) );
	}
}
