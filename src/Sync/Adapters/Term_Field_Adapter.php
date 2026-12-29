<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use DomainException;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use RuntimeException;
use WP_Error;
use WP_Term;
use wpdb;

/** Reads and writes an allowlisted native term field by term-taxonomy ID. */
final class Term_Field_Adapter implements Cache_Invalidating_Adapter {

	private Term_Identity_Reader $identities;

	public function __construct( private string $field, private wpdb $wpdb, ?Term_Identity_Reader $identities = null, private string $taxonomy = '' ) {
		if ( ! in_array( $this->field, array( 'name', 'slug', 'description', 'parent' ), true ) ) {
			throw new DomainException( 'Unsupported term field adapter.' );
		}
		$this->identities = $identities ?? new Term_Identity_Reader( $wpdb );
	}

	public function read( int $object_id ): mixed {
		return $this->term( $object_id )->{$this->field};
	}

	/** @return array<string, int|string> */
	public function field_arg( mixed $value ): array {
		return 'parent' === $this->field ? array( 'parent' => (int) $value ) : array( $this->field => (string) wp_slash( (string) $value ) );
	}

	public function write( int $object_id, mixed $value ): void {
		$term = $this->term( $object_id );
		self::write_batch( $term, $this->field_arg( $value ), 'slug' === $this->field ? (string) $value : $term->slug );
	}

	/** @param array<string, int|string> $args */
	public static function write_batch( WP_Term $term, array $args, string $lookup_slug ): void {
		if ( array() === $args ) {
			return;
		}
		$bypass = static function ( mixed $terms, object $query ) use ( $term, $lookup_slug ): mixed {
			$vars  = $query->query_vars ?? array();
			$slugs = array_merge( (array) ( $vars['slug'] ?? array() ), (array) ( $vars['slug__in'] ?? array() ) );
			return 1 === (int) ( $vars['number'] ?? 0 ) && in_array( $term->taxonomy, (array) ( $vars['taxonomy'] ?? array() ), true ) && in_array( $lookup_slug, $slugs, true ) ? array() : $terms;
		};
		add_filter( 'terms_pre_query', $bypass, 10, 2 );
		try {
			$result = wp_update_term( $term->term_id, $term->taxonomy, $args );
		} finally {
			remove_filter( 'terms_pre_query', $bypass, 10 );
		}
		if ( $result instanceof WP_Error ) {
			throw new RuntimeException( 'The synchronized term field could not be written.' );
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		unset( $snapshot );
		$term = $this->term( $object_id );
		clean_term_cache( $term->term_id, $term->taxonomy );
	}

	public function term( int $term_taxonomy_id ): WP_Term {
		if ( '' !== $this->taxonomy ) {
			$term_id = $this->identities->term_id( $term_taxonomy_id, $this->taxonomy );
			$term    = 0 < $term_id ? get_term( $term_id, $this->taxonomy ) : null;
		} else {
			$query = $this->wpdb->prepare( 'SELECT term_id, taxonomy FROM %i WHERE term_taxonomy_id = %d', $this->wpdb->term_taxonomy, $term_taxonomy_id );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$row  = $this->wpdb->get_row( $query, ARRAY_A );
			$term = is_array( $row ) ? get_term( (int) $row['term_id'], (string) $row['taxonomy'] ) : null;
		}
		return $term instanceof WP_Term ? $term : throw new RuntimeException( 'The synchronized term no longer exists.' );
	}
}
