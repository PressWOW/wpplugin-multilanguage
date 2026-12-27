<?php
/**
 * Direct post-language reads.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

/** Reads authoritative post language values without mutation behavior. */
final class Post_Language_Reader {

	public function __construct( private wpdb $wpdb ) {}

	public function language( int $post_id ): string {
		return $this->languages( array( $post_id ) )[ $post_id ] ?? '';
	}

	/**
	 * @param array<int, int> $post_ids Post IDs.
	 * @return array<int, string>
	 */
	public function languages( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		if ( array() === $post_ids ) {
			return array();
		}
		$map          = array_fill_keys( $post_ids, '' );
		$placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The placeholder count exactly matches the bounded ID list.
		$query = $this->wpdb->prepare(
			"SELECT ID, language FROM %i WHERE ID IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders only.
			$this->wpdb->posts,
			...$post_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$language = (string) ( $row['language'] ?? '' );
			if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$map[ (int) $row['ID'] ] = $language;
			}
		}

		return $map;
	}
}
