<?php
/**
 * Core term-field storage adapter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use DomainException;
use RuntimeException;
use WP_Error;
use WP_Term;
use wpdb;

/**
 * Reads and writes an allowlisted native term field by term-taxonomy ID.
 */
final class Term_Field_Adapter {

	private wpdb $wpdb;

	public function __construct( private string $field, wpdb $database ) {
		if ( ! in_array( $this->field, array( 'name', 'slug', 'description', 'parent' ), true ) ) {
			throw new DomainException( 'Unsupported term field adapter.' );
		}

		$this->wpdb = $database;
	}

	public function read( int $object_id ): mixed {
		$term = $this->term( $object_id );

		return $term->{$this->field};
	}

	public function write( int $object_id, mixed $value ): void {
		$term        = $this->term( $object_id );
		$lookup_slug = 'slug' === $this->field ? (string) $value : $term->slug;
		/*
		* WordPress normally rejects a duplicate term slug within a taxonomy.
		* Language folders make that duplicate intentional. Scope the bypass to
		* wp_update_term()'s one duplicate lookup so the core update, hooks, and
		* cache lifecycle remain intact.
		*/
		$bypass = static function ( mixed $terms, object $query ) use ( $term, $lookup_slug ): mixed {
			$query_vars = $query->query_vars ?? array();
			$taxonomies = (array) ( $query_vars['taxonomy'] ?? array() );
			$slugs      = array_merge(
				(array) ( $query_vars['slug'] ?? array() ),
				(array) ( $query_vars['slug__in'] ?? array() )
			);
			if (
				1 === (int) ( $query_vars['number'] ?? 0 )
				&& in_array( $term->taxonomy, $taxonomies, true )
				&& in_array( $lookup_slug, $slugs, true )
			) {
				return array();
			}

			return $terms;
		};
		add_filter( 'terms_pre_query', $bypass, 10, 2 );
		try {
			$args = match ( $this->field ) {
				'name'        => array( 'name' => (string) wp_slash( (string) $value ) ),
				'slug'        => array( 'slug' => (string) wp_slash( (string) $value ) ),
				'description' => array( 'description' => (string) wp_slash( (string) $value ) ),
				'parent'      => array( 'parent' => (int) $value ),
				default       => throw new RuntimeException( 'The synchronized term field is unsupported.' ),
			};
			$result = wp_update_term(
				$term->term_id,
				$term->taxonomy,
				$args
			);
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

	private function term( int $term_taxonomy_id ): WP_Term {
		$query = $this->wpdb->prepare(
			'SELECT term_id, taxonomy FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'The synchronized term no longer exists.' );
		}
		$term = get_term( (int) $row['term_id'], (string) $row['taxonomy'] );
		if ( ! $term instanceof WP_Term ) {
			throw new RuntimeException( 'The synchronized term no longer exists.' );
		}

		return $term;
	}
}
