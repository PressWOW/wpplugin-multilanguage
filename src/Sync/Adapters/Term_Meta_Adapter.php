<?php
/**
 * Explicit term-meta storage adapter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use PressWOW\MultiLanguage\Sync\Meta_Key_Policy;
use RuntimeException;
use wpdb;

/**
 * Reads and writes one registered term-meta key by term-taxonomy ID.
 */
final class Term_Meta_Adapter {

	private wpdb $wpdb;

	public function __construct( private string $meta_key, wpdb $database ) {
		Meta_Key_Policy::assert_allowed( $this->meta_key, 'term' );
		$this->wpdb = $database;
	}

	public function read( int $object_id ): mixed {
		return get_term_meta( $this->term_id( $object_id ), $this->meta_key, true );
	}

	public function stored_value_exists( int $object_id ): bool {
		return metadata_exists( 'term', $this->term_id( $object_id ), $this->meta_key );
	}

	public function write( int $object_id, mixed $value ): void {
		$term_id = $this->term_id( $object_id );
		if ( false === update_term_meta( $term_id, $this->meta_key, wp_slash( $value ) ) ) {
			$current = get_term_meta( $term_id, $this->meta_key, true );
			if ( $current !== $value ) {
				throw new RuntimeException( 'The synchronized term metadata could not be written.' );
			}
		}
	}

	/** @return array{exists: bool, values: array<int, mixed>} */
	public function snapshot( int $object_id ): array {
		$term_id = $this->term_id( $object_id );

		return array(
			'exists' => metadata_exists( 'term', $term_id, $this->meta_key ),
			'values' => get_term_meta( $term_id, $this->meta_key, false ),
		);
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return is_array( $snapshot ) && $snapshot === $this->snapshot( $object_id );
	}

	public function restore( int $object_id, mixed $snapshot ): void {
		if ( ! is_array( $snapshot ) || ! is_bool( $snapshot['exists'] ?? null ) || ! is_array( $snapshot['values'] ?? null ) ) {
			throw new RuntimeException( 'The synchronized term metadata snapshot is invalid.' );
		}
		$term_id = $this->term_id( $object_id );
		delete_term_meta( $term_id, $this->meta_key );
		if ( ! $snapshot['exists'] ) {
			return;
		}
		foreach ( $snapshot['values'] as $value ) {
			if ( false === add_term_meta( $term_id, $this->meta_key, wp_slash( $value ) ) ) {
				throw new RuntimeException( 'The synchronized term metadata snapshot could not be restored.' );
			}
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		unset( $snapshot );
		wp_cache_delete( $this->term_id( $object_id ), 'term_meta' );
	}

	private function term_id( int $term_taxonomy_id ): int {
		$query = $this->wpdb->prepare(
			'SELECT term_id FROM %i WHERE term_taxonomy_id = %d',
			$this->wpdb->term_taxonomy,
			$term_taxonomy_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$term_id = (int) $this->wpdb->get_var( $query );
		if ( 1 > $term_id ) {
			throw new RuntimeException( 'The synchronized term no longer exists.' );
		}

		return $term_id;
	}
}
