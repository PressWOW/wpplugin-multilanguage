<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Options\Option_CAS_Store;
use RuntimeException;
use wpdb;

final class Job_Store {

	public const OPTION      = 'pwmlang_jobs';
	public const JOB_LIMIT   = 50;
	public const BYTE_LIMIT  = 262144;
	public const LOCK_OPTION = 'pwmlang_jobs_lock';
	public const LOCK_TTL    = 30;

	private Option_CAS_Store $store;

	public function __construct( private readonly wpdb $wpdb ) {
		$this->store = new Option_CAS_Store( $wpdb, self::OPTION );
	}
	/** @phpstan-impure */
	public function get( string $id ): ?Job {
		return self::hydrate( $this->snapshot_states()[ $id ] ?? null );
	}
	/** @return array<int, Job> */
	public function all(): array {
		return array_values( array_filter( array_map( self::hydrate( ... ), $this->store->read_cached() ) ) );
	}
	public function save( Job $job ): void {
		$this->save_batch( array( $job ) );
	}
	/**
	 * @param array<int, Job>       $jobs
	 * @param array<string, string> $unique_payload
	 */
	public function assert_can_save( array $jobs, array $unique_payload = array() ): void {
		self::append_to_states( $this->snapshot_states(), $jobs, $unique_payload );
	}
	/**
	 * @param array<int, Job>       $jobs
	 * @param array<string, string> $unique_payload
	 */
	public function save_batch( array $jobs, array $unique_payload = array() ): void {
		$this->mutate( static fn( array $stored ): array => self::append_to_states( $stored, $jobs, $unique_payload ) );
	}
	/**
	 * @param array<int, Job>       $jobs
	 * @param array<string, string> $unique_payload
	 * @return callable(): void
	 */
	public function reserve_batch_transactionally( array $jobs, array $unique_payload = array() ): callable {
		$snapshot = $this->store->snapshot( true, 'The background job store could not be read.' );
		$existed  = $snapshot['exists'];
		$previous = $snapshot['value'];
		$next     = self::append_to_states( $previous, $jobs, $unique_payload );
		$value    = maybe_serialize( $next );
		$wpdb     = $this->wpdb;
		$result   = $existed
		? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s', $wpdb->options, $value, 'off', self::OPTION ) )
		: $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::OPTION, $value, 'off' ) );
		if ( false === $result ) {
			throw new RuntimeException( 'The background jobs could not be reserved.' );
		}
		return function () use ( $existed, $previous, $next ): void {
			$this->store->invalidate_cache();
			if ( $existed ) {
				do_action( 'updated_option', self::OPTION, $previous, $next );
			} else {
				do_action( 'added_option', self::OPTION, $next );
			}
		};
	}
	public function replace_if_matches( Job $expected, Job $replacement ): bool {
		if ( $expected->id() !== $replacement->id() ) {
			throw new DomainException( 'A background job replacement must keep the same identifier.' );
		}
		$saved = false;
		$this->mutate(
			static function ( array $jobs ) use ( $expected, $replacement, &$saved ): array {
				$saved   = false;
				$current = self::hydrate( $jobs[ $expected->id() ] ?? null );
				if ( null === $current || $expected->to_array() !== $current->to_array() ) {
					return $jobs;
				}
				$jobs[ $expected->id() ] = $replacement->to_array();
				if ( ! self::within_limits( $jobs ) ) {
					throw new RuntimeException( 'The bounded background job store exceeds its limits.' );
				}
				$saved = true;
				return $jobs;
			}
		);
		return $saved;
	}
	public function delete( string $id ): void {
		$this->mutate(
			static function ( array $jobs ) use ( $id ): array {
				unset( $jobs[ $id ] );
				return $jobs;
			}
		);
	}
	public function replace_language_references( string $old_code, string $new_code, string $exclude_id ): bool {
		$complete = true;
		foreach ( $this->snapshot_states() as $id => $state ) {
			if ( $exclude_id === $id || ! is_string( $id ) || ! self::contains_token( self::hydrate( $state )?->payload() ?? array(), $old_code ) ) {
				continue;
			}
			$lease = Option_Lease::acquire( Job_Runner::lock_name( $id ), Job_Runner::LOCK_TTL, $this->wpdb );
			if ( null === $lease ) {
				$complete = false;
				continue;
			}
			try {
				$job = $this->get( $id );
				if ( null !== $job && self::contains_token( $job->payload(), $old_code ) ) {
					$complete = $this->replace_if_matches( $job, $job->with_payload( self::replace_tokens( $job->payload(), $old_code, $new_code ) ) ) && $complete;
				}
			} finally {
				$lease->release();
			}
		}
		return $complete;
	}
	public function has_language_reference( string $code, string $exclude_id ): bool {
		return array_any( $this->snapshot_states(), static fn( mixed $s, int|string $id ): bool => $exclude_id !== $id && self::contains_token( self::hydrate( $s )?->payload() ?? array(), $code ) );
	}
	public function next_pending(): ?Job {
		foreach ( $this->store->read_cached() as $state ) {
			if ( is_array( $state ) && in_array( $state['status'] ?? '', array( 'pending', 'running' ), true ) ) {
				$job = self::hydrate( $state );
				if ( null !== $job && ! $job->is_terminal() ) {
					return $job;
				}
			}
		}
		return null;
	}
	public function has_runnable(): bool {
		return null !== $this->next_pending();
	}
	public function reserve_unique( Job $candidate, string $payload_key, string $value ): Job {
		$selected = $candidate;
		$this->mutate(
			static function ( array $jobs ) use ( $candidate, $payload_key, $value, &$selected ): array {
				$existing = self::find_active_in_states( $jobs, $candidate->type(), $payload_key, $value );
				if ( null !== $existing ) {
					$selected = $existing;
					return $jobs;
				}
				$jobs[ $candidate->id() ] = $candidate->to_array();
				return self::within_limits( $jobs ) ? $jobs : throw new RuntimeException( 'The bounded background job store is full of active work.' );
			}
		);
		return $selected;
	}
	public static function clear_locks( wpdb $wpdb ): void {
		Option_Lease::cleanup_exact( self::LOCK_OPTION, self::LOCK_TTL, $wpdb );
		Option_Lease::cleanup_prefix( Job_Runner::LOCK_PREFIX, Job_Runner::LOCK_TTL, $wpdb );
	}
	/**
	 * @param array<mixed>          $stored
	 * @param array<int, mixed>     $jobs
	 * @param array<string, string> $unique_payload
	 * @return array<mixed>
	 */
	public static function append_to_states( array $stored, array $jobs, array $unique_payload = array() ): array {
		foreach ( $jobs as $job ) {
			if ( ! $job instanceof Job ) {
				throw new DomainException( 'A job batch may contain only jobs.' );
			}
			$payload_key = $unique_payload[ $job->type() ] ?? null;
			if ( is_string( $payload_key ) && null !== self::find_active_in_states( $stored, $job->type(), $payload_key, $job->payload()[ $payload_key ] ?? null ) ) {
				continue;
			}
			unset( $stored[ $job->id() ] );
			$stored[ $job->id() ] = $job->to_array();
		}
		if ( ! self::within_limits( $stored ) ) {
			foreach ( $stored as $id => $state ) {
				if ( is_array( $state ) && 'complete' === ( $state['status'] ?? '' ) ) {
					unset( $stored[ $id ] );
					if ( self::within_limits( $stored ) ) {
						break;
					}
				}
			}
		}
		return self::within_limits( $stored ) ? $stored : throw new RuntimeException( 'The bounded background job store is full of active work.' );
	}
	/** @return array<string, mixed> */
	private function snapshot_states(): array {
		return $this->store->snapshot( false, 'The background job store could not be read.' )['value'];
	}
	/** @param callable(array<mixed>): array<mixed> $callback */
	private function mutate( callable $callback ): void {
		$lease = null;
		for ( $attempt = 0; $attempt < 10 && null === $lease; ++$attempt ) {
			$lease = Option_Lease::acquire( self::LOCK_OPTION, self::LOCK_TTL, $this->wpdb );
			if ( null === $lease ) {
				usleep( 20000 );
			}
		}
		if ( null === $lease ) {
			throw new RuntimeException( 'The background job store is busy.' );
		}
		try {
			for ( $attempt = 0; $attempt < 5; ++$attempt ) {
				$snapshot = $this->store->snapshot( false, 'The background job store could not be read.' );
				$next     = maybe_serialize( $callback( $snapshot['value'] ) );
				if ( $snapshot['exists'] && $next === $snapshot['raw'] && $this->store->is_nonautoload_value( $snapshot['autoload'] ) ) {
					return;
				}
				if ( $this->store->write_snapshot( $snapshot, $next ) ?? throw new RuntimeException( 'The background job store could not be persisted.' ) ) {
					$this->store->invalidate_cache();
					return;
				}
			}
			throw new RuntimeException( 'The background job store changed concurrently too many times.' );
		} finally {
			$lease->release();
		}
	}
	private static function hydrate( mixed $state ): ?Job {
		try {
			return is_array( $state ) ? Job::from_array( $state ) : null;
		} catch ( DomainException ) {
			return null;
		}
	}
	/** @param array<mixed> $jobs */
	private static function within_limits( array $jobs ): bool {
		return self::JOB_LIMIT >= count( $jobs ) && self::BYTE_LIMIT >= strlen( maybe_serialize( $jobs ) );
	}
	/** @param array<mixed> $stored */
	private static function find_active_in_states( array $stored, string $type, string $payload_key, mixed $value ): ?Job {
		foreach ( $stored as $state ) {
			$current = self::hydrate( $state );
			if ( null !== $current && $current->type() === $type && ! $current->is_terminal() && ( $current->payload()[ $payload_key ] ?? null ) === $value ) {
				return $current;
			}
		}
		return null;
	}
	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private static function replace_tokens( array $value, string $old_code, string $new_code ): array {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = is_array( $item ) ? self::replace_tokens( $item, $old_code, $new_code ) : ( $old_code === $item ? $new_code : $item );
		}
		return $value;
	}
	/** @param array<string, mixed> $value */
	private static function contains_token( array $value, string $code ): bool {
		return array_any( $value, static fn( mixed $item ): bool => $code === $item || ( is_array( $item ) && self::contains_token( $item, $code ) ) );
	}
}
