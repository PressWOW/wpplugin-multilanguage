<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use DomainException;
use wpdb;

final class Group_Membership_Store {

	private const UUID_ATTEMPTS = 5;
	private bool $term_mode;
	private string $kind;
	private string $core_table;
	private string $core_id_column;
	private string $cache_domain;

	public function __construct( private wpdb $wpdb, private string $table, private string $object_column, private string $order_column, private Group_Lock $group_lock, private Cache_Versions $cache_versions, private ?Closure $uuid_generator = null, private ?Closure $mutation_checkpoint = null, private string $write_conflict_message = 'The requested translation membership conflicts with existing data.' ) {
		foreach ( array( $object_column, $order_column ) as $column ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]*$/D', $column ) ) {
				throw new DomainException( 'Membership column identifiers must contain lowercase ASCII letters, numbers, and underscores.' );
			}
		}
		$this->term_mode      = 'term_taxonomy_id' === $object_column;
		$this->kind           = $this->term_mode ? 'term' : 'post';
		$this->core_table     = $this->term_mode ? $wpdb->terms : $wpdb->posts;
		$this->core_id_column = $this->term_mode ? 'term_id' : 'ID';
		$this->cache_domain   = $this->term_mode ? 'terms' : 'posts';
	}

	/** @return array<string, scalar>|null */
	public function find_by_object( int $object_id ): ?array {
		return $this->fetch_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d', $this->table, $this->object_column, $object_id ) );
	}
	/** @return array<string, scalar>|null */
	public function find_by_object_for_update( int $object_id, string $error_message ): ?array {
		return $this->fetch_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d FOR UPDATE', $this->table, $this->object_column, $object_id ), $error_message );
	}
	/** @return array<int, array<string, scalar>> */
	public function find_group( string $group_id ): array {
		$this->assert_group_id( $group_id );
		return $this->fetch_rows( $this->wpdb->prepare( 'SELECT * FROM %i WHERE group_id = %s ORDER BY language, %i', $this->table, $group_id, $this->order_column ) );
	}
	/** @return array<int, array<string, scalar>> */
	public function find_group_for_update( string $group_id, string $error_message ): array {
		$this->assert_group_id( $group_id );
		return $this->fetch_rows( $this->wpdb->prepare( 'SELECT * FROM %i WHERE group_id = %s ORDER BY language, %i FOR UPDATE', $this->table, $group_id, $this->order_column ), $error_message );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function with_group_lock( string $group_id, callable $operation ): mixed {
		$this->assert_group_id( $group_id );
		return $this->group_lock->run( $group_id, $operation );
	}

	/**
	 * @template T
	 * @param array<int, string> $group_ids
	 * @param callable(): T      $operation
	 * @return T
	 */
	public function with_group_locks( array $group_ids, callable $operation ): mixed {
		foreach ( $group_ids as $group_id ) {
			$this->assert_group_id( $group_id );
		}
		return $this->group_lock->run_many( $group_ids, $operation );
	}

	/** @param callable(string, bool, bool): ?Repository_Mutation $attempt */
	public function allocate_group( ?string $group_id, callable $attempt, string $explicit_error, string $exhausted_error ): Repository_Mutation {
		if ( null !== $group_id ) {
			$this->assert_group_id( $group_id );
			return $attempt( $group_id, false, true ) ?? $this->conflict( $explicit_error );
		}
		for ( $i = 0; $i < self::UUID_ATTEMPTS; ++$i ) {
			$result = $attempt( $this->generate_group_id(), true, false );
			if ( null !== $result ) {
				return $result;
			}
		}
		$this->conflict( $exhausted_error );
	}

	public function group_exists( string $group_id ): bool {
		return null !== $this->fetch_var( $this->wpdb->prepare( 'SELECT 1 FROM %i WHERE group_id = %s LIMIT 1 FOR UPDATE', $this->table, $group_id ) );
	}
	/** @return array<string, scalar>|null */
	public function lock_destination( string $group_id, string $language, int $source_object_id ): ?array {
		return $this->fetch_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE group_id = %s AND language = %s AND %i <> %d LIMIT 1 FOR UPDATE', $this->table, $group_id, $language, $this->object_column, $source_object_id ) );
	}
	/** @return array<string, scalar>|null */
	public function lock_expected_group( int $object_id, ?string $expected_group_id, string $lock_error, string $changed_error ): ?array {
		$row = $this->find_by_object_for_update( $object_id, $lock_error );
		if ( ( $row['group_id'] ?? null ) !== $expected_group_id ) {
			$this->conflict( $changed_error );
		}
		return $row;
	}

	public function query_or_conflict( string $query, ?string $error_message = null ): int {
		$previous = $this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass a prepared query.
		$result = $this->wpdb->query( $query );
		$this->wpdb->suppress_errors( $previous );
		return false === $result ? $this->conflict( $error_message ?? $this->write_conflict_message ) : $result;
	}

	/**
	 * @param array<int|string, mixed> $affected
	 * @param callable(mixed): void    $clean
	 */
	public function invalidate( array $affected, string $domain, callable $clean ): void {
		$affected = array_values( array_unique( $affected, SORT_REGULAR ) );
		if ( array() === $affected ) {
			return;
		}
		foreach ( $affected as $object ) {
			$clean( $object );
		}
		$this->cache_versions->bump( $domain );
	}

	public function checkpoint( string $name ): void {
		if ( null !== $this->mutation_checkpoint ) {
			( $this->mutation_checkpoint )( $name );
		}
	}
	public function assert_language( string $language ): void {
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			throw new DomainException( 'Language codes must contain exactly two lowercase ASCII letters.' );
		}
	}
	public function assert_group_id( string $group_id ): void {
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $group_id ) ) {
			throw new DomainException( 'Translation group IDs must be canonical UUIDv4 values.' );
		}
	}

	/** @return array<string, scalar>|null */
	public function lock_object_if_present( int $object_id, bool $for_update = true ): ?array {
		$suffix = $for_update ? ' FOR UPDATE' : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed optional FOR UPDATE suffix.
		$query = $this->term_mode ? $this->wpdb->prepare( "SELECT term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_taxonomy_id = %d{$suffix}", $this->wpdb->term_taxonomy, $object_id ) : $this->wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID = %d{$suffix}", $this->wpdb->posts, $object_id );
		return $this->fetch_row( $query );
	}
	/** @return array<string, scalar> */
	public function read_object_or_fail( int $object_id ): array {
		return $this->require_object_row( $this->lock_object_if_present( $object_id, false ) );
	}
	/** @return array<string, scalar> */
	public function lock_object_or_fail( int $object_id ): array {
		return $this->require_object_row( $this->lock_object_if_present( $object_id, true ) );
	}

	public function insert( Transaction $transaction, int $object_id, int $resource_id, ?string $taxonomy, string $language, ?string $group_id, bool $publish_invalidation = true ): Repository_Mutation {
		$this->validate_write( $object_id, $resource_id, $taxonomy, $language );
		$label = $this->term_mode ? 'term ' : '';
		return $this->allocate_group(
			$group_id,
			fn( string $candidate, bool $must_be_new, bool $require_exact ): ?Repository_Mutation => $this->run_locked(
				$transaction,
				$candidate,
				function ( array &$affected ) use ( $candidate, $object_id, $resource_id, $taxonomy, $language, $must_be_new, $require_exact ): ?Repository_Mutation {
					$this->lock_identity( $object_id, $resource_id, $taxonomy );
					$existing = $this->find_by_object( $object_id );
					if ( null !== $existing ) {
						if ( $language === $existing['language'] && ( ! $require_exact || $candidate === $existing['group_id'] ) ) {
							$affected[] = $this->affected_identity( $resource_id, $taxonomy );
							$this->write_object_language( $resource_id, $language );
							return new Repository_Mutation( $this->membership_from_row( $existing ) );
						}
						$this->conflict( "The {$this->kind} already belongs to a translation group." );
					}
					if ( $must_be_new && $this->group_exists( $candidate ) ) {
						return null;
					}
					$this->assert_group_compatible( $candidate, $taxonomy );
					return $this->persist_new_membership( $affected, $candidate, $object_id, $resource_id, $taxonomy, $language, 'membership_inserted' );
				},
				$publish_invalidation
			),
			"The explicit {$label}translation group could not be created.",
			"Unable to allocate a unique {$label}translation group ID."
		);
	}
	public function insert_from_source( Transaction $transaction, int $object_id, int $resource_id, ?string $taxonomy, string $language, int $source_object_id ): Repository_Mutation {
		$this->validate_write( $object_id, $resource_id, $taxonomy, $language );
		$group_id = $this->current_group_id( $source_object_id ) ?? $this->conflict( "The selected source {$this->kind} is no longer grouped." );
		return $this->run_locked(
			$transaction,
			$group_id,
			function ( array &$affected ) use ( $object_id, $resource_id, $taxonomy, $language, $source_object_id, $group_id ): Repository_Mutation {
				$ids = array_values( array_unique( array( $object_id, $source_object_id ) ) );
				sort( $ids, SORT_NUMERIC );
				foreach ( $ids as $candidate_id ) {
					if ( $source_object_id === $candidate_id ) {
						$this->lock_source_object( $candidate_id );
					} else {
						$this->lock_object_or_fail( $candidate_id );
					}
				}
				$this->lock_identity( $object_id, $resource_id, $taxonomy );
				$this->lock_source_in_group( $source_object_id, $group_id, $taxonomy );
				$existing = $this->find_by_object_for_update( $object_id, "The {$this->kind} membership could not be locked." );
				if ( null !== $existing ) {
					if ( $group_id === $existing['group_id'] && $language === $existing['language'] ) {
						if ( $this->term_mode && $taxonomy !== $existing['taxonomy'] ) {
							throw new Repository_Conflict( 'The selected source term is no longer in that translation group.' );
						}
						$this->write_object_language( $resource_id, $language );
						return new Repository_Mutation( $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language ) );
					}
					$this->conflict( "The {$this->kind} already belongs to a translation group." );
				}
				return $this->persist_new_membership( $affected, $group_id, $object_id, $resource_id, $taxonomy, $language );
			}
		);
	}

	/** @param callable(): Repository_Mutation $prepare_source */
	public function replace( Transaction $transaction, int $object_id, int $resource_id, ?string $taxonomy, string $group_id, string $language, bool $replace_occupied, ?int $source_object_id, callable $prepare_source ): Repository_Mutation {
		$this->assert_group_id( $group_id );
		$this->validate_write( $object_id, $resource_id, $taxonomy, $language );
		$expected_source_group_id = $this->current_group_id( $object_id );
		return $this->with_group_locks(
			null !== $expected_source_group_id ? array( $group_id, $expected_source_group_id ) : array( $group_id ),
			function () use ( $transaction, $object_id, $resource_id, $taxonomy, $group_id, $language, $replace_occupied, $source_object_id, $prepare_source, $expected_source_group_id ): Repository_Mutation {
				$this->assert_group_compatible( $group_id, $taxonomy );
				$transaction->run(
					function () use ( $object_id, $resource_id, $taxonomy, $group_id, $language, $replace_occupied, $source_object_id ): void {
						if ( null !== $source_object_id ) {
							$this->lock_source_object( $source_object_id );
							$this->lock_source_in_group( $source_object_id, $group_id, $taxonomy );
						}
						$this->lock_identity( $object_id, $resource_id, $taxonomy );
						if ( ! $replace_occupied && null !== $this->lock_destination( $group_id, $language, $object_id ) ) {
							throw Repository_Conflict::occupied_language();
						}
					}
				);
				$source_prepared = null === $this->find_by_object( $object_id ) && null !== $prepare_source()->linked;
				$this->checkpoint( 'source_ready' );
				return $this->run_locked(
					$transaction,
					null,
					function ( array &$affected ) use ( $object_id, $resource_id, $taxonomy, $group_id, $language, $replace_occupied, $expected_source_group_id, $source_prepared ): Repository_Mutation {
						$this->lock_identity( $object_id, $resource_id, $taxonomy );
						$this->assert_group_compatible( $group_id, $taxonomy );
						$existing = $this->find_by_object( $object_id );
						if ( ( null === $expected_source_group_id && ! $source_prepared && null !== $existing ) || ( null !== $expected_source_group_id && ( $existing['group_id'] ?? null ) !== $expected_source_group_id ) ) {
							$this->conflict( "The source {$this->kind} translation group changed concurrently; retry." );
						}
						if ( null === $existing ) {
							$this->conflict( 'The durable ' . ( $this->term_mode ? 'term source' : 'source' ) . ' membership is missing; retry source preparation.' );
						}
						$moved    = $group_id !== $existing['group_id'] || $language !== $existing['language'];
						$unlinked = array();
						if ( $moved ) {
							$destination = $this->lock_destination( $group_id, $language, $object_id );
							$this->checkpoint( 'destination_locked' );
							if ( null !== $destination ) {
								if ( ! $replace_occupied ) {
									throw Repository_Conflict::occupied_language();
								}
								if ( 1 !== $this->query_or_conflict( $this->wpdb->prepare( 'DELETE FROM %i WHERE group_id = %s AND language = %s AND %i = %d', $this->table, $group_id, $language, $this->object_column, (int) $destination[ $this->object_column ] ) ) ) {
									$this->conflict( "The destination {$this->kind} membership changed concurrently; retry." );
								}
								$unlinked[] = $this->membership_from_row( $destination );
								$affected[] = $this->affected_identity( $this->term_mode ? (int) $destination['term_id'] : (int) $destination['post_id'], $this->term_mode ? (string) $destination['taxonomy'] : null );
							}
							if ( ! $source_prepared ) {
								$unlinked[] = $this->membership_from_row( $existing );
							}
							$this->checkpoint( 'destination_released' );
							$this->query_or_conflict( $this->wpdb->prepare( 'UPDATE %i SET group_id = %s, language = %s WHERE %i = %d', $this->table, $group_id, $language, $this->object_column, $object_id ) );
						}
						$affected[] = $this->affected_identity( $resource_id, $taxonomy );
						$this->write_object_language( $resource_id, $language );
						$this->checkpoint( 'before_replace_verify' );
						$row = $this->find_by_object( $object_id );
						if ( null === $row || $group_id !== $row['group_id'] || $language !== $row['language'] || $language !== $this->read_object_language( $resource_id ) || ( $this->term_mode && ( $resource_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) ) ) {
							$this->conflict( ucfirst( $this->kind ) . ' replacement did not reach its final state; retry the operation.' );
						}
						$current = $moved ? $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language ) : null;
						return null !== $current ? new Repository_Mutation( $current, $current, $unlinked ) : Repository_Mutation::none();
					}
				);
			}
		);
	}

	public function remove( Transaction $transaction, int $object_id ): Repository_Mutation {
		$group_id = $this->current_group_id( $object_id );
		return $this->run_locked(
			$transaction,
			$group_id,
			function ( array &$affected ) use ( $object_id, $group_id ): Repository_Mutation {
				$this->lock_object_if_present( $object_id );
				if ( $this->term_mode ) {
					$this->checkpoint( 'before_remove_membership_lock' );
				}
				$existing = $this->find_by_object_for_update( $object_id, "The {$this->kind} membership could not be locked." );
				if ( null === $existing ) {
					return Repository_Mutation::none();
				}
				if ( null !== $group_id && $group_id !== $existing['group_id'] ) {
					$this->conflict( "The {$this->kind} translation group changed concurrently; retry." );
				}
				$affected[] = $this->affected_identity( $this->term_mode ? (int) $existing['term_id'] : (int) $existing['post_id'], $this->term_mode ? (string) $existing['taxonomy'] : null );
				$deleted    = $this->query_or_conflict( $this->wpdb->prepare( 'DELETE FROM %i WHERE %i = %d', $this->table, $this->object_column, $object_id ) );
				$this->checkpoint( 'membership_deleted' );
				return 0 < $deleted ? new Repository_Mutation( null, null, array( $this->membership_from_row( $existing ) ) ) : Repository_Mutation::none();
			},
			true,
			true
		);
	}

	/** @param Closure(array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}): void|null $before_commit */
	public function change_language( Transaction $transaction, int $object_id, int $resource_id, ?string $taxonomy, string $language, ?Closure $before_commit = null ): Repository_Mutation {
		$this->validate_write( $object_id, $resource_id, $taxonomy, $language );
		$group_id = $this->current_group_id( $object_id );
		return $this->run_locked(
			$transaction,
			$group_id,
			function ( array &$affected ) use ( $object_id, $resource_id, $taxonomy, $language, $group_id, $before_commit ): Repository_Mutation {
				$this->lock_identity( $object_id, $resource_id, $taxonomy );
				$this->lock_expected_group( $object_id, $group_id, "The {$this->kind} membership could not be locked.", "The {$this->kind} translation group changed concurrently; retry." );
				$old_language = $this->read_object_language( $resource_id );
				$affected[]   = $this->affected_identity( $resource_id, $taxonomy );
				$transition   = array(
					'object_id'    => $object_id,
					'old_language' => $old_language,
					'new_language' => $language,
					'public_id'    => $this->term_mode ? $resource_id : 0,
					'taxonomy'     => $this->term_mode ? (string) $taxonomy : '',
				);
				if ( null !== $before_commit ) {
					$before_commit( $transition );
				}
				$this->query_or_conflict( $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE %i = %d', $this->table, $language, $this->object_column, $object_id ) );
				$this->checkpoint( 'membership_language_updated' );
				$this->write_object_language( $resource_id, $language );
				return $old_language === $language ? Repository_Mutation::none() : new Repository_Mutation( null, null, array(), $transition );
			},
			true,
			true
		);
	}

	/**
	 * @template T
	 * @param callable(array<int, int|array{0: int, 1: string}>&): T $operation
	 * @return T
	 */
	private function run_locked( Transaction $transaction, ?string $group_id, callable $operation, bool $publish_invalidation = true, bool $checkpoint_group_lock = false ): mixed {
		$run = function () use ( $transaction, $operation, $publish_invalidation ): mixed {
			$affected = array();
			$after    = $publish_invalidation ? function () use ( &$affected ): void {
				$this->invalidate( $affected, $this->cache_domain, $this->term_mode ? static fn( array $t ) => clean_term_cache( $t[0], $t[1] ) : clean_post_cache( ... ) );
			} : null;
			return $transaction->run(
				static function () use ( $operation, &$affected ): mixed {
					return $operation( $affected );
				},
				$after
			);
		};
		if ( null === $group_id ) {
			return $run();
		}
		return $this->with_group_lock(
			$group_id,
			$checkpoint_group_lock ? function () use ( $run ): mixed {
				$this->checkpoint( 'group_locked' );
				return $run();
			} : $run
		);
	}
	/** @param array<int, int|array{0: int, 1: string}> $affected */
	private function persist_new_membership( array &$affected, string $group_id, int $object_id, int $resource_id, ?string $taxonomy, string $language, ?string $checkpoint = null ): Repository_Mutation {
		$affected[] = $this->affected_identity( $resource_id, $taxonomy );
		$now        = current_time( 'mysql', true );
		$this->query_or_conflict( $this->term_mode ? $this->wpdb->prepare( 'INSERT INTO %i (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at) VALUES (%s, %d, %d, %s, %s, %s)', $this->table, $group_id, $object_id, $resource_id, (string) $taxonomy, $language, $now ) : $this->wpdb->prepare( 'INSERT INTO %i (group_id, post_id, language, created_at) VALUES (%s, %d, %s, %s)', $this->table, $group_id, $object_id, $language, $now ) );
		if ( null !== $checkpoint ) {
			$this->checkpoint( $checkpoint );
		}
		$this->write_object_language( $resource_id, $language );
		$current = $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language );
		return new Repository_Mutation( $current, $current );
	}
	private function current_group_id( int $object_id ): ?string {
		$row = $this->find_by_object( $object_id );
		return is_array( $row ) ? (string) $row['group_id'] : null;
	}
	/** @return array<string, scalar>|null */
	private function fetch_row( string $query, ?string $error_message = null ): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass a prepared query.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( null !== $error_message && ! is_array( $row ) && '' !== $this->wpdb->last_error ) {
			$this->conflict( $error_message );
		}
		return is_array( $row ) ? $row : null;
	}
	/** @return array<int, array<string, scalar>> */
	private function fetch_rows( string $query, ?string $error_message = null ): array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass a prepared query.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( null !== $error_message && ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) ) {
			$this->conflict( $error_message );
		}
		return is_array( $rows ) ? $rows : array();
	}
	private function fetch_var( string $query ): ?string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass a prepared query.
		$value = $this->wpdb->get_var( $query );
		return is_string( $value ) ? $value : null;
	}
	private function conflict( string $message ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
		throw new Repository_Conflict( $message );
	}
	/**
	 * @param array<string, scalar>|null $row
	 * @return array<string, scalar>
	 */
	private function require_object_row( ?array $row ): array {
		if ( null === $row ) {
			throw new DomainException( $this->term_mode ? 'The term taxonomy row does not exist.' : 'The post does not exist.' );
		}
		if ( ! $this->term_mode && 'revision' === $row['post_type'] ) {
			throw new DomainException( 'Revisions and autosaves cannot belong to translation groups.' );
		}
		return $row;
	}
	private function lock_source_object( int $source_object_id ): void {
		try {
			$this->lock_object_or_fail( $source_object_id );
		} catch ( DomainException ) {
			$this->conflict( "The selected source {$this->kind} no longer exists." );
		}
	}
	private function lock_source_in_group( int $source_object_id, string $group_id, ?string $taxonomy ): void {
		$locked = $this->lock_expected_group( $source_object_id, $group_id, "The selected source {$this->kind} membership could not be locked.", "The selected source {$this->kind} is no longer in that translation group." );
		if ( null === $locked || ( $this->term_mode && $taxonomy !== $locked['taxonomy'] ) ) {
			$this->conflict( "The selected source {$this->kind} is no longer in that translation group." );
		}
	}
	private function validate_write( int $object_id, int $resource_id, ?string $taxonomy, string $language ): void {
		$this->assert_language( $language );
		if ( $this->term_mode ) {
			if ( null === $taxonomy || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $taxonomy ) ) {
				throw new DomainException( 'Invalid taxonomy identifier.' );
			}
		} elseif ( $object_id !== $resource_id || null !== $taxonomy ) {
			throw new DomainException( 'Post membership identities must contain only one post ID.' );
		}
	}
	/** @return array<string, scalar> */
	private function lock_identity( int $object_id, int $resource_id, ?string $taxonomy ): array {
		$this->validate_write( $object_id, $resource_id, $taxonomy, 'en' );
		$row = $this->lock_object_or_fail( $object_id );
		if ( $this->term_mode && ( $resource_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) ) {
			throw new DomainException( 'The term does not belong to the requested taxonomy row.' );
		}
		return $row;
	}
	private function assert_group_compatible( string $group_id, ?string $taxonomy ): void {
		if ( ! $this->term_mode ) {
			return;
		}
		$existing_taxonomy = $this->fetch_var( $this->wpdb->prepare( 'SELECT taxonomy FROM %i WHERE group_id = %s LIMIT 1 FOR UPDATE', $this->table, $group_id ) );
		if ( null !== $existing_taxonomy && $taxonomy !== $existing_taxonomy ) {
			throw new Repository_Conflict( 'Term translation groups cannot cross taxonomies.' );
		}
	}
	private function write_object_language( int $resource_id, string $language ): void {
		$this->query_or_conflict( $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE %i = %d', $this->core_table, $language, $this->core_id_column, $resource_id ) );
	}
	private function read_object_language( int $resource_id ): ?string {
		return $this->fetch_var( $this->wpdb->prepare( 'SELECT language FROM %i WHERE %i = %d', $this->core_table, $this->core_id_column, $resource_id ) );
	}

	/**
	 * @param array<string, scalar> $row
	 * @return array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string}
	 */
	private function membership_from_row( array $row ): array {
		return $this->membership_record( (string) $row['group_id'], (int) $row[ $this->object_column ], $this->term_mode ? (int) $row['term_id'] : 0, $this->term_mode ? (string) $row['taxonomy'] : null, (string) $row['language'] );
	}
	/** @return array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string} */
	private function membership_record( string $group_id, int $object_id, int $resource_id, ?string $taxonomy, string $language ): array {
		return array(
			'group_id'  => $group_id,
			'object_id' => $object_id,
			'language'  => $language,
			'public_id' => $this->term_mode ? $resource_id : 0,
			'taxonomy'  => $this->term_mode ? (string) $taxonomy : '',
		);
	}
	/** @return int|array{0: int, 1: string} */
	private function affected_identity( int $resource_id, ?string $taxonomy ): int|array {
		return $this->term_mode ? array( $resource_id, (string) $taxonomy ) : $resource_id;
	}
	private function generate_group_id(): string {
		if ( null !== $this->uuid_generator ) {
			$group_id = (string) ( $this->uuid_generator )();
			$this->assert_group_id( $group_id );
			return $group_id;
		}
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}
