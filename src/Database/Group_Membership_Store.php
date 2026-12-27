<?php
/**
 * Shared translation-group membership persistence and mutation workflows.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use DomainException;
use wpdb;

/**
 * Owns low-level membership storage, locking, UUID allocation, cache invalidation, and post/term mutation workflows.
 */
final class Group_Membership_Store {

	private const UUID_ATTEMPTS = 5;

	public function __construct(
		private wpdb $wpdb,
		private string $table,
		private string $object_column,
		private string $order_column,
		private Group_Lock $group_lock,
		private Cache_Versions $cache_versions,
		private ?Closure $uuid_generator = null,
		private ?Closure $mutation_checkpoint = null,
		private string $write_conflict_message = 'The requested translation membership conflicts with existing data.'
	) {
		$this->assert_identifier( $object_column );
		$this->assert_identifier( $order_column );
	}

	/** @return array<string, scalar>|null */
	public function find_by_object( int $object_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE %i = %d',
			$this->table,
			$this->object_column,
			$object_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with internal identifiers.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, scalar>|null */
	public function find_by_object_for_update( int $object_id, string $error_message ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE %i = %d FOR UPDATE',
			$this->table,
			$this->object_column,
			$object_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with internal identifiers.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $row ) && '' !== $this->wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $error_message );
		}

		return is_array( $row ) ? $row : null;
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group( string $group_id ): array {
		$this->assert_group_id( $group_id );
		$query = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE group_id = %s ORDER BY language, %i',
			$this->table,
			$group_id,
			$this->order_column
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with internal identifiers.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group_for_update( string $group_id, string $error_message ): array {
		$this->assert_group_id( $group_id );
		$query = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE group_id = %s ORDER BY language, %i FOR UPDATE',
			$this->table,
			$group_id,
			$this->order_column
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with internal identifiers.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $error_message );
		}

		return $rows;
	}

	/**
	 * @template T
	 * @param callable(): T $operation Serialized operation.
	 * @return T
	 */
	public function with_group_lock( string $group_id, callable $operation ): mixed {
		$this->assert_group_id( $group_id );

		return $this->group_lock->run( $group_id, $operation );
	}

	/**
	 * @template T
	 * @param array<int, string> $group_ids Group identifiers.
	 * @param callable(): T      $operation Serialized operation.
	 * @return T
	 */
	public function with_group_locks( array $group_ids, callable $operation ): mixed {
		foreach ( $group_ids as $group_id ) {
			$this->assert_group_id( $group_id );
		}

		return $this->group_lock->run_many( $group_ids, $operation );
	}

	/** @param callable(string, bool, bool): ?Repository_Mutation $attempt */
	public function allocate_group(
		?string $group_id,
		callable $attempt,
		string $explicit_error,
		string $exhausted_error
	): Repository_Mutation {
		if ( null !== $group_id ) {
			$this->assert_group_id( $group_id );
			$result = $attempt( $group_id, false, true );
			if ( null === $result ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
				throw new Repository_Conflict( $explicit_error );
			}

			return $result;
		}

		for ( $attempt_number = 0; $attempt_number < self::UUID_ATTEMPTS; ++$attempt_number ) {
			$result = $attempt( $this->generate_candidate(), true, false );
			if ( null !== $result ) {
				return $result;
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
		throw new Repository_Conflict( $exhausted_error );
	}

	public function group_exists( string $group_id ): bool {
		$query = $this->wpdb->prepare(
			'SELECT 1 FROM %i WHERE group_id = %s LIMIT 1 FOR UPDATE',
			$this->table,
			$group_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with an internal identifier.
		return null !== $this->wpdb->get_var( $query );
	}

	/** @return array<string, scalar>|null */
	public function lock_destination( string $group_id, string $language, int $source_object_id ): ?array {
		$query = $this->wpdb->prepare(
			'SELECT * FROM %i
			WHERE group_id = %s AND language = %s AND %i <> %d LIMIT 1 FOR UPDATE',
			$this->table,
			$group_id,
			$language,
			$this->object_column,
			$source_object_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with internal identifiers.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/** @return array<string, scalar>|null */
	public function lock_expected_group(
		int $object_id,
		?string $expected_group_id,
		string $lock_error,
		string $changed_error
	): ?array {
		$row = $this->find_by_object_for_update( $object_id, $lock_error );
		if (
			( null === $expected_group_id && null !== $row )
			|| (
				null !== $expected_group_id
				&& ( null === $row || $expected_group_id !== $row['group_id'] )
			)
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $changed_error );
		}

		return $row;
	}

	/**
	 * @return array{existing: array<string, scalar>, destination: array<string, scalar>|null, moved: bool}
	 */
	public function prepare_replacement(
		int $object_id,
		?string $expected_group_id,
		bool $source_prepared,
		string $group_id,
		string $language,
		bool $replace_occupied,
		string $source_changed_error,
		string $source_missing_error,
		string $destination_changed_error
	): array {
		$existing = $this->find_by_object( $object_id );
		if (
			( null === $expected_group_id && ! $source_prepared && null !== $existing )
			|| (
				null !== $expected_group_id
				&& ( null === $existing || $expected_group_id !== $existing['group_id'] )
			)
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $source_changed_error );
		}
		if ( null === $existing ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $source_missing_error );
		}
		if ( $group_id === $existing['group_id'] && $language === $existing['language'] ) {
			return array(
				'existing'    => $existing,
				'destination' => null,
				'moved'       => false,
			);
		}

		$destination = $this->lock_destination( $group_id, $language, $object_id );
		$this->checkpoint( 'destination_locked' );
		if ( null !== $destination && ! $replace_occupied ) {
			throw Repository_Conflict::occupied_language();
		}
		if ( null !== $destination && 1 !== $this->query_or_conflict(
			$this->wpdb->prepare(
				'DELETE FROM %i WHERE group_id = %s AND language = %s AND %i = %d',
				$this->table,
				$group_id,
				$language,
				$this->object_column,
				(int) $destination[ $this->object_column ]
			)
		) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $destination_changed_error );
		}

		return array(
			'existing'    => $existing,
			'destination' => $destination,
			'moved'       => true,
		);
	}

	public function move_membership( int $object_id, string $group_id, string $language ): void {
		$this->checkpoint( 'destination_released' );
		$this->query_or_conflict(
			$this->wpdb->prepare(
				'UPDATE %i SET group_id = %s, language = %s WHERE %i = %d',
				$this->table,
				$group_id,
				$language,
				$this->object_column,
				$object_id
			)
		);
	}

	public function change_membership_language( int $object_id, string $language ): void {
		$this->query_or_conflict(
			$this->wpdb->prepare(
				'UPDATE %i SET language = %s WHERE %i = %d',
				$this->table,
				$language,
				$this->object_column,
				$object_id
			)
		);
		$this->checkpoint( 'membership_language_updated' );
	}

	public function delete_membership( int $object_id ): int {
		$result = $this->query_or_conflict(
			$this->wpdb->prepare(
				'DELETE FROM %i WHERE %i = %d',
				$this->table,
				$this->object_column,
				$object_id
			)
		);
		$this->checkpoint( 'membership_deleted' );

		return $result;
	}

	/** @return array<string, scalar>|null */
	public function find_final_membership( int $object_id, string $group_id, string $language ): ?array {
		$row = $this->find_by_object( $object_id );
		if ( null === $row || $group_id !== $row['group_id'] || $language !== $row['language'] ) {
			return null;
		}

		return $row;
	}

	public function query_or_conflict( string $query, ?string $error_message = null ): int {
		$previous = $this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass a prepared query or a value-free fixed query.
		$result = $this->wpdb->query( $query );
		$this->wpdb->suppress_errors( $previous );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( $error_message ?? $this->write_conflict_message );
		}

		return $result;
	}

	/**
	 * @param array<int|string, mixed> $affected Affected cache identities.
	 * @param callable(mixed): void    $clean    Object-specific cache cleaner.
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

	/**
	 * Lock a WordPress post or term_taxonomy row if it exists.
	 *
	 * @return array<string, scalar>|null
	 */
	public function lock_object_if_present( int $object_id ): ?array {
		if ( $this->is_term() ) {
			$query = $this->wpdb->prepare(
				'SELECT term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_taxonomy_id = %d FOR UPDATE',
				$this->wpdb->term_taxonomy,
				$object_id
			);
		} else {
			$query = $this->wpdb->prepare(
				'SELECT ID, post_type FROM %i WHERE ID = %d FOR UPDATE',
				$this->wpdb->posts,
				$object_id
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Lock a WordPress post or term_taxonomy row or fail with DomainException.
	 *
	 * @return array<string, scalar>
	 */
	public function lock_object_or_fail( int $object_id ): array {
		$row = $this->lock_object_if_present( $object_id );
		if ( $this->is_term() ) {
			if ( null === $row ) {
				throw new DomainException( 'The term taxonomy row does not exist.' );
			}

			return $row;
		}

		if ( null === $row ) {
			throw new DomainException( 'The post does not exist.' );
		}
		if ( 'revision' === $row['post_type'] ) {
			throw new DomainException( 'Revisions and autosaves cannot belong to translation groups.' );
		}

		return $row;
	}

	/**
	 * Insert one standalone or explicit-group membership.
	 */
	public function insert(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language,
		?string $group_id,
		bool $publish_invalidation = true
	): Repository_Mutation {
		$this->assert_language( $language );
		$this->validate_identity( $object_id, $resource_id, $taxonomy );

		return $this->allocate_group(
			$group_id,
			fn( string $candidate, bool $must_be_new_group, bool $require_exact_group ): ?Repository_Mutation =>
				$this->attempt_insert(
					$transaction,
					$candidate,
					$object_id,
					$resource_id,
					$taxonomy,
					$language,
					$must_be_new_group,
					$require_exact_group,
					$publish_invalidation
				),
			$this->is_term()
				? 'The explicit term translation group could not be created.'
				: 'The explicit translation group could not be created.',
			$this->is_term()
				? 'Unable to allocate a unique term translation group ID.'
				: 'Unable to allocate a unique translation group ID.'
		);
	}

	/**
	 * Insert a membership into an existing source object's group.
	 */
	public function insert_from_source(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language,
		int $source_object_id
	): Repository_Mutation {
		$this->assert_language( $language );
		$this->validate_identity( $object_id, $resource_id, $taxonomy );
		$source = $this->find_by_object( $source_object_id );
		if ( null === $source ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
			throw new Repository_Conflict( 'The selected source ' . $this->kind() . ' is no longer grouped.' );
		}
		$group_id = (string) $source['group_id'];

		return $this->with_group_lock(
			$group_id,
			function () use ( $transaction, $object_id, $resource_id, $taxonomy, $language, $source_object_id, $group_id ): Repository_Mutation {
				$affected = array();

				return $transaction->run(
					function () use ( $object_id, $resource_id, $taxonomy, $language, $source_object_id, $group_id, &$affected ): Repository_Mutation {
						$object_ids = array_values( array_unique( array( $object_id, $source_object_id ) ) );
						sort( $object_ids, SORT_NUMERIC );
						foreach ( $object_ids as $candidate_id ) {
							try {
								$this->lock_object_or_fail( $candidate_id );
							} catch ( DomainException $error ) {
								if ( $source_object_id === $candidate_id ) {
									// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
									throw new Repository_Conflict( 'The selected source ' . $this->kind() . ' no longer exists.' );
								}
								throw $error;
							}
						}
						$this->lock_identity( $object_id, $resource_id, $taxonomy );
						$locked_source = $this->lock_expected_group(
							$source_object_id,
							$group_id,
							'The selected source ' . $this->kind() . ' membership could not be locked.',
							'The selected source ' . $this->kind() . ' is no longer in that translation group.'
						);
						if ( null === $locked_source ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
							throw new Repository_Conflict( 'The selected source ' . $this->kind() . ' is no longer in that translation group.' );
						}
						$this->assert_source_compatible( $locked_source, $taxonomy );
						$existing = $this->find_by_object_for_update(
							$object_id,
							'The ' . $this->kind() . ' membership could not be locked.'
						);
						if ( null !== $existing ) {
							if ( $group_id === $existing['group_id'] && $language === $existing['language'] ) {
								$this->assert_source_compatible( $existing, $taxonomy );
								$this->write_object_language( $resource_id, $language );

								return new Repository_Mutation(
									$this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language )
								);
							}
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
							throw new Repository_Conflict( 'The ' . $this->kind() . ' already belongs to a translation group.' );
						}
						$affected[] = $this->affected_identity( $resource_id, $taxonomy );
						$this->insert_row( $group_id, $object_id, $resource_id, $taxonomy, $language );
						$this->write_object_language( $resource_id, $language );
						$current = $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language );

						return new Repository_Mutation( $current, $current );
					},
					function () use ( &$affected ): void {
						$this->invalidate_affected( $affected );
					}
				);
			}
		);
	}

	/**
	 * Move or replace a membership in one target translation group.
	 *
	 * @param callable(): Repository_Mutation $prepare_source Prepares an ungrouped source before moving.
	 */
	public function replace(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $group_id,
		string $language,
		bool $replace_occupied,
		?int $source_object_id,
		callable $prepare_source
	): Repository_Mutation {
		$this->assert_group_id( $group_id );
		$this->assert_language( $language );
		$this->validate_identity( $object_id, $resource_id, $taxonomy );
		$source_membership        = $this->find_by_object( $object_id );
		$expected_source_group_id = is_array( $source_membership ) ? (string) $source_membership['group_id'] : null;
		$group_ids                = array( $group_id );
		if ( null !== $expected_source_group_id ) {
			$group_ids[] = $expected_source_group_id;
		}

		return $this->with_group_locks(
			$group_ids,
			function () use (
				$transaction,
				$object_id,
				$resource_id,
				$taxonomy,
				$group_id,
				$language,
				$replace_occupied,
				$source_object_id,
				$prepare_source,
				$expected_source_group_id
			): Repository_Mutation {
				$this->assert_group_compatible( $group_id, $taxonomy );
				$this->preflight_replace(
					$transaction,
					$object_id,
					$resource_id,
					$taxonomy,
					$group_id,
					$language,
					$replace_occupied,
					$source_object_id
				);

				$source_prepared = false;
				if ( null === $this->find_by_object( $object_id ) ) {
					$preparation     = $prepare_source();
					$source_prepared = null !== $preparation->linked;
				}
				$this->checkpoint( 'source_ready' );

				return $this->commit_replace(
					$transaction,
					$object_id,
					$resource_id,
					$taxonomy,
					$group_id,
					$language,
					$replace_occupied,
					$expected_source_group_id,
					$source_prepared
				);
			}
		);
	}

	/**
	 * Remove one membership while preserving the underlying WordPress object.
	 */
	public function remove( Transaction $transaction, int $object_id ): Repository_Mutation {
		$membership = $this->find_by_object( $object_id );
		$group_id   = is_array( $membership ) ? (string) $membership['group_id'] : null;
		$operation  = fn(): Repository_Mutation => $this->remove_locked( $transaction, $object_id, $group_id );
		if ( null === $group_id ) {
			return $operation();
		}

		return $this->with_group_lock(
			$group_id,
			function () use ( $operation ): Repository_Mutation {
				$this->checkpoint( 'group_locked' );
				return $operation();
			}
		);
	}

	/**
	 * Change one grouped or ungrouped object's direct language under locks.
	 *
	 * @param Closure(array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}): void|null $before_commit
	 */
	public function change_language(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language,
		?Closure $before_commit = null
	): Repository_Mutation {
		$this->assert_language( $language );
		$this->validate_identity( $object_id, $resource_id, $taxonomy );
		$membership = $this->find_by_object( $object_id );
		$group_id   = is_array( $membership ) ? (string) $membership['group_id'] : null;
		$operation  = fn(): Repository_Mutation => $this->change_language_locked(
			$transaction,
			$object_id,
			$resource_id,
			$taxonomy,
			$language,
			$group_id,
			$before_commit
		);
		if ( null === $group_id ) {
			return $operation();
		}

		return $this->with_group_lock(
			$group_id,
			function () use ( $operation ): Repository_Mutation {
				$this->checkpoint( 'group_locked' );
				return $operation();
			}
		);
	}

	private function attempt_insert(
		Transaction $transaction,
		string $group_id,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language,
		bool $must_be_new_group,
		bool $require_exact_group,
		bool $publish_invalidation
	): ?Repository_Mutation {
		return $this->with_group_lock(
			$group_id,
			function () use (
				$transaction,
				$group_id,
				$object_id,
				$resource_id,
				$taxonomy,
				$language,
				$must_be_new_group,
				$require_exact_group,
				$publish_invalidation
			): ?Repository_Mutation {
				$affected = array();

				return $transaction->run(
					function () use (
						$group_id,
						$object_id,
						$resource_id,
						$taxonomy,
						$language,
						$must_be_new_group,
						$require_exact_group,
						&$affected
					): ?Repository_Mutation {
						$this->lock_identity( $object_id, $resource_id, $taxonomy );
						$existing = $this->find_by_object( $object_id );
						if ( null !== $existing ) {
							if (
								$language === $existing['language']
								&& ( ! $require_exact_group || $group_id === $existing['group_id'] )
							) {
								$affected[] = $this->affected_identity( $resource_id, $taxonomy );
								$this->write_object_language( $resource_id, $language );

								return new Repository_Mutation( $this->membership_from_row( $existing ) );
							}
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
							throw new Repository_Conflict( 'The ' . $this->kind() . ' already belongs to a translation group.' );
						}
						if ( $must_be_new_group && $this->group_exists( $group_id ) ) {
							return null;
						}
						$this->assert_group_compatible( $group_id, $taxonomy );
						$affected[] = $this->affected_identity( $resource_id, $taxonomy );
						$this->insert_row( $group_id, $object_id, $resource_id, $taxonomy, $language );
						$this->checkpoint( 'membership_inserted' );
						$this->write_object_language( $resource_id, $language );
						$current = $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language );

						return new Repository_Mutation( $current, $current );
					},
					$publish_invalidation
						? function () use ( &$affected ): void {
							$this->invalidate_affected( $affected );
						}
						: null
				);
			}
		);
	}

	private function preflight_replace(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $group_id,
		string $language,
		bool $replace_occupied,
		?int $source_object_id
	): void {
		$transaction->run(
			function () use ( $object_id, $resource_id, $taxonomy, $group_id, $language, $replace_occupied, $source_object_id ): void {
				if ( null !== $source_object_id ) {
					try {
						$this->lock_object_or_fail( $source_object_id );
					} catch ( DomainException ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
						throw new Repository_Conflict( 'The selected source ' . $this->kind() . ' no longer exists.' );
					}
					$source = $this->lock_expected_group(
						$source_object_id,
						$group_id,
						'The selected source ' . $this->kind() . ' membership could not be locked.',
						'The selected source ' . $this->kind() . ' is no longer in that translation group.'
					);
					if ( null === $source ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
						throw new Repository_Conflict( 'The selected source ' . $this->kind() . ' is no longer in that translation group.' );
					}
					$this->assert_source_compatible( $source, $taxonomy );
				}
				$this->lock_identity( $object_id, $resource_id, $taxonomy );
				$destination = $this->lock_destination( $group_id, $language, $object_id );
				if ( null !== $destination && ! $replace_occupied ) {
					throw Repository_Conflict::occupied_language();
				}
			}
		);
	}

	private function commit_replace(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $group_id,
		string $language,
		bool $replace_occupied,
		?string $expected_source_group_id,
		bool $source_prepared
	): Repository_Mutation {
		$affected = array();

		return $transaction->run(
			function () use (
				$object_id,
				$resource_id,
				$taxonomy,
				$group_id,
				$language,
				$replace_occupied,
				$expected_source_group_id,
				$source_prepared,
				&$affected
			): Repository_Mutation {
				$this->lock_identity( $object_id, $resource_id, $taxonomy );
				$this->assert_group_compatible( $group_id, $taxonomy );
				$replacement = $this->prepare_replacement(
					$object_id,
					$expected_source_group_id,
					$source_prepared,
					$group_id,
					$language,
					$replace_occupied,
					'The source ' . $this->kind() . ' translation group changed concurrently; retry.',
					$this->is_term()
						? 'The durable term source membership is missing; retry source preparation.'
						: 'The durable source membership is missing; retry source preparation.',
					'The destination ' . $this->kind() . ' membership changed concurrently; retry.'
				);
				$existing    = $replacement['existing'];
				$destination = $replacement['destination'];
				$unlinked    = array();
				if ( null !== $destination ) {
					$affected[] = $this->affected_identity_from_row( $destination );
					$unlinked[] = $this->membership_from_row( $destination );
				}
				if (
					! $source_prepared
					&& ( $group_id !== $existing['group_id'] || $language !== $existing['language'] )
				) {
					$unlinked[] = $this->membership_from_row( $existing );
				}
				if ( $replacement['moved'] ) {
					$this->move_membership( $object_id, $group_id, $language );
				}
				$affected[] = $this->affected_identity( $resource_id, $taxonomy );
				$this->write_object_language( $resource_id, $language );
				$this->checkpoint( 'before_replace_verify' );
				$this->verify_final_state( $object_id, $resource_id, $taxonomy, $group_id, $language );
				if ( ! $replacement['moved'] ) {
					return Repository_Mutation::none();
				}
				$current = $this->membership_record( $group_id, $object_id, $resource_id, $taxonomy, $language );

				return new Repository_Mutation( $current, $current, $unlinked );
			},
			function () use ( &$affected ): void {
				$this->invalidate_affected( $affected );
			}
		);
	}

	private function remove_locked(
		Transaction $transaction,
		int $object_id,
		?string $expected_group_id
	): Repository_Mutation {
		$affected = array();

		return $transaction->run(
			function () use ( $object_id, $expected_group_id, &$affected ): Repository_Mutation {
				$this->lock_object_if_present( $object_id );
				if ( $this->is_term() ) {
					$this->checkpoint( 'before_remove_membership_lock' );
				}
				$existing = $this->find_by_object_for_update(
					$object_id,
					'The ' . $this->kind() . ' membership could not be locked.'
				);
				if ( null === $existing ) {
					return Repository_Mutation::none();
				}
				if ( null !== $expected_group_id && $expected_group_id !== $existing['group_id'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error text is never rendered.
					throw new Repository_Conflict( 'The ' . $this->kind() . ' translation group changed concurrently; retry.' );
				}
				$affected[] = $this->affected_identity_from_row( $existing );
				if ( 0 < $this->delete_membership( $object_id ) ) {
					return new Repository_Mutation(
						null,
						null,
						array( $this->membership_from_row( $existing ) )
					);
				}

				return Repository_Mutation::none();
			},
			function () use ( &$affected ): void {
				$this->invalidate_affected( $affected );
			}
		);
	}

	/**
	 * @param Closure(array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}): void|null $before_commit
	 */
	private function change_language_locked(
		Transaction $transaction,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language,
		?string $expected_group_id,
		?Closure $before_commit
	): Repository_Mutation {
		$affected = array();

		return $transaction->run(
			function () use ( $object_id, $resource_id, $taxonomy, $language, $expected_group_id, $before_commit, &$affected ): Repository_Mutation {
				$this->lock_identity( $object_id, $resource_id, $taxonomy );
				$this->lock_expected_group(
					$object_id,
					$expected_group_id,
					'The ' . $this->kind() . ' membership could not be locked.',
					'The ' . $this->kind() . ' translation group changed concurrently; retry.'
				);
				$old_language = $this->read_object_language( $resource_id );
				$affected[]   = $this->affected_identity( $resource_id, $taxonomy );
				$transition   = array(
					'object_id'    => $object_id,
					'old_language' => $old_language,
					'new_language' => $language,
					'public_id'    => $this->is_term() ? $resource_id : 0,
					'taxonomy'     => $this->is_term() ? (string) $taxonomy : '',
				);
				if ( null !== $before_commit ) {
					$before_commit( $transition );
				}
				$this->change_membership_language( $object_id, $language );
				$this->write_object_language( $resource_id, $language );

				return $old_language === $language
					? Repository_Mutation::none()
					: new Repository_Mutation( null, null, array(), $transition );
			},
			function () use ( &$affected ): void {
				$this->invalidate_affected( $affected );
			}
		);
	}

	private function is_term(): bool {
		return 'term_taxonomy_id' === $this->object_column;
	}

	private function kind(): string {
		return $this->is_term() ? 'term' : 'post';
	}

	private function validate_identity( int $object_id, int $resource_id, ?string $taxonomy ): void {
		if ( $this->is_term() ) {
			if ( null === $taxonomy || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $taxonomy ) ) {
				throw new DomainException( 'Invalid taxonomy identifier.' );
			}
			return;
		}

		if ( $object_id !== $resource_id || null !== $taxonomy ) {
			throw new DomainException( 'Post membership identities must contain only one post ID.' );
		}
	}

	/** @return array<string, scalar> */
	private function lock_identity( int $object_id, int $resource_id, ?string $taxonomy ): array {
		$this->validate_identity( $object_id, $resource_id, $taxonomy );
		$row = $this->lock_object_or_fail( $object_id );
		if ( $this->is_term() && ( $resource_id !== (int) $row['term_id'] || $taxonomy !== $row['taxonomy'] ) ) {
			throw new DomainException( 'The term does not belong to the requested taxonomy row.' );
		}

		return $row;
	}

	private function assert_group_compatible( string $group_id, ?string $taxonomy ): void {
		if ( ! $this->is_term() ) {
			return;
		}

		$query = $this->wpdb->prepare(
			'SELECT taxonomy FROM %i WHERE group_id = %s LIMIT 1 FOR UPDATE',
			$this->table,
			$group_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$existing_taxonomy = $this->wpdb->get_var( $query );
		if ( null !== $existing_taxonomy && $taxonomy !== $existing_taxonomy ) {
			throw new Repository_Conflict( 'Term translation groups cannot cross taxonomies.' );
		}
	}

	/** @param array<string, scalar> $source */
	private function assert_source_compatible( array $source, ?string $taxonomy ): void {
		if ( $this->is_term() && $taxonomy !== $source['taxonomy'] ) {
			throw new Repository_Conflict( 'The selected source term is no longer in that translation group.' );
		}
	}

	private function insert_row( string $group_id, int $object_id, int $resource_id, ?string $taxonomy, string $language ): void {
		if ( $this->is_term() ) {
			$this->query_or_conflict(
				$this->wpdb->prepare(
					'INSERT INTO %i (group_id, term_taxonomy_id, term_id, taxonomy, language, created_at)
					VALUES (%s, %d, %d, %s, %s, %s)',
					$this->table,
					$group_id,
					$object_id,
					$resource_id,
					(string) $taxonomy,
					$language,
					current_time( 'mysql', true )
				)
			);
			return;
		}

		$this->query_or_conflict(
			$this->wpdb->prepare(
				'INSERT INTO %i (group_id, post_id, language, created_at) VALUES (%s, %d, %s, %s)',
				$this->table,
				$group_id,
				$object_id,
				$language,
				current_time( 'mysql', true )
			)
		);
	}

	private function write_object_language( int $resource_id, string $language ): void {
		if ( $this->is_term() ) {
			$this->query_or_conflict(
				$this->wpdb->prepare(
					'UPDATE %i SET language = %s WHERE term_id = %d',
					$this->wpdb->terms,
					$language,
					$resource_id
				)
			);
			return;
		}

		$this->query_or_conflict(
			$this->wpdb->prepare(
				'UPDATE %i SET language = %s WHERE ID = %d',
				$this->wpdb->posts,
				$language,
				$resource_id
			)
		);
	}

	private function read_object_language( int $resource_id ): ?string {
		if ( $this->is_term() ) {
			$query = $this->wpdb->prepare(
				'SELECT language FROM %i WHERE term_id = %d',
				$this->wpdb->terms,
				$resource_id
			);
		} else {
			$query = $this->wpdb->prepare(
				'SELECT language FROM %i WHERE ID = %d',
				$this->wpdb->posts,
				$resource_id
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$language = $this->wpdb->get_var( $query );

		return is_string( $language ) ? $language : null;
	}

	private function verify_final_state(
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $group_id,
		string $language
	): void {
		$row = $this->find_final_membership( $object_id, $group_id, $language );
		if ( $this->is_term() ) {
			if (
				null === $row
				|| $resource_id !== (int) $row['term_id']
				|| $taxonomy !== $row['taxonomy']
				|| $language !== $this->read_object_language( $resource_id )
			) {
				throw new Repository_Conflict( 'Term replacement did not reach its final state; retry the operation.' );
			}
			return;
		}

		if ( null === $row || $language !== $this->read_object_language( $resource_id ) ) {
			throw new Repository_Conflict( 'Post replacement did not reach its final state; retry the operation.' );
		}
	}

	/**
	 * @param array<string, scalar> $row
	 * @return array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string}
	 */
	private function membership_from_row( array $row ): array {
		if ( $this->is_term() ) {
			return array(
				'group_id'  => (string) $row['group_id'],
				'object_id' => (int) $row['term_taxonomy_id'],
				'language'  => (string) $row['language'],
				'public_id' => (int) $row['term_id'],
				'taxonomy'  => (string) $row['taxonomy'],
			);
		}

		return array(
			'group_id'  => (string) $row['group_id'],
			'object_id' => (int) $row['post_id'],
			'language'  => (string) $row['language'],
			'public_id' => 0,
			'taxonomy'  => '',
		);
	}

	/**
	 * @return array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string}
	 */
	private function membership_record(
		string $group_id,
		int $object_id,
		int $resource_id,
		?string $taxonomy,
		string $language
	): array {
		return array(
			'group_id'  => $group_id,
			'object_id' => $object_id,
			'language'  => $language,
			'public_id' => $this->is_term() ? $resource_id : 0,
			'taxonomy'  => $this->is_term() ? (string) $taxonomy : '',
		);
	}

	/** @return int|array{0: int, 1: string} */
	private function affected_identity( int $resource_id, ?string $taxonomy ): int|array {
		return $this->is_term() ? array( $resource_id, (string) $taxonomy ) : $resource_id;
	}

	/**
	 * @param array<string, scalar> $row
	 * @return int|array{0: int, 1: string}
	 */
	private function affected_identity_from_row( array $row ): int|array {
		return $this->is_term()
		? array( (int) $row['term_id'], (string) $row['taxonomy'] )
		: (int) $row['post_id'];
	}

	/** @param array<int, int|array{0: int, 1: string}> $affected */
	private function invalidate_affected( array $affected ): void {
		if ( $this->is_term() ) {
			$this->invalidate(
				$affected,
				'terms',
				static function ( array $term ): void {
					clean_term_cache( $term[0], $term[1] );
				}
			);
			return;
		}

		$this->invalidate(
			$affected,
			'posts',
			static function ( int $post_id ): void {
				clean_post_cache( $post_id );
			}
		);
	}

	private function assert_identifier( string $identifier ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]*$/D', $identifier ) ) {
			throw new DomainException( 'Membership column identifiers must contain lowercase ASCII letters, numbers, and underscores.' );
		}
	}

	private function generate_candidate(): string {
		if ( null === $this->uuid_generator ) {
			$group_id = $this->generate_uuid_v4();
		} else {
			$group_id = (string) ( $this->uuid_generator )();
		}
		$this->assert_group_id( $group_id );

		return $group_id;
	}

	private function generate_uuid_v4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );

		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
	}
}
