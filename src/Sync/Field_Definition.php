<?php
/**
 * Explicit synchronization field definition.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use Closure;
use DomainException;
use Throwable;

/**
 * Immutable field metadata and storage behavior.
 */
final class Field_Definition {

	private ?Closure $validator;

	private ?Closure $mapper;

	/**
	 * Constructor.
	 *
	 * @param object        $adapter   Object exposing read(int) and write(int, mixed).
	 * @param callable|null $validator External-input validator.
	 * @param callable|null $mapper    Stored-value target-language mapper.
	 */
	public function __construct(
		private string $object_kind,
		private string $key,
		private string $label,
		private object $adapter,
		private bool $copy_allowed,
		private bool $link_allowed,
		?callable $validator = null,
		?callable $mapper = null,
		private bool $copy_default = false,
		private bool $link_default = false
	) {
		if ( ! in_array( $this->object_kind, array( 'post', 'term', 'attachment' ), true ) ) {
			throw new DomainException( 'Synchronization fields require a supported object kind.' );
		}
		if ( '' === $this->key || 1 !== preg_match( '/^[a-z][a-z0-9_.:-]*$/D', $this->key ) ) {
			throw new DomainException( 'Synchronization fields require a stable field key.' );
		}
		if ( '' === trim( $this->label ) || ! method_exists( $this->adapter, 'read' ) || ! method_exists( $this->adapter, 'write' ) ) {
			throw new DomainException( 'Synchronization fields require a label and storage adapter.' );
		}
		if ( ! $this->copy_allowed && ! $this->link_allowed ) {
			throw new DomainException( 'Synchronization fields must support copying or linking.' );
		}
		if ( ( $this->copy_default && ! $this->copy_allowed ) || ( $this->link_default && ! $this->link_allowed ) ) {
			throw new DomainException( 'Synchronization field defaults must be allowed.' );
		}

		$this->validator = null === $validator ? null : Closure::fromCallable( $validator );
		$this->mapper    = null === $mapper ? null : Closure::fromCallable( $mapper );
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

	public function read( int $object_id ): mixed {
		return $this->adapter->read( $object_id );
	}

	public function write( int $object_id, mixed $value ): void {
		$this->adapter->write( $object_id, $value );
	}

	public function snapshot_for_restore( int $object_id, mixed $planned_value = null ): mixed {
		unset( $planned_value );

		return method_exists( $this->adapter, 'snapshot' )
		? $this->adapter->snapshot( $object_id )
		: $this->read( $object_id );
	}

	public function has_snapshot_reservation(): bool {
		return method_exists( $this->adapter, 'prepare_snapshot_reservation' )
		&& method_exists( $this->adapter, 'activate_snapshot_reservation' );
	}

	/** @return array{snapshot: mixed, keys: array<int, string>} */
	public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array {
		if ( ! $this->has_snapshot_reservation() ) {
			throw new DomainException( 'The synchronization field does not support target reservation discovery.' );
		}
		$reservation = $this->adapter->prepare_snapshot_reservation( $object_id, $planned_value );
		if ( ! is_array( $reservation ) || ! is_array( $reservation['keys'] ?? null ) || ! array_key_exists( 'snapshot', $reservation ) ) {
			throw new DomainException( 'The synchronization field returned an invalid target reservation.' );
		}

		return array(
			'snapshot' => $reservation['snapshot'],
			'keys'     => array_values( array_map( 'strval', $reservation['keys'] ) ),
		);
	}

	/** @param array<int, string> $reserved_keys Complete target union. */
	public function activate_snapshot_reservation( int $object_id, array $reserved_keys ): void {
		if ( ! $this->has_snapshot_reservation() ) {
			throw new DomainException( 'The synchronization field does not support target reservation activation.' );
		}
		$this->adapter->activate_snapshot_reservation( $object_id, $reserved_keys );
	}

	public function restore_snapshot( int $object_id, mixed $snapshot ): void {
		if ( method_exists( $this->adapter, 'restore' ) ) {
			$this->adapter->restore( $object_id, $snapshot );
			return;
		}
		$this->write( $object_id, $snapshot );
	}

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool {
		return method_exists( $this->adapter, 'snapshot_matches' )
		? true === $this->adapter->snapshot_matches( $object_id, $snapshot )
		: self::values_equal( $this->read( $object_id ), $snapshot );
	}

	public function release_snapshot( int $object_id, mixed $snapshot ): void {
		if ( method_exists( $this->adapter, 'release_snapshot' ) ) {
			$this->adapter->release_snapshot( $object_id, $snapshot );
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		if ( method_exists( $this->adapter, 'invalidate_snapshot_cache' ) ) {
			$this->adapter->invalidate_snapshot_cache( $object_id, $snapshot );
		}
	}

	/**
	 * Compare an expected canonical value with the adapter's stored value.
	 */
	public function stored_value_matches( int $object_id, mixed $expected ): bool {
		if ( method_exists( $this->adapter, 'stored_value_exists' ) && ! $this->adapter->stored_value_exists( $object_id ) ) {
			return false;
		}

		return self::values_equal( $this->read( $object_id ), $expected );
	}

	/**
	 * Compare the canonical source value used in operation identity.
	 *
	 * Presence-aware adapters still distinguish an absent target from an
	 * explicitly stored empty value in stored_value_matches(). Operation
	 * identity contains only the canonical read value, so currentness must use
	 * that same representation.
	 */
	public function source_value_matches( int $object_id, mixed $expected ): bool {
		return self::values_equal( $this->read( $object_id ), $expected );
	}

	/**
	 * Validate only an external/settings value, never a canonical stored value.
	 */
	public function validate_external( mixed $value ): bool {
		if ( null === $this->validator ) {
			return true;
		}

		try {
			return true === ( $this->validator )( $value );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Map language-dependent IDs while preserving every other stored value.
	 */
	public function map_for_target(
		mixed $value,
		int $source_id,
		int $target_id,
		string $target_language
	): mixed {
		if ( null === $this->mapper ) {
			return $value;
		}

		return ( $this->mapper )( $value, $source_id, $target_id, $target_language );
	}

	private static function values_equal( mixed $first, mixed $second ): bool {
		if ( $first === $second ) {
			return true;
		}
		if ( is_int( $first ) && is_string( $second ) ) {
			return (string) $first === $second;
		}
		if ( is_string( $first ) && is_int( $second ) ) {
			return $first === (string) $second;
		}
		if ( is_array( $first ) && is_array( $second ) && array_keys( $first ) === array_keys( $second ) ) {
			foreach ( $first as $key => $value ) {
				if ( ! self::values_equal( $value, $second[ $key ] ) ) {
					return false;
				}
			}

			return true;
		}

		return false;
	}
}
