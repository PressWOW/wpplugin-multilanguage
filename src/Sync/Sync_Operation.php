<?php
/**
 * Validated synchronization operation state.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use DomainException;
use JsonException;
use RuntimeException;

/**
 * Immutable state with the established option and public array contracts.
 */
final readonly class Sync_Operation {

	private const STATUSES = array( 'pending', 'complete', 'failed', 'omitted' );

	/**
	 * @param array<int, string>                $field_keys Selected fields.
	 * @param array<string, mixed>              $values     Canonical source values.
	 * @param array<int, array<string, mixed>>  $targets    Per-target progress.
	 */
	private function __construct(
		private string $id,
		private string $kind,
		private string $type,
		private string $group_id,
		private int $source_id,
		private array $field_keys,
		private array $values,
		private array $targets,
		private bool $complete,
		private int $created_at,
		private int $completed_at,
		private bool $superseded
	) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $id ) ) {
			throw new DomainException( 'The synchronization operation identifier is invalid.' );
		}
		if ( ! in_array( $kind, array( 'post', 'term' ), true ) || '' === $type || 191 < strlen( $type ) ) {
			throw new DomainException( 'The synchronization operation object type is invalid.' );
		}
		if ( '' === $group_id || 128 < strlen( $group_id ) || 1 > $source_id ) {
			throw new DomainException( 'The synchronization operation source is invalid.' );
		}
		if ( 1 > $created_at || 0 > $completed_at || ( $complete && $completed_at < $created_at ) || ( ! $complete && 0 !== $completed_at ) ) {
			throw new DomainException( 'The synchronization operation timestamps are invalid.' );
		}

		$normalized_keys = array_values( array_unique( array_map( 'strval', $field_keys ) ) );
		if ( $normalized_keys !== $field_keys || array() === $field_keys ) {
			throw new DomainException( 'The synchronization operation fields are invalid.' );
		}
		foreach ( $field_keys as $field_key ) {
			if ( '' === $field_key || ! array_key_exists( $field_key, $values ) ) {
				throw new DomainException( 'The synchronization operation values do not match its fields.' );
			}
		}
		if ( array() !== array_diff( array_keys( $values ), $field_keys ) ) {
			throw new DomainException( 'The synchronization operation contains an unknown source value.' );
		}
		self::assert_plain_data( $values );
		$this->assert_targets( $targets );

		if ( $complete ) {
			foreach ( $targets as $target ) {
				if ( ! in_array( $target['status'], array( 'complete', 'omitted' ), true ) ) {
					throw new DomainException( 'A completed synchronization operation has unfinished targets.' );
				}
			}
		}
		if ( $superseded && ! $complete ) {
			throw new DomainException( 'Only a completed synchronization operation may be superseded.' );
		}
	}

	/**
	 * Create a pending operation with its deterministic synchronization ID.
	 *
	 * @param array<string, mixed> $values  Canonical values keyed by field.
	 * @param array<string, int>   $targets Target IDs keyed by canonical language.
	 */
	public static function for_sync(
		string $kind,
		string $type,
		string $group_id,
		int $source_id,
		array $values,
		array $targets,
		?int $created_at = null
	): self {
		$identity_values  = $values;
		$identity_targets = $targets;
		ksort( $identity_values, SORT_STRING );
		ksort( $identity_targets, SORT_STRING );

		$payload = array( $kind, $group_id, $source_id, $identity_values, $identity_targets );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure value object also runs without WordPress loaded.
			$encoded = json_encode( $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} catch ( JsonException ) {
			throw new RuntimeException( 'Synchronization values must be finite, acyclic data.' );
		}
		self::assert_sync_value( $payload );

		return self::pending(
			hash( 'sha256', $encoded ),
			$kind,
			$type,
			$group_id,
			$source_id,
			$values,
			$targets,
			$created_at
		);
	}

	/**
	 * Create a new pending operation.
	 *
	 * @param array<string, mixed> $values  Canonical values keyed by field.
	 * @param array<string, int>   $targets Target IDs keyed by canonical language.
	 */
	public static function pending(
		string $id,
		string $kind,
		string $type,
		string $group_id,
		int $source_id,
		array $values,
		array $targets,
		?int $created_at = null
	): self {
		$field_keys   = array_keys( $values );
		$target_state = array();
		foreach ( $targets as $language => $target_id ) {
			$fields = array();
			foreach ( $field_keys as $field_key ) {
				$fields[ $field_key ] = array(
					'status' => 'pending',
					'error'  => '',
				);
			}
			$target_state[ $target_id ] = array(
				'language' => (string) $language,
				'status'   => 'pending',
				'error'    => '',
				'fields'   => $fields,
			);
		}

		return new self(
			$id,
			$kind,
			$type,
			$group_id,
			$source_id,
			$field_keys,
			$values,
			$target_state,
			false,
			$created_at ?? time(),
			0,
			false
		);
	}

	/**
	 * Rehydrate the established `pwmlang_sync_operations` value shape.
	 *
	 * @param array<string, mixed> $state Stored operation.
	 */
	public static function from_array( array $state ): self {
		$required = array( 'id', 'kind', 'type', 'group_id', 'source_id', 'field_keys', 'values', 'targets', 'complete', 'created_at', 'completed_at' );
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $state ) ) {
				throw new DomainException( 'The stored synchronization operation is incomplete.' );
			}
		}
		if (
			! is_string( $state['id'] )
			|| ! is_string( $state['kind'] )
			|| ! is_string( $state['type'] )
			|| ! is_string( $state['group_id'] )
			|| ! is_int( $state['source_id'] )
			|| ! is_array( $state['field_keys'] )
			|| ! is_array( $state['values'] )
			|| ! is_array( $state['targets'] )
			|| ! is_bool( $state['complete'] )
			|| ! is_int( $state['created_at'] )
			|| ! is_int( $state['completed_at'] )
			|| ( isset( $state['superseded'] ) && ! is_bool( $state['superseded'] ) )
		) {
			throw new DomainException( 'The stored synchronization operation contains invalid value types.' );
		}
		foreach ( $state['targets'] as $target ) {
			if ( ! is_array( $target ) ) {
				throw new DomainException( 'The stored synchronization operation contains an invalid target.' );
			}
		}

		return new self(
			$state['id'],
			$state['kind'],
			$state['type'],
			$state['group_id'],
			$state['source_id'],
			array_values( $state['field_keys'] ),
			$state['values'],
			$state['targets'],
			$state['complete'],
			$state['created_at'],
			$state['completed_at'],
			$state['superseded'] ?? false
		);
	}

	/**
	 * Validate an externally advanced legacy array and return typed state.
	 *
	 * @param array<string, mixed> $state Operation state.
	 */
	public function transition_to( array $state ): self {
		$next = self::from_array( $state );
		if (
			$this->id !== $next->id
			|| $this->kind !== $next->kind
			|| $this->type !== $next->type
			|| $this->group_id !== $next->group_id
			|| $this->source_id !== $next->source_id
			|| $this->field_keys !== $next->field_keys
			|| $this->values !== $next->values
			|| $this->created_at !== $next->created_at
		) {
			throw new DomainException( 'Immutable synchronization operation identity changed.' );
		}

		return $next;
	}

	public function with_completion( bool $complete, ?int $completed_at = null ): self {
		return new self(
			$this->id,
			$this->kind,
			$this->type,
			$this->group_id,
			$this->source_id,
			$this->field_keys,
			$this->values,
			$this->targets,
			$complete,
			$this->created_at,
			$complete ? ( $completed_at ?? time() ) : 0,
			$this->superseded
		);
	}

	public function supersede( ?int $completed_at = null ): self {
		$targets = $this->targets;
		foreach ( $targets as $target_id => $target ) {
			$targets[ $target_id ]['status'] = 'omitted';
			$targets[ $target_id ]['error']  = '';
			foreach ( $target['fields'] as $field_key => $_field ) {
				$targets[ $target_id ]['fields'][ $field_key ] = array(
					'status' => 'omitted',
					'error'  => '',
				);
			}
		}

		return new self(
			$this->id,
			$this->kind,
			$this->type,
			$this->group_id,
			$this->source_id,
			$this->field_keys,
			$this->values,
			$targets,
			true,
			$this->created_at,
			$completed_at ?? time(),
			true
		);
	}

	public function id(): string {
		return $this->id;
	}

	public function created_at(): int {
		return $this->created_at;
	}

	/**
	 * Return the unchanged persisted option representation.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$state = array(
			'id'           => $this->id,
			'kind'         => $this->kind,
			'type'         => $this->type,
			'group_id'     => $this->group_id,
			'source_id'    => $this->source_id,
			'field_keys'   => $this->field_keys,
			'values'       => $this->values,
			'targets'      => $this->targets,
			'complete'     => $this->complete,
			'created_at'   => $this->created_at,
			'completed_at' => $this->completed_at,
		);
		if ( $this->superseded ) {
			$state['superseded'] = true;
		}

		return $state;
	}

	/**
	 * Return progress without exposing canonical source values.
	 *
	 * @return array<string, mixed>
	 */
	public function to_public_array(): array {
		$state = $this->to_array();
		unset( $state['values'] );

		return $state;
	}

	/**
	 * @param array<int, array<string, mixed>> $targets Targets.
	 */
	private function assert_targets( array $targets ): void {
		foreach ( $targets as $target_id => $target ) {
			if ( 1 > (int) $target_id ) {
				throw new DomainException( 'The synchronization target identifier is invalid.' );
			}
			if (
				! is_string( $target['language'] ?? null )
				|| 1 !== preg_match( '/^[a-z]{2}$/D', $target['language'] )
				|| ! is_string( $target['status'] ?? null )
				|| ! in_array( $target['status'], self::STATUSES, true )
				|| ! is_string( $target['error'] ?? null )
				|| 120 < strlen( $target['error'] )
				|| ! is_array( $target['fields'] ?? null )
				|| array_keys( $target['fields'] ) !== $this->field_keys
			) {
				throw new DomainException( 'The synchronization target state is invalid.' );
			}
			foreach ( $target['fields'] as $field ) {
				if (
					! is_array( $field )
					|| ! is_string( $field['status'] ?? null )
					|| ! in_array( $field['status'], self::STATUSES, true )
					|| ! is_string( $field['error'] ?? null )
					|| 120 < strlen( $field['error'] )
				) {
					throw new DomainException( 'The synchronization field state is invalid.' );
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $value Serializable values.
	 */
	private static function assert_plain_data( array $value ): void {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure value object also runs without WordPress loaded.
			json_encode( $value, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new DomainException( 'Synchronization values must be finite, acyclic data.' );
		}
		self::assert_plain_value( $value );
	}

	private static function assert_plain_value( mixed $value ): void {
		if ( is_object( $value ) || is_resource( $value ) ) {
			throw new DomainException( 'Synchronization values must contain only scalar and array data.' );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				self::assert_plain_value( $item );
			}
		}
	}

	private static function assert_sync_value( mixed $value ): void {
		if ( is_object( $value ) || is_resource( $value ) ) {
			throw new RuntimeException( 'Synchronization values must contain only scalar and array data.' );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				self::assert_sync_value( $item );
			}
		}
	}
}
