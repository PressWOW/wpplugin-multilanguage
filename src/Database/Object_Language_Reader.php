<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

class Object_Language_Reader {

	public function __construct( private wpdb $wpdb, private string $table, private string $id_column ) {}

	public static function for_posts( wpdb $wpdb ): self {
		return new self( $wpdb, $wpdb->posts, 'ID' );
	}

	public static function for_terms( wpdb $wpdb ): self {
		return new self( $wpdb, $wpdb->terms, 'term_id' );
	}

	public static function for_comments( wpdb $wpdb ): self {
		return new self( $wpdb, $wpdb->comments, 'comment_ID' );
	}

	public function language( int $object_id ): string {
		return $this->languages( array( $object_id ) )[ $object_id ] ?? '';
	}

	/**
	 * @param array<int, int> $object_ids
	 * @return array<int, string>
	 */
	public function languages( array $object_ids ): array {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		if ( array() === $object_ids ) {
			return array();
		}
		$map          = array_fill_keys( $object_ids, '' );
		$placeholders = implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic integer placeholders matching bounded ID list.
		$query = $this->wpdb->prepare( "SELECT %i, language FROM %i WHERE %i IN ({$placeholders})", $this->id_column, $this->table, $this->id_column, ...$object_ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		foreach ( $this->wpdb->get_results( $query, ARRAY_A ) as $row ) {
			$language = (string) ( $row['language'] ?? '' );
			if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$map[ (int) $row[ $this->id_column ] ] = $language;
			}
		}
		return $map;
	}
}
