<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use DomainException;
use JsonException;
use RuntimeException;

/** Immutable validated synchronization operation state. */
final readonly class Sync_Operation {

	private const STATUSES      = array( 'pending', 'complete', 'failed', 'omitted' );
	private const REQUIRED_KEYS = array( 'id', 'kind', 'type', 'group_id', 'source_id', 'field_keys', 'values', 'targets', 'complete', 'created_at', 'completed_at' );

	/**
	 * @param array<int, string>                                                                                                               $field_keys
	 * @param array<string, mixed>                                                                                                             $values
	 * @param array<int, array{language: string, status: string, error: string, fields: array<string, array{status: string, error: string}>}> $targets
	 */
	private function __construct( public string $id, public string $kind, public string $type, public string $group_id, public int $source_id, public array $field_keys, public array $values, public array $targets, public bool $complete, public int $created_at, public int $completed_at, public bool $superseded ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $id ) || ( 'post' !== $kind && 'term' !== $kind ) || '' === $type || 191 < strlen( $type ) || '' === $group_id || 128 < strlen( $group_id ) || 1 > $source_id || 1 > $created_at || 0 > $completed_at || ( $complete && $completed_at < $created_at ) || ( ! $complete && 0 !== $completed_at ) || ( $superseded && ! $complete ) ) {
			throw new DomainException( 'The synchronization operation metadata is invalid.' );
		}
		if ( array() === $field_keys || in_array( '', $field_keys, true ) || array_values( array_unique( array_map( 'strval', $field_keys ) ) ) !== $field_keys || array() !== array_diff( $field_keys, array_keys( $values ) ) || array() !== array_diff( array_keys( $values ), $field_keys ) ) {
			throw new DomainException( 'The synchronization operation fields and values are invalid.' );
		}
		self::assert_plain_data( $values );
		$this->assert_targets( $targets );
		if ( $complete && ! array_all( $targets, static fn( array $t ): bool => 'complete' === $t['status'] || 'omitted' === $t['status'] ) ) {
			throw new DomainException( 'A completed synchronization operation has unfinished targets.' );
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, int>   $targets
	 */
	public static function for_sync( string $kind, string $type, string $group_id, int $source_id, array $values, array $targets, ?int $created_at = null ): self {
		$iv = $values;
		$it = $targets;
		ksort( $iv, SORT_STRING );
		ksort( $it, SORT_STRING );
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure value object also runs without WordPress loaded.
			$encoded = json_encode( array( $kind, $group_id, $source_id, $iv, $it ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} catch ( JsonException ) {
			throw new RuntimeException( 'Synchronization values must be finite, acyclic data.' );
		}
		return self::pending( hash( 'sha256', $encoded ), $kind, $type, $group_id, $source_id, $values, $targets, $created_at );
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, int>   $targets
	 */
	public static function pending( string $id, string $kind, string $type, string $group_id, int $source_id, array $values, array $targets, ?int $created_at = null ): self {
		$field_keys   = array_keys( $values );
		$field_states = array_fill_keys( $field_keys, self::field_state( 'pending' ) );
		$target_state = array();
		foreach ( $targets as $language => $target_id ) {
			$target_state[ $target_id ] = self::target_state( (string) $language, 'pending', $field_states );
		}
		return new self( $id, $kind, $type, $group_id, $source_id, $field_keys, $values, $target_state, false, $created_at ?? time(), 0, false );
	}

	/** @param array<string, mixed> $state */
	public static function from_array( array $state ): self {
		if ( array() !== array_diff_key( array_flip( self::REQUIRED_KEYS ), $state ) || ! is_string( $state['id'] ) || ! is_string( $state['kind'] ) || ! is_string( $state['type'] ) || ! is_string( $state['group_id'] ) || ! is_int( $state['source_id'] ) || ! is_array( $state['field_keys'] ) || ! is_array( $state['values'] ) || ! is_array( $state['targets'] ) || ! is_bool( $state['complete'] ) || ! is_int( $state['created_at'] ) || ! is_int( $state['completed_at'] ) || ( isset( $state['superseded'] ) && ! is_bool( $state['superseded'] ) ) || ! array_all( $state['targets'], static fn( mixed $t ): bool => is_array( $t ) ) ) {
			throw new DomainException( 'The stored synchronization operation is invalid.' );
		}
		/** @var array<int, array{language: string, status: string, error: string, fields: array<string, array{status: string, error: string}>}> $targets */
		$targets = $state['targets'];
		return new self( $state['id'], $state['kind'], $state['type'], $state['group_id'], $state['source_id'], array_values( $state['field_keys'] ), $state['values'], $targets, $state['complete'], $state['created_at'], $state['completed_at'], $state['superseded'] ?? false );
	}

	/** @return array{status: string, error: string} */
	public static function field_state( string $status, string $error = '' ): array {
		return array(
			'status' => $status,
			'error'  => $error,
		);
	}

	public function with_created_at( int $created_at ): self {
		return $this->with( created_at: $created_at );
	}

	/** @param array<string, array{status: string, error: string}> $fields */
	public function with_target_result( int $target_id, string $status, string $error, array $fields ): self {
		if ( ! isset( $this->targets[ $target_id ] ) ) {
			throw new DomainException( 'The synchronization target does not belong to this operation.' );
		}
		$targets                         = $this->targets;
		$targets[ $target_id ]['status'] = $status;
		$targets[ $target_id ]['error']  = $error;
		$targets[ $target_id ]['fields'] = $fields;
		return $this->with( targets: $targets, complete: false, completed_at: 0, superseded: false );
	}

	public function with_target_omitted( int $target_id ): self {
		return $this->with_target_result( $target_id, 'omitted', '', array_fill_keys( $this->field_keys, self::field_state( 'omitted' ) ) );
	}

	public function omit_unfinished_targets( ?int $completed_at = null ): self {
		return $this->omit_targets( true, $this->superseded, $completed_at );
	}

	public function with_completion( bool $complete, ?int $completed_at = null ): self {
		return $this->with( complete: $complete, completed_at: $complete ? ( $completed_at ?? time() ) : 0 );
	}

	public function supersede( ?int $completed_at = null ): self {
		return $this->omit_targets( false, true, $completed_at );
	}

	public function id(): string {
		return $this->id;
	}

	public function created_at(): int {
		return $this->created_at;
	}

	public function is_complete(): bool {
		return $this->complete;
	}

	/** @return array<int, string> */
	public function completed_field_keys(): array {
		return array_values( array_filter( $this->field_keys, fn( string $k ): bool => array_all( $this->targets, static fn( array $t ): bool => 'omitted' === $t['status'] || 'complete' === ( $t['fields'][ $k ]['status'] ?? '' ) ) ) );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		$state = get_object_vars( $this );
		if ( ! $this->superseded ) {
			unset( $state['superseded'] );
		}
		return $state;
	}

	/** @return array<string, mixed> */
	public function to_public_array(): array {
		$state = $this->to_array();
		unset( $state['values'] );
		return $state;
	}

	/** @param array<int, array{language: string, status: string, error: string, fields: array<string, array{status: string, error: string}>}>|null $targets */
	private function with( ?array $targets = null, ?bool $complete = null, ?int $created_at = null, ?int $completed_at = null, ?bool $superseded = null ): self {
		return new self( $this->id, $this->kind, $this->type, $this->group_id, $this->source_id, $this->field_keys, $this->values, $targets ?? $this->targets, $complete ?? $this->complete, $created_at ?? $this->created_at, $completed_at ?? $this->completed_at, $superseded ?? $this->superseded );
	}

	private function omit_targets( bool $preserve_complete, bool $superseded, ?int $completed_at ): self {
		$omitted = array_fill_keys( $this->field_keys, self::field_state( 'omitted' ) );
		$targets = $this->targets;
		foreach ( $targets as $id => $target ) {
			if ( ! $preserve_complete || 'complete' !== $target['status'] ) {
				$targets[ $id ] = self::target_state( $target['language'], 'omitted', $omitted );
			}
		}
		return $this->with( targets: $targets, complete: true, completed_at: $completed_at ?? time(), superseded: $superseded );
	}

	/**
	 * @param array<string, array{status: string, error: string}> $fields
	 * @return array{language: string, status: string, error: string, fields: array<string, array{status: string, error: string}>}
	 */
	private static function target_state( string $language, string $status, array $fields ): array {
		return array(
			'language' => $language,
			'status'   => $status,
			'error'    => '',
			'fields'   => $fields,
		);
	}

	/** @param array<int, array<string, mixed>> $targets */
	private function assert_targets( array $targets ): void {
		foreach ( $targets as $target_id => $target ) {
			if ( 1 > (int) $target_id || ! is_string( $target['language'] ?? null ) || 1 !== preg_match( '/^[a-z]{2}$/D', $target['language'] ) || ! is_string( $target['status'] ?? null ) || ! in_array( $target['status'], self::STATUSES, true ) || ! is_string( $target['error'] ?? null ) || 120 < strlen( $target['error'] ) || ! is_array( $target['fields'] ?? null ) || array_keys( $target['fields'] ) !== $this->field_keys ) {
				throw new DomainException( 'The synchronization target state is invalid.' );
			}
			if ( ! array_all( $target['fields'], static fn( mixed $f ): bool => is_array( $f ) && is_string( $f['status'] ?? null ) && in_array( $f['status'], self::STATUSES, true ) && is_string( $f['error'] ?? null ) && 120 >= strlen( $f['error'] ) ) ) {
				throw new DomainException( 'The synchronization field state is invalid.' );
			}
		}
	}

	/** @param array<string, mixed> $value */
	private static function assert_plain_data( array $value ): void {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure value object also runs without WordPress loaded.
			json_encode( $value, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new DomainException( 'Synchronization values must be finite, acyclic data.' );
		}
		if ( ! self::is_plain_value( $value ) ) {
			throw new DomainException( 'Synchronization values must contain only scalar and array data.' );
		}
	}

	private static function is_plain_value( mixed $item ): bool {
		return ! is_object( $item ) && ! is_resource( $item ) && ( ! is_array( $item ) || array_all( $item, static fn( mixed $v ): bool => self::is_plain_value( $v ) ) );
	}
}
