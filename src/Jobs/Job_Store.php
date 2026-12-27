<?php
/**
 * Bounded background job store.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use RuntimeException;
use wpdb;

/**
 * Owns persisted job state, CAS option writes, bounded queue rules, and language references.
 */
final class Job_Store {

	public const OPTION = 'pwmlang_jobs';

	public const JOB_LIMIT = 50;

	public const BYTE_LIMIT = 262144;

	public const LOCK_OPTION = 'pwmlang_jobs_lock';

	public const LOCK_TTL = 30;

	public function __construct( private readonly wpdb $wpdb ) {}

	public function get( string $id ): ?Job {
		$jobs = $this->read_states();

		return isset( $jobs[ $id ] ) && is_array( $jobs[ $id ] ) ? self::hydrate( $jobs[ $id ] ) : null;
	}

	/**
	 * @return array<int, Job>
	 */
	public function all(): array {
		$jobs = array();
		foreach ( $this->read_states() as $state ) {
			if ( is_array( $state ) ) {
				$job = self::hydrate( $state );
				if ( null !== $job ) {
					$jobs[] = $job;
				}
			}
		}

		return $jobs;
	}

	public function save( Job $job ): void {
		$this->save_batch( array( $job ) );
	}

	/**
	 * @param array<int, Job>       $jobs           Jobs.
	 * @param array<string, string> $unique_payload Unique payload keys.
	 */
	public function assert_can_save( array $jobs, array $unique_payload = array() ): void {
		self::append_to_states( $this->read_states(), $jobs, $unique_payload );
	}

	/**
	 * @param array<int, Job>       $jobs           Jobs.
	 * @param array<string, string> $unique_payload Unique payload keys.
	 */
	public function save_batch( array $jobs, array $unique_payload = array() ): void {
		$this->mutate(
			static fn( array $stored ): array => self::append_to_states( $stored, $jobs, $unique_payload )
		);
	}

	/**
	 * @param array<int, Job>       $jobs           Jobs.
	 * @param array<string, string> $unique_payload Unique payload keys.
	 * @return callable(): void
	 */
	public function reserve_batch_transactionally( array $jobs, array $unique_payload = array() ): callable {
		return $this->reserve_transactionally(
			static fn( array $stored ): array => self::append_to_states( $stored, $jobs, $unique_payload )
		);
	}

