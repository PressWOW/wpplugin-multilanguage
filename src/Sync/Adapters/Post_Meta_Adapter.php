<?php
/**
 * Explicit post-meta storage adapter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use PressWOW\MultiLanguage\Sync\Meta_Key_Policy;
use RuntimeException;

/**
 * Reads and writes one explicitly registered post-meta key.
 */
final class Post_Meta_Adapter {

	public function __construct( private string $meta_key ) {
		Meta_Key_Policy::assert_allowed( $this->meta_key, 'post' );
	}

	public function read( int $object_id ): mixed {
		return get_post_meta( $object_id, $this->meta_key, true );
	}

	public function stored_value_exists( int $object_id ): bool {
		return metadata_exists( 'post', $object_id, $this->meta_key );
	}

	public function write( int $object_id, mixed $value ): void {
		if ( '_thumbnail_id' === $this->meta_key && 1 > (int) $value ) {
			delete_post_meta( $object_id, $this->meta_key );
			return;
		}

		if ( false === update_post_meta( $object_id, $this->meta_key, wp_slash( $value ) ) ) {
			$current = get_post_meta( $object_id, $this->meta_key, true );
			if ( $current !== $value ) {
				throw new RuntimeException( 'The synchronized post metadata could not be written.' );
			}
		}
	}

	/** @return array{exists: bool, values: array<int, mixed>} */
	public function snapshot( int $object_id ): array {
		return array(
			'exists' => metadata_exists( 'post', $object_id, $this->meta_key ),
			'values' => get_post_meta( $object_id, $this->meta_key, false ),
		);
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return is_array( $snapshot ) && $snapshot === $this->snapshot( $object_id );
	}

	public function restore( int $object_id, mixed $snapshot ): void {
		if ( ! is_array( $snapshot ) || ! is_bool( $snapshot['exists'] ?? null ) || ! is_array( $snapshot['values'] ?? null ) ) {
			throw new RuntimeException( 'The synchronized post metadata snapshot is invalid.' );
		}
		delete_post_meta( $object_id, $this->meta_key );
		if ( ! $snapshot['exists'] ) {
			return;
		}
		foreach ( $snapshot['values'] as $value ) {
			if ( false === add_post_meta( $object_id, $this->meta_key, wp_slash( $value ) ) ) {
				throw new RuntimeException( 'The synchronized post metadata snapshot could not be restored.' );
			}
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		unset( $snapshot );
		clean_post_cache( $object_id );
	}
}
