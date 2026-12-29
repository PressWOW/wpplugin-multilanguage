<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use DomainException;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Meta_Key_Policy;
use RuntimeException;

/** Reads, writes, snapshots, and restores one explicitly registered post or term meta key. */
class Meta_Adapter implements Snapshot_Adapter, Cache_Invalidating_Adapter, Presence_Aware_Adapter {

	public function __construct( private string $meta_type, private string $meta_key, private ?Term_Identity_Reader $term_identities = null ) {
		if ( ( 'post' !== $meta_type && 'term' !== $meta_type ) || ( 'term' === $meta_type && null === $term_identities ) ) {
			throw new DomainException( 'Metadata adapters require a supported type and term identity reader.' );
		}
		Meta_Key_Policy::assert_allowed( $meta_key, $meta_type );
	}

	public function meta_key(): string {
		return $this->meta_key;
	}

	public function read( int $object_id ): mixed {
		return get_metadata( $this->meta_type, $this->resolve_id( $object_id ), $this->meta_key, true );
	}

	public function stored_value_exists( int $object_id ): bool {
		return metadata_exists( $this->meta_type, $this->resolve_id( $object_id ), $this->meta_key );
	}

	public function write( int $object_id, mixed $value ): void {
		$id = $this->resolve_id( $object_id );
		if ( 'post' === $this->meta_type && '_thumbnail_id' === $this->meta_key && 1 > (int) $value ) {
			delete_metadata( 'post', $id, $this->meta_key );
		} elseif ( false === update_metadata( $this->meta_type, $id, $this->meta_key, wp_slash( $value ) ) && get_metadata( $this->meta_type, $id, $this->meta_key, true ) !== $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal meta type.
			throw new RuntimeException( "The synchronized {$this->meta_type} metadata could not be written." );
		}
	}

	/** @return array{exists: bool, values: array<int, mixed>} */
	public function snapshot( int $object_id ): array {
		$id = $this->resolve_id( $object_id );
		return array(
			'exists' => metadata_exists( $this->meta_type, $id, $this->meta_key ),
			'values' => (array) get_metadata( $this->meta_type, $id, $this->meta_key, false ),
		);
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return is_array( $snapshot ) && $snapshot === $this->snapshot( $object_id );
	}

	public function restore( int $object_id, mixed $snapshot ): void {
		if ( ! is_array( $snapshot ) || ! is_bool( $snapshot['exists'] ?? null ) || ! is_array( $snapshot['values'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal meta type.
			throw new RuntimeException( "The synchronized {$this->meta_type} metadata snapshot is invalid." );
		}
		$id = $this->resolve_id( $object_id );
		delete_metadata( $this->meta_type, $id, $this->meta_key );
		if ( $snapshot['exists'] && ! array_all( $snapshot['values'], fn( mixed $v ): bool => false !== add_metadata( $this->meta_type, $id, $this->meta_key, wp_slash( $v ) ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal meta type.
			throw new RuntimeException( "The synchronized {$this->meta_type} metadata snapshot could not be restored." );
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		unset( $snapshot );
		$id = $this->resolve_id( $object_id );
		if ( 'post' === $this->meta_type ) {
			clean_post_cache( $id );
		} else {
			wp_cache_delete( $id, 'term_meta' );
		}
	}

	private function resolve_id( int $object_id ): int {
		if ( 'post' === $this->meta_type ) {
			return $object_id;
		}
		$term_id = $this->term_identities?->term_id( $object_id ) ?? 0;
		return 1 > $term_id ? throw new RuntimeException( 'The synchronized term no longer exists.' ) : $term_id;
	}
}