	public function replace_if_matches( Job $expected, Job $replacement ): bool {
		if ( $expected->id() !== $replacement->id() ) {
			throw new DomainException( 'A background job replacement must keep the same identifier.' );
		}

		$saved = false;
		$this->mutate(
			static function ( array $jobs ) use ( $expected, $replacement, &$saved ): array {
				$saved = false;
				if ( ! isset( $jobs[ $expected->id() ] ) || ! is_array( $jobs[ $expected->id() ] ) ) {
					return $jobs;
				}
				$current = self::hydrate( $jobs[ $expected->id() ] );
				if ( null === $current || $expected->to_array() !== $current->to_array() ) {
					return $jobs;
				}
				$jobs[ $expected->id() ] = $replacement->to_array();
				self::assert_within_limits( $jobs );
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
		foreach ( $this->read_states() as $id => $state ) {
			if ( $exclude_id === $id || ! is_string( $id ) || ! is_array( $state ) ) {
				continue;
			}
			$snapshot = self::hydrate( $state );
			if ( null === $snapshot || ! self::contains_token( $snapshot->payload(), $old_code ) ) {
				continue;
			}
			$lease = Option_Lease::acquire( Job_Runner::lock_name( $id ), Job_Runner::LOCK_TTL, $this->wpdb );
			if ( null === $lease ) {
				$complete = false;
				continue;
			}
			try {
				$job = $this->get( $id );
				if ( null === $job || ! self::contains_token( $job->payload(), $old_code ) ) {
					continue;
				}
				$replacement = $job->with_payload( self::replace_tokens( $job->payload(), $old_code, $new_code ) );
				if ( ! $this->replace_if_matches( $job, $replacement ) ) {
					$complete = false;
				}
			} finally {
				$lease->release();
			}
		}

		return $complete;
	}

	public function has_language_reference( string $code, string $exclude_id ): bool {
		foreach ( $this->read_states() as $id => $state ) {
			if ( $exclude_id === $id || ! is_array( $state ) ) {
				continue;
			}
			$job = self::hydrate( $state );
			if ( null !== $job && self::contains_token( $job->payload(), $code ) ) {
				return true;
			}
		}

		return false;
	}

	public function next_pending(): ?Job {
		foreach ( $this->all() as $job ) {
			if ( in_array( $job->status(), array( 'pending', 'running' ), true ) ) {
				return $job;
			}
		}

		return null;
	}

	public function has_runnable(): bool {
		return null !== $this->next_pending();
	}

	public function find_active( string $type, string $payload_key, string $value ): ?Job {
		foreach ( $this->all() as $job ) {
			if ( $type === $job->type() && ! $job->is_terminal() && ( $job->payload()[ $payload_key ] ?? null ) === $value ) {
				return $job;
			}
		}

		return null;
	}

	public function reserve_unique( Job $candidate, string $payload_key, string $value ): Job {
		$selected = $candidate;
		$this->mutate(
			static function ( array $jobs ) use ( $candidate, $payload_key, $value, &$selected ): array {
				foreach ( $jobs as $state ) {
					$current = is_array( $state ) ? self::hydrate( $state ) : null;
					if ( null !== $current && $current->type() === $candidate->type() && ! $current->is_terminal() && ( $current->payload()[ $payload_key ] ?? null ) === $value ) {
						$selected = $current;

						return $jobs;
					}
				}
				$jobs[ $candidate->id() ] = $candidate->to_array();
				if ( ! self::within_limits( $jobs ) ) {
					throw new RuntimeException( 'The bounded background job store is full of active work.' );
				}

				return $jobs;
			}
		);

		return $selected;
	}

	/**
	 * Remove only stale coordination leases, never persisted job state.
	 */
	public static function clear_locks( wpdb $wpdb ): void {
		Option_Lease::cleanup_exact( self::LOCK_OPTION, self::LOCK_TTL, $wpdb );
		Option_Lease::cleanup_prefix( Job_Runner::LOCK_PREFIX, Job_Runner::LOCK_TTL, $wpdb );
	}

	/**
	 * Apply uniqueness, eviction, and storage limits to a persisted job-state map.
	 *
	 * @param array<mixed>          $stored         Stored job states.
	 * @param array<int, mixed>     $jobs           Jobs to append.
	 * @param array<string, string> $unique_payload Payload key keyed by job type.
	 * @return array<mixed>
	 */
	public static function append_to_states( array $stored, array $jobs, array $unique_payload = array() ): array {
		foreach ( $jobs as $job ) {
			if ( ! $job instanceof Job ) {
				throw new DomainException( 'A job batch may contain only jobs.' );
			}
			$payload_key = $unique_payload[ $job->type() ] ?? null;
			if ( is_string( $payload_key ) && self::has_active_equivalent( $stored, $job, $payload_key ) ) {
				continue;
			}
			unset( $stored[ $job->id() ] );
			$stored[ $job->id() ] = $job->to_array();
		}
		foreach ( $stored as $id => $state ) {
			if ( self::within_limits( $stored ) ) {
				break;
			}
			if ( is_array( $state ) && 'complete' === ( $state['status'] ?? '' ) ) {
				unset( $stored[ $id ] );
			}
		}
		if ( ! self::within_limits( $stored ) ) {
			throw new RuntimeException( 'The bounded background job store is full of active work.' );
		}

		return $stored;
	}

	/**
	 * @return array<mixed>
	 */
	private function read_states(): array {
		$snapshot = $this->snapshot();
		$value    = $snapshot['exists'] ? maybe_unserialize( $snapshot['serialized'] ) : array();

		return is_array( $value ) ? $value : array();
	}

	/**
	 * @param callable(array<mixed>): array<mixed> $callback Mutation.
	 */
	private function mutate( callable $callback ): void {
		$lease = null;
		for ( $attempt = 0; $attempt < 10; ++$attempt ) {
			$lease = Option_Lease::acquire( self::LOCK_OPTION, self::LOCK_TTL, $this->wpdb );
			if ( null !== $lease ) {
				break;
			}
			usleep( 20000 );
		}
		if ( null === $lease ) {
			throw new RuntimeException( 'The background job store is busy.' );
		}

		try {
			for ( $attempt = 0; $attempt < 5; ++$attempt ) {
				$snapshot = $this->snapshot();
				$value    = $snapshot['exists'] ? maybe_unserialize( $snapshot['serialized'] ) : array();
				$jobs     = is_array( $value ) ? $value : array();
				$next     = maybe_serialize( $callback( $jobs ) );

				if (
					$snapshot['exists']
					&& $next === $snapshot['serialized']
					&& in_array( $snapshot['autoload'], array( 'no', 'off', 'auto-off' ), true )
				) {
					return;
				}

				$query = $snapshot['exists']
				? $this->wpdb->prepare(
					'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
					$this->wpdb->options,
					$next,
					'off',
					self::OPTION,
					$snapshot['serialized']
				)
				: $this->wpdb->prepare(
					'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
					$this->wpdb->options,
					self::OPTION,
					$next,
					'off'
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by one of the fixed statements above.
				$written = $this->wpdb->query( $query );
				if ( false === $written ) {
					throw new RuntimeException( 'The background job store could not be persisted.' );
				}
				if ( 1 === $written ) {
					self::invalidate_caches();
					return;
				}
			}

			throw new RuntimeException( 'The background job store changed concurrently too many times.' );
		} finally {
			$lease->release();
		}
	}

	/**
	 * Reserve a new state inside a caller-owned database transaction.
	 *
	 * @param callable(array<mixed>): array<mixed> $callback Mutation.
	 * @return callable(): void
	 */
	private function reserve_transactionally( callable $callback ): callable {
		$query = $this->wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1 FOR UPDATE',
			$this->wpdb->options,
			self::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( null === $row && '' !== $this->wpdb->last_error ) {
			throw new RuntimeException( 'The background job store could not be read.' );
		}

		$existed  = is_array( $row );
		$previous = $existed ? maybe_unserialize( (string) $row['option_value'] ) : array();
		$previous = is_array( $previous ) ? $previous : array();
		$next     = $callback( $previous );
		$value    = maybe_serialize( $next );
		$query    = $existed
		? $this->wpdb->prepare(
			'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s',
			$this->wpdb->options,
			$value,
			'off',
			self::OPTION
		)
		: $this->wpdb->prepare(
			'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
			$this->wpdb->options,
			self::OPTION,
			$value,
			'off'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by one of the fixed statements above.
		if ( false === $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'The background jobs could not be reserved.' );
		}

		return static function () use ( $existed, $previous, $next ): void {
			self::invalidate_caches();
			if ( $existed ) {
				do_action( 'updated_option', self::OPTION, $previous, $next );
				return;
			}
			do_action( 'added_option', self::OPTION, $next );
		};
	}

	/**
	 * @return array{exists: bool, serialized: string, autoload: string}
	 */
	private function snapshot(): array {
		$query = $this->wpdb->prepare(
			'SELECT option_value, autoload FROM %i WHERE option_name = %s LIMIT 1',
			$this->wpdb->options,
			self::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row )
		? array(
			'exists'     => true,
			'serialized' => (string) $row['option_value'],
			'autoload'   => (string) $row['autoload'],
		)
		: array(
			'exists'     => false,
			'serialized' => '',
			'autoload'   => '',
		);
	}

	private static function invalidate_caches(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * @param array<mixed> $state Persisted job state.
	 */
	private static function hydrate( array $state ): ?Job {
		try {
			return Job::from_array( $state );
		} catch ( DomainException ) {
			return null;
		}
	}

	/**
	 * @param array<mixed> $jobs Stored states.
	 */
	private static function assert_within_limits( array $jobs ): void {
		if ( ! self::within_limits( $jobs ) ) {
			throw new RuntimeException( 'The bounded background job store exceeds its limits.' );
		}
	}

	/**
	 * @param array<mixed> $jobs Stored states.
	 */
	private static function within_limits( array $jobs ): bool {
		return self::JOB_LIMIT >= count( $jobs )
		&& self::BYTE_LIMIT >= strlen( maybe_serialize( $jobs ) );
	}

	/**
	 * @param array<mixed> $stored Stored job states.
	 */
	private static function has_active_equivalent( array $stored, Job $candidate, string $payload_key ): bool {
		$value = $candidate->payload()[ $payload_key ] ?? null;
		foreach ( $stored as $state ) {
			if ( ! is_array( $state ) ) {
				continue;
			}
			$current = self::hydrate( $state );
			if (
				null !== $current
				&& $current->type() === $candidate->type()
				&& ! $current->is_terminal()
				&& ( $current->payload()[ $payload_key ] ?? null ) === $value
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $value Payload.
	 * @return array<string, mixed>
	 */
	private static function replace_tokens( array $value, string $old_code, string $new_code ): array {
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::replace_tokens( $item, $old_code, $new_code );
			} elseif ( is_string( $item ) && $old_code === $item ) {
				$value[ $key ] = $new_code;
			}
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $value Payload.
	 */
	private static function contains_token( array $value, string $code ): bool {
		foreach ( $value as $item ) {
			if ( is_array( $item ) && self::contains_token( $item, $code ) ) {
				return true;
			}
			if ( is_string( $item ) && $code === $item ) {
				return true;
			}
		}

		return false;
	}
}
