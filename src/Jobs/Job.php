<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;

final readonly class Job {

	public const FAILED_ID_LIMIT     = 100;
	public const PAYLOAD_BYTE_LIMIT  = 16384;
	public const PAYLOAD_DEPTH_LIMIT = 8;
	public const PAYLOAD_ITEM_LIMIT  = 256;
	public const ERROR_BYTE_LIMIT    = 512;

	private const STATUSES = array( 'pending', 'running', 'complete', 'failed' );

	/**
	 * @param array<string, mixed> $payload
	 * @param array<int, int>      $failed_ids
	 */
	private function __construct( private string $id, private string $type, private string $status, private array $payload, private int $cursor, private int $processed, private int $succeeded, private int $failed, private array $failed_ids, private int $attempts, private string $last_error, private int $created_at, private int $updated_at ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $id ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9._-]{0,63}$/D', $type ) ) {
			throw new DomainException( 'The job identifier or type is invalid.' );
		}
		if ( ! in_array( $status, self::STATUSES, true ) || 0 > min( $cursor, $processed, $succeeded, $failed, $attempts ) ) {
			throw new DomainException( 'The job state is invalid.' );
		}
		if ( 1 > $created_at || 1 > $updated_at || $updated_at < $created_at ) {
			throw new DomainException( 'The job timestamps are invalid.' );
		}
		$items = 0;
		$bytes = 0;
		self::assert_serializable_value( $payload, 0, $items, $bytes );
		if ( $succeeded + $failed > $processed || ( 'complete' === $status && 0 < $failed ) || self::ERROR_BYTE_LIMIT < strlen( $last_error ) ) {
			throw new DomainException( 'The job counters do not match its status.' );
		}
	}

	/** @param array<string, mixed> $payload */
	public static function create( string $type, array $payload, ?string $id = null ): self {
		$now  = time();
		$id ??= function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		return new self( $id, $type, 'pending', $payload, 0, 0, 0, 0, array(), 0, '', $now, $now );
	}

	/** @param array<string, mixed> $state */
	public static function from_array( array $state ): self {
		if ( ! is_array( $state['payload'] ?? null ) ) {
			throw new DomainException( 'The stored job payload is invalid.' );
		}
		return new self( (string) ( $state['id'] ?? '' ), (string) ( $state['type'] ?? '' ), (string) ( $state['status'] ?? '' ), $state['payload'], (int) ( $state['cursor'] ?? -1 ), (int) ( $state['processed'] ?? -1 ), (int) ( $state['succeeded'] ?? -1 ), (int) ( $state['failed'] ?? -1 ), self::normalize_ids( $state['failed_ids'] ?? array() ), (int) ( $state['attempts'] ?? -1 ), (string) ( $state['last_error'] ?? '' ), (int) ( $state['created_at'] ?? 0 ), (int) ( $state['updated_at'] ?? 0 ) );
	}

	public function start(): self {
		return $this->is_terminal() ? $this : new self( $this->id, $this->type, 'running', $this->payload, $this->cursor, $this->processed, $this->succeeded, $this->failed, $this->failed_ids, $this->attempts, $this->last_error, $this->created_at, time() );
	}
	/** @param array<int, int> $failed_ids */
	public function advance( int $cursor, int $succeeded, array $failed_ids, bool $complete, ?int $processed = null ): self {
		return $this->advance_with_payload( $this->payload, $cursor, $succeeded, $failed_ids, $complete, $processed );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<int, int>      $failed_ids
	 */
	public function advance_with_payload( array $payload, int $cursor, int $succeeded, array $failed_ids, bool $complete, ?int $processed = null ): self {
		if ( 'running' !== $this->status || $cursor < $this->cursor || 0 > $succeeded || ( null !== $processed && ( 0 > $processed || $succeeded > $processed ) ) ) {
			throw new DomainException( 'Only a running job can record monotonic progress.' );
		}
		$batch_total  = $processed ?? max( 0, $cursor - $this->cursor );
		$batch_failed = max( 0, $batch_total - $succeeded );
		$status       = $complete ? ( 0 < $this->failed + $batch_failed ? 'failed' : 'complete' ) : 'pending';
		return new self( $this->id, $this->type, $status, $payload, $cursor, $this->processed + $batch_total, $this->succeeded + $succeeded, $this->failed + $batch_failed, self::normalize_ids( array_merge( $this->failed_ids, $failed_ids ) ), 0, '', $this->created_at, time() );
	}

	public function record_error( string $message, bool $terminal ): self {
		if ( 'running' !== $this->status ) {
			throw new DomainException( 'Only a running job can record an execution error.' );
		}
		return new self( $this->id, $this->type, $terminal ? 'failed' : 'pending', $this->payload, $this->cursor, $this->processed, $this->succeeded, $this->failed, $this->failed_ids, $this->attempts + 1, substr( $message, 0, self::ERROR_BYTE_LIMIT ), $this->created_at, time() );
	}

	public function retry(): self {
		if ( 'failed' !== $this->status ) {
			throw new DomainException( 'Only a failed job can be retried.' );
		}
		$payload = $this->payload;
		if ( array_key_exists( 'phase', $payload ) ) {
			$payload['phase']        = 0;
			$payload['phase_cursor'] = 0;
		}
		return new self( $this->id, $this->type, 'pending', $payload, 0, 0, 0, 0, array(), 0, '', $this->created_at, time() );
	}

	/** @param array<string, mixed> $payload */
	public function with_payload( array $payload ): self {
		return new self( $this->id, $this->type, $this->status, $payload, $this->cursor, $this->processed, $this->succeeded, $this->failed, $this->failed_ids, $this->attempts, $this->last_error, $this->created_at, time() );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return get_object_vars( $this );
	}
	public function id(): string {
		return $this->id;
	}
	public function type(): string {
		return $this->type;
	}
	public function status(): string {
		return $this->status;
	}
	/** @return array<string, mixed> */
	public function payload(): array {
		return $this->payload;
	}
	public function cursor(): int {
		return $this->cursor;
	}
	public function processed(): int {
		return $this->processed;
	}
	public function succeeded(): int {
		return $this->succeeded;
	}
	public function failed(): int {
		return $this->failed;
	}
	public function attempts(): int {
		return $this->attempts;
	}
	/** @return array<int, int> */
	public function failed_ids(): array {
		return $this->failed_ids;
	}
	public function is_terminal(): bool {
		return 'complete' === $this->status || 'failed' === $this->status;
	}

	private static function assert_serializable_value( mixed $value, int $depth, int &$items, int &$bytes ): void {
		++$items;
		$bytes += is_string( $value ) ? strlen( $value ) : 8;
		if ( self::PAYLOAD_ITEM_LIMIT < $items || self::PAYLOAD_DEPTH_LIMIT < $depth || self::PAYLOAD_BYTE_LIMIT < $bytes ) {
			throw new DomainException( 'The job payload exceeds its structural limits.' );
		}
		if ( is_null( $value ) || is_scalar( $value ) ) {
			return;
		}
		if ( ! is_array( $value ) ) {
			throw new DomainException( 'Jobs may contain only scalar arrays.' );
		}
		foreach ( $value as $key => $item ) {
			$bytes += is_string( $key ) ? strlen( $key ) : 8;
			self::assert_serializable_value( $item, $depth + 1, $items, $bytes );
		}
	}

	/** @return array<int, int> */
	private static function normalize_ids( mixed $ids ): array {
		if ( ! is_array( $ids ) ) {
			throw new DomainException( 'Failed job IDs must be an array.' );
		}
		return array_slice( array_values( array_unique( array_filter( $ids, static fn( mixed $id ): bool => is_int( $id ) && 0 < $id ) ) ), 0, self::FAILED_ID_LIMIT );
	}
}
