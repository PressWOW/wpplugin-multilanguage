<?php
/**
 * Direct comment-language reads.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

/** Reads authoritative comment language values without mutation behavior. */
final class Comment_Language_Reader {

	public function __construct( private wpdb $wpdb ) {}

	public function language( int $comment_id ): string {
		return $this->languages( array( $comment_id ) )[ $comment_id ] ?? '';
	}

	/**
	 * @param array<int, int> $comment_ids Comment IDs.
	 * @return array<int, string>
	 */
	public function languages( array $comment_ids ): array {
		$comment_ids = array_values( array_unique( array_filter( array_map( 'intval', $comment_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		if ( array() === $comment_ids ) {
			return array();
		}
		$map          = array_fill_keys( $comment_ids, '' );
		$placeholders = implode( ', ', array_fill( 0, count( $comment_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The placeholder count exactly matches the bounded ID list.
		$query = $this->wpdb->prepare(
			"SELECT comment_ID, language FROM %i WHERE comment_ID IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders only.
			$this->wpdb->comments,
			...$comment_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$language = (string) ( $row['language'] ?? '' );
			if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$map[ (int) $row['comment_ID'] ] = $language;
			}
		}

		return $map;
	}
}
