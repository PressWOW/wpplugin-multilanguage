<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Sync\Adapters\Cache_Invalidating_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Meta_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Presence_Aware_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Reservable_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Snapshot_Adapter;
use Throwable;

/** Immutable field metadata and storage behavior. */
final class Field_Definition {

	private ?Closure $validator;
	private ?Closure $mapper;

	public function __construct( public readonly string $object_kind, public readonly string $key, public readonly string $label, public readonly Field_Adapter $adapter, public readonly bool $copy_allowed, public readonly bool $link_allowed, ?callable $validator = null, ?callable $mapper = null, public readonly bool $copy_default = false, public readonly bool $link_default = false ) {
		if ( ! in_array( $this->object_kind, array( 'post', 'term', 'attachment' ), true ) || '' === $this->key || 1 !== preg_match( '/^[a-z][a-z0-9_.:-]*$/D', $this->key ) || '' === trim( $this->label ) || ( ! $this->copy_allowed && ! $this->link_allowed ) || ( $this->copy_default && ! $this->copy_allowed ) || ( $this->link_default && ! $this->link_allowed ) ) {
			throw new DomainException( 'Synchronization field definition metadata or capabilities are invalid.' );
		}
		$this->validator = null === $validator ? null : $validator( ... );
		$this->mapper    = null === $mapper ? null : $mapper( ... );
	}

	public function object_kind(): string {
		return $this->object_kind;
	}
	public function key(): string {
		return $this->key;
	}
	public function label(): string {
		return $this->label;
	}
	public function copy_allowed(): bool {
		return $this->copy_allowed;
	}
	public function link_allowed(): bool {
		return $this->link_allowed;
	}
	public function copy_default(): bool {
		return $this->copy_default;
	}
	public function link_default(): bool {
		return $this->link_default;
	}
	public function meta_key(): ?string {
		return $this->adapter instanceof Meta_Adapter ? $this->adapter->meta_key() : null;
	}
	public function read( int $object_id ): mixed {
		return $this->adapter->read( $object_id );
	}
	public function write( int $object_id, mixed $value ): void {
		$this->adapter->write( $object_id, $value );
	}

	public function snapshot_for_restore( int $object_id, mixed $planned_value = null ): mixed {
		unset( $planned_value );
		return $this->adapter instanceof Snapshot_Adapter ? $this->adapter->snapshot( $object_id ) : $this->read( $object_id );
	}

	public function has_snapshot_reservation(): bool {
		return $this->adapter instanceof Reservable_Adapter;
	}

	/** @return array{snapshot: mixed, keys: array<int, string>} */
	public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
		$reservation = $this->reservable( 'discovery' )->prepare_snapshot_reservation( $object_id, $planned_value );
		return array(
			'snapshot' => $reservation['snapshot'],
			'keys'     => array_values( array_map( 'strval', $reservation['keys'] ) ),
		);
	}

	/** @param array<int, string> $reserved_keys */
	public function activate_snapshot_reservation( int $object_id, array $reserved_keys ): void {
		$this->reservable( 'activation' )->activate_snapshot_reservation( $object_id, $reserved_keys );
	}

	public function restore_snapshot( int $object_id, mixed $snapshot ): void {
		if ( $this->adapter instanceof Snapshot_Adapter ) {
			$this->adapter->restore( $object_id, $snapshot );
		} else {
			$this->write( $object_id, $snapshot );
		}
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return $this->adapter instanceof Snapshot_Adapter ? $this->adapter->snapshot_matches( $object_id, $snapshot ) : self::values_equal( $this->read( $object_id ), $snapshot );
	}

	public function release_snapshot( int $object_id, mixed $snapshot ): void {
		if ( $this->adapter instanceof Reservable_Adapter ) {
			$this->adapter->release_snapshot( $object_id, $snapshot );
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		if ( $this->adapter instanceof Cache_Invalidating_Adapter ) {
			$this->adapter->invalidate_snapshot_cache( $object_id, $snapshot );
		}
	}

	public function stored_value_matches( int $object_id, mixed $expected ): bool {
		return ( ! $this->adapter instanceof Presence_Aware_Adapter || $this->adapter->stored_value_exists( $object_id ) ) && self::values_equal( $this->read( $object_id ), $expected );
	}

	public function source_value_matches( int $object_id, mixed $expected ): bool {
		return self::values_equal( $this->read( $object_id ), $expected );
	}

	public function validate_external( mixed $value ): bool {
		try {
			return null === $this->validator || true === ( $this->validator )( $value );
		} catch ( Throwable ) {
			return false;
		}
	}

	public function map_for_target( mixed $value, int $source_id, int $target_id, string $target_language ): mixed {
		return null === $this->mapper ? $value : ( $this->mapper )( $value, $source_id, $target_id, $target_language );
	}

	private function reservable( string $action ): Reservable_Adapter {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal action label.
		return $this->adapter instanceof Reservable_Adapter ? $this->adapter : throw new DomainException( "The synchronization field does not support target reservation {$action}." );
	}

	private static function values_equal( mixed $first, mixed $second ): bool {
		if ( $first === $second ) {
			return true;
		}
		if ( ( is_int( $first ) && is_string( $second ) ) || ( is_string( $first ) && is_int( $second ) ) ) {
			return (string) $first === (string) $second;
		}
		return is_array( $first ) && is_array( $second ) && array_keys( $first ) === array_keys( $second ) && array_all( $first, static fn( mixed $v, int|string $k ): bool => self::values_equal( $v, $second[ $k ] ) );
	}
}
