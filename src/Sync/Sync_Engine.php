<?php
/**
 * Synchronization engine for copying, linking, persisting, and publishing field changes.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use DomainException;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

/**
 * Coordinates one-time field copies, locked linked-field propagation, atomic target writes,
 * bounded compare-and-swap operation persistence, and after-commit event publication.
 */
final class Sync_Engine {

	public const OPTION = 'pwmlang_sync_operations';

	public const STATUS_PARTICIPATION_META = '_pwmlang_status_linked';

	private const MAX_OPERATIONS = 25;

	private const WRITE_ATTEMPTS = 5;

	private const GROUP_LOCK_ATTEMPTS = 3;

	/**
	 * Active re-entrancy guards keyed by `{kind}:{object_id}`.
	 *
	 * @var array<string, true>
	 */
	private static array $active_guards = array();

	private static int $savepoint_sequence = 0;

	/**
	 * Latest operation states queued by the active caller transaction.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $transaction_operations_pending = array();

	/**
	 * Whether the active entry point inherited a caller-owned transaction.
	 */
	private bool $caller_owns_transaction = false;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	private Term_Assignment_Lock $assignment_lock;

	public function __construct(
		private Sync_Plan $plan,
		private Post_Translation_Repository $posts,
		private Term_Translation_Repository $terms,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Group_Lock $group_lock,
		private wpdb $wpdb,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null,
		?Term_Assignment_Lock $assignment_lock = null
	) {
		$tables                = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			$wpdb->termmeta,
		);
		$base_transaction      = $transaction ?? new Transaction( $wpdb, $tables, publications: $publications );
		$this->publications    = $publications ?? new After_Commit_Publications( $wpdb, $base_transaction );
		$this->transaction     = $base_transaction->with_tables( $tables, null, $this->publications );
		$this->assignment_lock = $assignment_lock ?? new Term_Assignment_Lock( $wpdb );
	}

	/**
	 * Check whether a synchronization write is already active for an object.
	 */
	public static function is_guarded( string $object_kind, int $object_id ): bool {
		return isset( self::$active_guards[ $object_kind . ':' . $object_id ] );
	}

	/**
	 * Execute a write while suppressing re-entrant synchronization hooks for the object.
	 *
	 * @template T
	 * @param callable(): T $operation Guarded work.
	 * @return T|null
	 */
	public static function run_guarded( string $object_kind, int $object_id, callable $operation ): mixed {
		$key = $object_kind . ':' . $object_id;
		if ( isset( self::$active_guards[ $key ] ) ) {
			return null;
		}

		self::$active_guards[ $key ] = true;
		try {
			return $operation();
		} finally {
			unset( self::$active_guards[ $key ] );
		}
	}

	/**
	 * Copy configured fields once into a new post translation.
	 */
	public function copy_post( int $source_id, int $target_id ): void {
		$post = $this->source_post( $source_id );
		if ( null !== $post ) {
			$this->copy_fields( 'post', $post->post_type, $source_id, $target_id );
		}
	}

	/**
	 * Copy a newly created translation without copying publication status.
	 */
	public function copy_post_translation( int $source_id, int $target_id ): void {
		$post = $this->source_post( $source_id );
		if ( null !== $post ) {
			$this->copy_fields( 'post', $post->post_type, $source_id, $target_id, array( 'status' ) );
		}
	}

	/**
	 * Copy configured fields once into a new term translation.
	 */
	public function copy_term( int $source_term_taxonomy_id, int $target_term_taxonomy_id, string $taxonomy ): void {
		$this->copy_fields( 'term', $taxonomy, $source_term_taxonomy_id, $target_term_taxonomy_id );
	}

	/**
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	public function initialize_post_group( int $member_id, ?array $field_keys = null ): ?array {
		return $this->do_initialize_post_group( $member_id, $field_keys, false );
	}

	/**
	 * Explicit background/system boundary for post-group initialization.
	 *
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	public function initialize_post_group_as_system( int $member_id, ?array $field_keys = null ): ?array {
		return $this->do_initialize_post_group( $member_id, $field_keys, true );
	}

	/**
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	public function initialize_term_group( int $member_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->do_initialize_term_group( $member_id, $taxonomy, $field_keys, false );
	}

	/**
	 * Explicit background/system boundary for term-group initialization.
	 *
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	public function initialize_term_group_as_system( int $member_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->do_initialize_term_group( $member_id, $taxonomy, $field_keys, true );
	}

	/**
	 * Propagate linked fields after a real post save.
	 */
	public function post_saved( int $post_id, WP_Post $post, bool $update ): void {
		unset( $update );
		if (
			self::is_guarded( 'post', $post_id )
			|| wp_is_post_revision( $post_id )
			|| wp_is_post_autosave( $post_id )
			|| 'trash' === $post->post_status
		) {
			return;
		}

		$this->do_synchronize_post( $post_id, null, false );
	}

	/**
	 * Propagate one registered linked taxonomy assignment after a core relationship write.
	 */
	public function post_taxonomy_assignment_changed( int $post_id, string $field_key ): void {
		if ( self::is_guarded( 'post', $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$this->do_synchronize_post( $post_id, array( $field_key ), false );
	}

	/**
	 * Propagate linked fields after a real term update.
	 */
	public function term_saved( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		unset( $term_id );
		if ( ! self::is_guarded( 'term', $term_taxonomy_id ) ) {
			$this->do_synchronize_term( $term_taxonomy_id, $taxonomy, null, false );
		}
	}

	/**
	 * @param array<int, string>|null $field_keys Restricted field keys.
	 * @return array<string, mixed>|null
	 */
	public function synchronize_post( int $source_id, ?array $field_keys = null ): ?array {
		return $this->do_synchronize_post( $source_id, $field_keys, false );
	}

	/**
	 * Explicit background/system boundary for post synchronization.
	 *
	 * @param array<int, string>|null $field_keys Restricted field keys.
	 * @return array<string, mixed>|null
	 */
	public function synchronize_post_as_system( int $source_id, ?array $field_keys = null ): ?array {
		return $this->do_synchronize_post( $source_id, $field_keys, true );
	}

	/**
	 * @param array<int, string>|null $field_keys Restricted field keys.
	 * @return array<string, mixed>|null
	 */
	public function synchronize_term(
		int $source_term_taxonomy_id,
		string $taxonomy,
		?array $field_keys = null
	): ?array {
		return $this->do_synchronize_term( $source_term_taxonomy_id, $taxonomy, $field_keys, false );
	}

	/**
	 * Explicit background/system boundary for term synchronization.
	 *
	 * @param array<int, string>|null $field_keys Restricted field keys.
	 * @return array<string, mixed>|null
	 */
	public function synchronize_term_as_system(
		int $source_term_taxonomy_id,
		string $taxonomy,
		?array $field_keys = null
	): ?array {
		return $this->do_synchronize_term( $source_term_taxonomy_id, $taxonomy, $field_keys, true );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function retry( string $operation_id ): ?array {
		return $this->do_retry( $operation_id, false );
	}

	/**
	 * Explicit background/system boundary for retrying an incomplete operation.
	 *
	 * @return array<string, mixed>|null
	 */
	public function retry_as_system( string $operation_id ): ?array {
		return $this->do_retry( $operation_id, true );
	}

	/**
	 * Return bounded public-safe operation state.
	 *
	 * @return array<string, mixed>|null
	 */
	public function operation( string $operation_id ): ?array {
		$operation = $this->find_operation( $operation_id );

		return null === $operation ? null : $operation->to_public_array();
	}

	/**
	 * Execute target field writes atomically with reservation locks, transactions/savepoints, or compensation.
	 *
	 * @template T
	 * @param array<string, Field_Definition> $definitions    Selected target fields.
	 * @param array<string, mixed>            $planned_values Mapped values keyed by field.
	 * @param callable(): T                   $mutation       Target writes.
	 * @return T
	 */
	public function run_target_mutation( int $target_id, array $definitions, array $planned_values, callable $mutation ): mixed {
		$snapshots   = array();
		$locked_keys = array();
		$scope_token = '';
		try {
			$reservations = $this->acquire_taxonomy_reservations( $target_id, $definitions, $planned_values, $locked_keys );
			if ( array() !== $locked_keys ) {
				$scope_token = $this->assignment_lock->begin_closed_scope( $locked_keys );
			}
			foreach ( $reservations as $field_key => $reservation ) {
				$snapshots[ $field_key ] = $reservation['snapshot'];
				$definitions[ $field_key ]->activate_snapshot_reservation( $target_id, $locked_keys );
			}
			foreach ( $definitions as $field_key => $definition ) {
				if ( array_key_exists( $field_key, $snapshots ) ) {
					continue;
				}
				$snapshots[ $field_key ] = $definition->snapshot_for_restore(
					$target_id,
					$planned_values[ $field_key ] ?? null
				);
			}

			$supported = $this->transaction->supports_transactions();
			$inherited = $supported && $this->transaction->is_active();
			$owned     = $supported && ! $inherited;
			$savepoint = '';
			if ( $inherited ) {
				$savepoint = $this->next_savepoint();
				if ( ! $this->transaction->create_savepoint( $savepoint ) ) {
					throw new RuntimeException( 'The synchronization target savepoint could not be created.' );
				}
			} elseif ( $owned && ! $this->transaction->start() ) {
				throw new RuntimeException( 'The synchronization target transaction could not be started.' );
			}

			try {
				$result = $mutation();
				if ( $inherited && ! $this->transaction->release_savepoint( $savepoint ) ) {
					throw new RuntimeException( 'The synchronization target savepoint could not be released.' );
				}
				if ( $owned && ! $this->transaction->commit() ) {
					throw new RuntimeException( 'The synchronization target transaction could not be committed.' );
				}

				return $result;
			} catch ( Throwable $error ) {
				$rolled_back = $inherited
				? $this->rollback_savepoint( $savepoint )
				: ( $owned && $this->transaction->rollback() );
				if ( $rolled_back ) {
					foreach ( $definitions as $field_key => $definition ) {
						$definition->invalidate_snapshot_cache( $target_id, $snapshots[ $field_key ] );
					}
				} else {
					try {
						$this->restore_target_snapshots( $target_id, $definitions, $snapshots );
					} catch ( Throwable $restore_error ) {
						throw new RuntimeException(
							'The synchronization target failed and its previous state could not be restored.',
							0,
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve recovery failure.
							$restore_error
						);
					}
				}

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Re-throwing the original internal failure.
				throw $error;
			}
		} finally {
			try {
				foreach ( array_reverse( $definitions, true ) as $field_key => $definition ) {
					if ( array_key_exists( $field_key, $snapshots ) ) {
						$definition->release_snapshot( $target_id, $snapshots[ $field_key ] );
					}
				}
			} finally {
				if ( '' !== $scope_token ) {
					$this->assignment_lock->end_closed_scope( $scope_token );
				}
				$this->assignment_lock->release( $locked_keys );
			}
		}
	}

	/**
	 * Read durable operation states plus pending read-your-writes state for the active transaction.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all_operation_states(): array {
		return array_replace(
			$this->read_state_snapshot()['operations'],
			$this->transaction_operations_pending
		);
	}

	/**
	 * Persist one operation state or defer it until an inherited transaction commits.
	 *
	 * @param array<string, mixed> $operation Operation state.
	 */
	public function store_operation_state( array $operation ): void {
		if ( $this->persist_operation_state( $operation ) ) {
			return;
		}
		if ( $this->caller_owns_transaction ) {
			$this->defer_operation_state( $operation );
			return;
		}

		throw new RuntimeException( 'The synchronization state changed concurrently too many times.' );
	}

	/**
	 * Preserve transaction ownership across a synchronization boundary.
	 *
	 * @template T
	 * @param callable(): T $operation Operation.
	 * @return T
	 */
	public function with_transaction_context( callable $operation ): mixed {
		$previous                      = $this->caller_owns_transaction;
		$this->caller_owns_transaction = $previous || $this->transaction->is_active();

		try {
			return $operation();
		} finally {
			$this->caller_owns_transaction = $previous;
		}
	}

	/**
	 * @param array<int, string> $excluded_keys Fields forbidden at this copy boundary.
	 */
	private function copy_fields(
		string $kind,
		string $type,
		int $source_id,
		int $target_id,
		array $excluded_keys = array()
	): void {
		$target_language = $this->target_language( $kind, $target_id );
		if ( '' === $target_language ) {
			return;
		}

		foreach ( $this->plan->copy_fields( $kind, $type ) as $definition ) {
			if ( in_array( $definition->key(), $excluded_keys, true ) ) {
				continue;
			}
			$value = $definition->read( $source_id );
			$value = $definition->map_for_target( $value, $source_id, $target_id, $target_language );
			if ( ! $definition->stored_value_matches( $target_id, $value ) ) {
				self::run_guarded(
					$kind,
					$target_id,
					static function () use ( $definition, $target_id, $value ): void {
						$definition->write( $target_id, $value );
					}
				);
			}
		}
	}

	private function target_language( string $kind, int $target_id ): string {
		$row = 'post' === $kind
		? $this->posts->find_by_object( $target_id )
		: $this->terms->find_by_object( $target_id );

		return is_array( $row ) ? $this->availability->canonical_code( (string) $row['language'] ) : '';
	}

	/**
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	private function do_initialize_post_group( int $member_id, ?array $field_keys, bool $as_system ): ?array {
		$membership = $this->membership( 'post', $member_id );
		if ( null === $membership ) {
			return null;
		}
		$rows   = $this->order_members( $this->group_members( 'post', (string) $membership['group_id'] ), 'post_id' );
		$source = $this->base_member( $rows );
		if ( null === $source ) {
			return null;
		}
		$post = get_post( (int) $source['post_id'] );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		return $this->redact_operation(
			$this->synchronize(
				'post',
				$post->post_type,
				(int) $source['post_id'],
				$field_keys,
				true,
				$as_system
			)
		);
	}

	/**
	 * @param array<int, string>|null $field_keys Explicit newly enabled keys.
	 * @return array<string, mixed>|null
	 */
	private function do_initialize_term_group( int $member_id, string $taxonomy, ?array $field_keys, bool $as_system ): ?array {
		$membership = $this->membership( 'term', $member_id );
		if ( null === $membership || (string) ( $membership['taxonomy'] ?? '' ) !== $taxonomy ) {
			return null;
		}
		$rows   = $this->order_members( $this->group_members( 'term', (string) $membership['group_id'] ), 'term_taxonomy_id' );
		$source = $this->base_member( $rows );
		if ( null === $source ) {
			return null;
		}

		return $this->redact_operation(
			$this->synchronize(
				'term',
				$taxonomy,
				(int) $source['term_taxonomy_id'],
				$field_keys,
				true,
				$as_system
			)
		);
	}

	/**
	 * @param array<int, string>|null $field_keys Optional restricted field keys.
	 * @return array<string, mixed>|null
	 */
	private function do_synchronize_post( int $source_id, ?array $field_keys, bool $as_system ): ?array {
		$post = get_post( $source_id );
		if (
			! $post instanceof WP_Post
			|| 'trash' === $post->post_status
			|| wp_is_post_revision( $source_id )
			|| wp_is_post_autosave( $source_id )
		) {
			return null;
		}

		return $this->redact_operation(
			$this->synchronize( 'post', $post->post_type, $source_id, $field_keys, false, $as_system )
		);
	}

	/**
	 * @param array<int, string>|null $field_keys Optional restricted field keys.
	 * @return array<string, mixed>|null
	 */
	private function do_synchronize_term(
		int $source_term_taxonomy_id,
		string $taxonomy,
		?array $field_keys,
		bool $as_system
	): ?array {
		return $this->redact_operation(
			$this->synchronize( 'term', $taxonomy, $source_term_taxonomy_id, $field_keys, false, $as_system )
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function do_retry( string $operation_id, bool $as_system ): ?array {
		return $this->with_transaction_context(
			function () use ( $operation_id, $as_system ): ?array {
				$operation = $this->find_operation( $operation_id );
				if ( null === $operation ) {
					return null;
				}
				if ( true === $operation->to_array()['complete'] ) {
					return $operation->to_public_array();
				}

				$state = $operation->to_array();
				$done  = $this->group_lock->run(
					(string) $state['group_id'],
					function () use ( $operation, $as_system ): Sync_Operation {
						$state     = $operation->to_array();
						$members   = $this->group_members( (string) $state['kind'], (string) $state['group_id'], true );
						$persisted = $this->find_operation( $operation->id() );
						$operation = $persisted ?? $operation;
						if ( true === $operation->to_array()['complete'] ) {
							return $operation;
						}

						return $this->execute_locked( $operation, $members, $as_system );
					}
				);

				return $done->to_public_array();
			}
		);
	}

	/**
	 * @param array<int, string>|null $field_keys Restricted keys.
	 * @return array<string, mixed>|null
	 */
	private function synchronize(
		string $kind,
		string $type,
		int $source_id,
		?array $field_keys,
		bool $initialization,
		bool $as_system
	): ?array {
		return $this->with_transaction_context(
			fn(): ?array => $this->synchronize_in_context(
				$kind,
				$type,
				$source_id,
				$field_keys,
				$initialization,
				$as_system
			)
		);
	}

	/**
	 * @param array<int, string>|null $field_keys Restricted keys.
	 * @return array<string, mixed>|null
	 */
	private function synchronize_in_context(
		string $kind,
		string $type,
		int $source_id,
		?array $field_keys,
		bool $initialization,
		bool $as_system
	): ?array {
		if ( self::is_guarded( $kind, $source_id ) ) {
			return null;
		}

		for ( $attempt = 0; $attempt < self::GROUP_LOCK_ATTEMPTS; ++$attempt ) {
			$membership = $this->membership( $kind, $source_id );
			if ( null === $membership ) {
				return null;
			}
			$group_id      = (string) $membership['group_id'];
			$group_changed = false;
			$result        = $this->group_lock->run(
				$group_id,
				function () use (
					$kind,
					$type,
					$source_id,
					$field_keys,
					$initialization,
					$as_system,
					$group_id,
					&$group_changed
				): ?array {
					$locked_membership = $this->membership( $kind, $source_id, true );
					if ( null === $locked_membership ) {
						return null;
					}
					if ( $group_id !== (string) $locked_membership['group_id'] ) {
						if ( $this->caller_owns_transaction ) {
							throw new Repository_Conflict( 'The translation group changed inside an active transaction; retry.' );
						}
						$group_changed = true;
						return null;
					}

					return $this->synchronize_locked(
						$kind,
						$type,
						$source_id,
						$field_keys,
						$initialization,
						$locked_membership,
						$as_system
					);
				}
			);
			if ( ! $group_changed ) {
				return $result;
			}
		}

		throw new Repository_Conflict( 'The translation group kept changing during synchronization; retry.' );
	}

	/**
	 * Synchronize from membership verified under the canonical group lock.
	 *
	 * Lock order is group, deterministic operation, then aggregate state.
	 *
	 * @param array<int, string>|null $field_keys Restricted keys.
	 * @param array<string, scalar>   $membership Locked membership.
	 * @return array<string, mixed>|null
	 */
	private function synchronize_locked(
		string $kind,
		string $type,
		int $source_id,
		?array $field_keys,
		bool $initialization,
		array $membership,
		bool $as_system
	): ?array {
		$rows = $this->group_members( $kind, (string) $membership['group_id'], true );
		if ( 2 > count( $rows ) ) {
			return null;
		}
		$definitions = $this->plan->linked_fields( $kind, $type );
		if ( null !== $field_keys ) {
			$definitions = array_intersect_key( $definitions, array_fill_keys( $field_keys, true ) );
		}
		if ( array() === $definitions ) {
			return null;
		}

		$id_key = 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
		$rows   = $this->order_members( $rows, $id_key );
		if ( $initialization ) {
			$base = $this->base_member( $rows );
			if ( null === $base ) {
				return null;
			}
			$source_id = (int) $base[ $id_key ];
		}
		if ( ! $as_system && ! $this->can_edit_targets( $kind, $type, $source_id, $rows, $id_key ) ) {
			return null;
		}

		$source_values = array();
		foreach ( $definitions as $key => $definition ) {
			if ( 'status' === $key && ! $this->status_source_participates( $source_id, $rows, $id_key ) ) {
				continue;
			}
			$value = $definition->read( $source_id );
			if ( 'status' === $key && 'trash' === $value ) {
				continue;
			}
			$source_values[ $key ] = $value;
		}
		if ( array() === $source_values ) {
			return null;
		}

		$targets = array();
		foreach ( $rows as $row ) {
			$target_id = (int) $row[ $id_key ];
			if ( $target_id !== $source_id ) {
				$targets[ $this->availability->canonical_code( (string) $row['language'] ) ] = $target_id;
			}
		}
		ksort( $targets, SORT_STRING );

		$candidate = Sync_Operation::for_sync(
			$kind,
			$type,
			(string) $membership['group_id'],
			$source_id,
			$source_values,
			$targets
		);

		return $this->execute_candidate( $candidate, $definitions, $rows, $as_system )->to_array();
	}

	/**
	 * Select authoritative state and execute a candidate under an existing group lock.
	 *
	 * @param array<string, Field_Definition>   $definitions Current definitions.
	 * @param array<int, array<string, scalar>> $members     Locked group members.
	 */
	private function execute_candidate(
		Sync_Operation $candidate,
		array $definitions,
		array $members,
		bool $as_system
	): Sync_Operation {
		$persisted = $this->find_operation( $candidate->id() );
		if ( null !== $persisted ) {
			$state = $persisted->to_array();
			if ( true === $state['complete'] && $this->completed_is_current( $persisted, $definitions, $members ) ) {
				return $persisted;
			}
			if ( true !== $state['complete'] ) {
				return $this->execute_locked( $persisted, $members, $as_system );
			}

			$candidate_state               = $candidate->to_array();
			$candidate_state['created_at'] = $persisted->created_at();
			$candidate                     = Sync_Operation::from_array( $candidate_state );
		}

		$this->store_operation_state( $candidate->to_array() );

		return $this->execute_locked( $candidate, $members, $as_system );
	}

	/**
	 * Execute while holding the canonical translation-group lock.
	 *
	 * @param array<int, array<string, scalar>> $members Locked group members.
	 */
	private function execute_locked( Sync_Operation $operation, array $members, bool $as_system ): Sync_Operation {
		$state        = $operation->to_array();
		$kind         = (string) $state['kind'];
		$type         = (string) $state['type'];
		$source_id    = (int) $state['source_id'];
		$definitions  = array_intersect_key(
			$this->plan->linked_fields( $kind, $type ),
			array_fill_keys( array_map( 'strval', (array) $state['field_keys'] ), true )
		);
		$successful   = array();
		$all_complete = true;

		if ( ! $as_system && ! $this->can_edit_operation( $state ) ) {
			return $operation;
		}
		if ( $this->source_is_superseded( $state, $definitions ) ) {
			$operation = $operation->supersede();
			$this->store_operation_state( $operation->to_array() );

			return $operation;
		}

		if ( ! $this->membership_matches( $kind, $source_id, (string) $state['group_id'], null, $members ) ) {
			foreach ( $state['targets'] as $target_key => $target ) {
				if ( 'complete' !== ( $target['status'] ?? '' ) ) {
					$state['targets'][ $target_key ]['status'] = 'omitted';
					$state['targets'][ $target_key ]['error']  = '';
					$this->omit_target_fields( $state['targets'][ $target_key ] );
				}
			}
			$operation = $operation->transition_to( $state )->with_completion( true );
			$this->store_operation_state( $operation->to_array() );

			return $operation;
		}

		$target_ids = array_map( 'intval', array_keys( (array) $state['targets'] ) );
		sort( $target_ids, SORT_NUMERIC );
		foreach ( $target_ids as $target_id ) {
			$key    = (string) $target_id;
			$target = $state['targets'][ $key ];
			if ( 'complete' === ( $target['status'] ?? '' ) ) {
				$successful[] = $target_id;
				continue;
			}
			if (
				! $this->membership_matches(
					$kind,
					$target_id,
					(string) $state['group_id'],
					(string) ( $target['language'] ?? '' ),
					$members
				)
			) {
				$state['targets'][ $key ]['status'] = 'omitted';
				$state['targets'][ $key ]['error']  = '';
				$this->omit_target_fields( $state['targets'][ $key ] );
				continue;
			}
			if ( 'post' === $kind && 'trash' === get_post_status( $target_id ) ) {
				$state['targets'][ $key ]['status'] = 'omitted';
				$state['targets'][ $key ]['error']  = '';
				$this->omit_target_fields( $state['targets'][ $key ] );
				continue;
			}

			$failed       = false;
			$pending      = false;
			$target_error = '';
			$attempted    = array();
			try {
				self::run_guarded(
					$kind,
					$target_id,
					function () use (
						$target_id,
						$definitions,
						&$state,
						$key,
						$source_id,
						$target,
						&$pending,
						&$attempted
					): void {
						$planned_definitions = array();
						$planned_values      = array();
						foreach ( $definitions as $field_key => $definition ) {
							if ( ! array_key_exists( $field_key, (array) $state['values'] ) ) {
								continue;
							}
							$field_state = $state['targets'][ $key ]['fields'][ $field_key ] ?? array();
							if ( 'complete' === ( $field_state['status'] ?? '' ) ) {
								continue;
							}
							if (
								'status' === $field_key
								&& ! $this->status_target_participates(
									$target_id,
									(string) $state['values'][ $field_key ],
									(string) $state['group_id']
								)
							) {
								$state['targets'][ $key ]['fields'][ $field_key ] = array(
									'status' => 'pending',
									'error'  => '',
								);
								$pending = true;
								continue;
							}

							$attempted[]                       = $field_key;
							$planned_definitions[ $field_key ] = $definition;
							$planned_values[ $field_key ]      = $definition->map_for_target(
								$state['values'][ $field_key ],
								$source_id,
								$target_id,
								(string) $target['language']
							);
						}
						if ( array() === $planned_definitions ) {
							return;
						}

						$this->run_target_mutation(
							$target_id,
							$planned_definitions,
							$planned_values,
							function () use (
								$target_id,
								$planned_definitions,
								$planned_values,
								&$state,
								$key
							): void {
								foreach ( $planned_definitions as $field_key => $definition ) {
									$value = $planned_values[ $field_key ];
									if ( ! $definition->stored_value_matches( $target_id, $value ) ) {
										$definition->write( $target_id, $value );
									}
									$state['targets'][ $key ]['fields'][ $field_key ] = array(
										'status' => 'complete',
										'error'  => '',
									);
								}
							}
						);
					}
				);
			} catch ( Throwable $error ) {
				$error_class = substr( get_class( $error ), 0, 120 );
				foreach ( array_unique( array_map( 'strval', $attempted ) ) as $field_key ) {
					$state['targets'][ $key ]['fields'][ $field_key ] = array(
						'status' => 'failed',
						'error'  => $error_class,
					);
				}
				$failed       = true;
				$target_error = $error_class;
			}

			if ( $failed ) {
				$state['targets'][ $key ]['status'] = 'failed';
				$state['targets'][ $key ]['error']  = $target_error;
				$all_complete                       = false;
			} elseif ( $pending ) {
				$state['targets'][ $key ]['status'] = 'pending';
				$state['targets'][ $key ]['error']  = '';
				$all_complete                       = false;
			} else {
				$state['targets'][ $key ]['status'] = 'complete';
				$state['targets'][ $key ]['error']  = '';
				$successful[]                       = $target_id;
			}
			$operation = $operation->transition_to( $state );
			$this->store_operation_state( $operation->to_array() );
		}

		foreach ( $state['targets'] as $target ) {
			if ( ! in_array( $target['status'] ?? '', array( 'complete', 'omitted' ), true ) ) {
				$all_complete = false;
				break;
			}
		}
		$was_complete = true === $state['complete'];
		$operation    = $operation->transition_to( $state )->with_completion( $all_complete );
		$this->store_operation_state( $operation->to_array() );

		if ( $all_complete && ! $was_complete && array() !== $successful ) {
			$completed_state = $operation->to_array();
			$this->publish_synchronized(
				$kind,
				$source_id,
				$successful,
				$this->completed_field_keys( $completed_state ),
				$operation->id(),
				'term' === $kind ? $type : ''
			);
		}

		return $operation;
	}

	/**
	 * @param array<string, Field_Definition>   $definitions Current definitions.
	 * @param array<int, array<string, scalar>> $members     Locked group members.
	 */
	private function completed_is_current(
		Sync_Operation $operation,
		array $definitions,
		array $members
	): bool {
		$state     = $operation->to_array();
		$kind      = (string) $state['kind'];
		$source_id = (int) $state['source_id'];
		$group_id  = (string) $state['group_id'];
		if ( ! $this->membership_matches( $kind, $source_id, $group_id, null, $members ) ) {
			return false;
		}

		$id_key          = 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
		$current_targets = array();
		foreach ( $members as $member ) {
			$member_id = (int) ( $member[ $id_key ] ?? 0 );
			if ( $source_id !== $member_id ) {
				$current_targets[] = $member_id;
			}
		}
		$stored_targets = array_map( 'intval', array_keys( (array) $state['targets'] ) );
		sort( $current_targets, SORT_NUMERIC );
		sort( $stored_targets, SORT_NUMERIC );
		if ( $current_targets !== $stored_targets ) {
			return false;
		}

		foreach ( (array) $state['targets'] as $target_key => $target ) {
			$target_id = (int) $target_key;
			$language  = (string) ( $target['language'] ?? '' );
			$matches   = $this->membership_matches( $kind, $target_id, $group_id, $language, $members );
			$trashed   = 'post' === $kind && 'trash' === get_post_status( $target_id );
			if ( 'omitted' === ( $target['status'] ?? '' ) ) {
				if ( ! $matches || $trashed ) {
					continue;
				}

				return false;
			}
			if ( ! $matches || $trashed || 'complete' !== ( $target['status'] ?? '' ) ) {
				return false;
			}

			foreach ( (array) $state['values'] as $field_key => $source_value ) {
				$definition = $definitions[ $field_key ] ?? null;
				if ( ! $definition instanceof Field_Definition ) {
					return false;
				}
				if (
					'status' === $field_key
					&& ! $this->status_target_participates( $target_id, (string) $source_value, $group_id )
				) {
					return false;
				}
				try {
					$expected = $definition->map_for_target( $source_value, $source_id, $target_id, $language );
					if ( ! $definition->stored_value_matches( $target_id, $expected ) ) {
						return false;
					}
				} catch ( Throwable ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed>            $operation   Operation state.
	 * @param array<string, Field_Definition> $definitions Current definitions.
	 */
	private function source_is_superseded( array $operation, array $definitions ): bool {
		$source_id = (int) $operation['source_id'];
		foreach ( (array) $operation['values'] as $field_key => $stored_value ) {
			$definition = $definitions[ $field_key ] ?? null;
			if ( ! $definition instanceof Field_Definition ) {
				return true;
			}
			try {
				if ( ! $definition->source_value_matches( $source_id, $stored_value ) ) {
					return true;
				}
			} catch ( Throwable ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The status source joins only after reaching the synchronization base.
	 *
	 * @param array<int, array<string, scalar>> $rows Membership rows.
	 */
	private function status_source_participates( int $source_id, array $rows, string $id_key ): bool {
		$base = $this->base_member( $rows );
		if ( null === $base ) {
			return false;
		}
		$base_id  = (int) $base[ $id_key ];
		$group_id = (string) $base['group_id'];
		if ( $base_id === $source_id || (string) get_post_meta( $source_id, self::STATUS_PARTICIPATION_META, true ) === $group_id ) {
			return true;
		}
		$base_status   = get_post_status( $base_id );
		$source_status = get_post_status( $source_id );
		if ( false !== $base_status && $source_status === $base_status && 'trash' !== $source_status ) {
			update_post_meta( $source_id, self::STATUS_PARTICIPATION_META, $group_id );

			return true;
		}

		return false;
	}

	private function status_target_participates( int $target_id, string $base_status, string $group_id ): bool {
		if ( 'trash' === $base_status ) {
			return false;
		}
		if ( '' !== $group_id && (string) get_post_meta( $target_id, self::STATUS_PARTICIPATION_META, true ) === $group_id ) {
			return true;
		}
		$current = get_post_status( $target_id );
		if ( $base_status === $current ) {
			update_post_meta( $target_id, self::STATUS_PARTICIPATION_META, $group_id );

			return true;
		}

		return false;
	}

	/**
	 * @param array<int, array<string, scalar>> $members Locked group members.
	 */
	private function membership_matches(
		string $kind,
		int $object_id,
		string $group_id,
		?string $language,
		array $members
	): bool {
		$id_key = 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
		foreach ( $members as $row ) {
			if (
				(int) ( $row[ $id_key ] ?? 0 ) === $object_id
				&& (string) ( $row['group_id'] ?? '' ) === $group_id
			) {
				return null === $language
				|| $this->availability->codes_match( (string) ( $row['language'] ?? '' ), $language );
			}
		}

		return false;
	}

	/**
	 * @param array<int, array<string, scalar>> $members Locked group members.
	 */
	private function can_edit_targets(
		string $kind,
		string $type,
		int $source_id,
		array $members,
		string $id_key
	): bool {
		$targets = array();
		foreach ( $members as $member ) {
			$target_id = (int) ( $member[ $id_key ] ?? 0 );
			if ( 0 < $target_id && $source_id !== $target_id ) {
				$targets[] = $target_id;
			}
		}

		return $this->can_edit_object_ids( $kind, $type, $targets );
	}

	/**
	 * @param array<string, mixed> $operation Persisted operation state.
	 */
	private function can_edit_operation( array $operation ): bool {
		return $this->can_edit_object_ids(
			(string) $operation['kind'],
			(string) $operation['type'],
			array_map( 'intval', array_keys( (array) $operation['targets'] ) )
		);
	}

	/**
	 * @param array<int, int> $object_ids Post IDs or internal term-taxonomy IDs.
	 */
	private function can_edit_object_ids( string $kind, string $type, array $object_ids ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$object_ids = array_values( array_unique( array_filter( array_map( 'absint', $object_ids ) ) ) );
		if ( 'term' === $kind ) {
			$term_ids = $this->term_ids( $object_ids, $type );
			if ( count( $term_ids ) !== count( $object_ids ) ) {
				return false;
			}
			foreach ( $object_ids as $term_taxonomy_id ) {
				if ( ! current_user_can( 'edit_term', $term_ids[ $term_taxonomy_id ] ) ) {
					return false;
				}
			}

			return true;
		}
		if ( 'post' !== $kind ) {
			return false;
		}
		foreach ( $object_ids as $post_id ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, int>    $targets      Target IDs.
	 * @param array<int, string> $field_keys   Completed fields.
	 */
	private function publish_synchronized(
		string $kind,
		int $source_id,
		array $targets,
		array $field_keys,
		string $operation_id,
		string $taxonomy
	): void {
		if ( 'term' === $kind ) {
			$public_ids = $this->term_ids( array_merge( array( $source_id ), $targets ), $taxonomy );
			if ( ! isset( $public_ids[ $source_id ] ) ) {
				return;
			}
			$source_id = $public_ids[ $source_id ];
			$targets   = array_values(
				array_filter(
					array_map(
						static fn( int $target_id ): int => $public_ids[ $target_id ] ?? 0,
						$targets
					)
				)
			);
		}
		$callback = static function () use ( $kind, $source_id, $targets, $field_keys, $operation_id, $taxonomy ): void {
			/**
			 * Fires after an object synchronization pass completes.
			 *
			 * @param string             $kind         Object kind.
			 * @param int                $source_id    Public source object ID.
			 * @param array<int, int>    $targets      Public target object IDs.
			 * @param array<int, string> $field_keys   Synchronized field keys.
			 * @param string             $operation_id Unique operation ID.
			 * @param string             $taxonomy     Taxonomy for terms, otherwise empty.
			 */
			do_action( 'pwmlang_object_synchronized', $kind, $source_id, $targets, $field_keys, $operation_id, $taxonomy );
		};
		if ( $this->transaction->is_active() ) {
			$this->publications->defer_semantic( 'sync:' . $operation_id, $callback );

			return;
		}

		$callback();
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids Internal IDs.
	 * @return array<int, int>
	 */
	private function term_ids( array $term_taxonomy_ids, string $taxonomy ): array {
		$term_taxonomy_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_taxonomy_ids ) ) ) );
		if ( array() === $term_taxonomy_ids || '' === $taxonomy ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) );
		$sql          = "SELECT term_taxonomy_id, term_id FROM %i WHERE taxonomy = %s AND term_taxonomy_id IN ({$placeholders})";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer placeholder count is constructed immediately above.
		$query = $this->wpdb->prepare(
			$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL with a dynamic count of integer placeholders.
			array_merge( array( $this->wpdb->term_taxonomy, $taxonomy ), $term_taxonomy_ids )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'term_id', 'term_taxonomy_id' ) );
	}

	/**
	 * @return array<string, scalar>|null
	 */
	private function membership( string $kind, int $object_id, bool $for_update = false ): ?array {
		if ( $for_update ) {
			return 'post' === $kind
			? $this->posts->find_by_object_for_update( $object_id )
			: $this->terms->find_by_object_for_update( $object_id );
		}

		return 'post' === $kind
		? $this->posts->find_by_object( $object_id )
		: $this->terms->find_by_object( $object_id );
	}

	/**
	 * @return array<int, array<string, scalar>>
	 */
	private function group_members( string $kind, string $group_id, bool $for_update = false ): array {
		if ( $for_update ) {
			return 'post' === $kind
			? $this->posts->find_group_for_update( $group_id )
			: $this->terms->find_group_for_update( $group_id );
		}

		return 'post' === $kind
		? $this->posts->find_group( $group_id )
		: $this->terms->find_group( $group_id );
	}

	/**
	 * @param array<int, array<string, scalar>> $rows Membership rows.
	 * @return array<int, array<string, scalar>>
	 */
	private function order_members( array $rows, string $id_key ): array {
		usort(
			$rows,
			static function ( array $first, array $second ) use ( $id_key ): int {
				$date = strcmp( (string) $first['created_at'], (string) $second['created_at'] );

				return 0 !== $date ? $date : (int) $first[ $id_key ] <=> (int) $second[ $id_key ];
			}
		);

		return $rows;
	}

	/**
	 * @param array<int, array<string, scalar>> $rows Membership rows.
	 * @return array<string, scalar>|null
	 */
	private function base_member( array $rows ): ?array {
		$default = $this->languages->default();
		if ( null !== $default ) {
			foreach ( $rows as $row ) {
				if ( $this->availability->codes_match( $default->code, (string) $row['language'] ) ) {
					return $row;
				}
			}
		}

		return $rows[0] ?? null;
	}

	private function find_operation( string $operation_id ): ?Sync_Operation {
		foreach ( $this->all_operation_states() as $state ) {
			try {
				$operation = Sync_Operation::from_array( $state );
			} catch ( DomainException ) {
				continue;
			}
			if ( $operation->id() === $operation_id ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * Persist one operation against an authoritative locking snapshot.
	 *
	 * @param array<string, mixed> $operation Operation state.
	 * @return bool True when persisted, false on retryable snapshot conflict.
	 */
	private function persist_operation_state( array $operation ): bool {
		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; ++$attempt ) {
			$snapshot = $this->read_state_snapshot( ! $this->caller_owns_transaction );
			if ( $snapshot['conflict'] ) {
				return false;
			}
			$operations                              = $snapshot['operations'];
			$operations[ (string) $operation['id'] ] = $operation;
			if ( self::MAX_OPERATIONS < count( $operations ) ) {
				uasort(
					$operations,
					static fn( array $first, array $second ): int => (int) ( $first['created_at'] ?? 0 ) <=> (int) ( $second['created_at'] ?? 0 )
				);
				$operations = array_slice( $operations, -self::MAX_OPERATIONS, null, true );
			}
			$serialized = maybe_serialize( $operations );
			if (
				$snapshot['exists']
				&& $snapshot['serialized'] === $serialized
				&& in_array( $snapshot['autoload'], array( 'no', 'off', 'auto-off' ), true )
			) {
				$this->invalidate_option_cache();

				return true;
			}
			$written = $snapshot['exists']
			? $this->update_state_snapshot( $snapshot['serialized'], $serialized )
			: $this->insert_state_snapshot( $serialized );
			if ( null === $written ) {
				throw new RuntimeException( 'The synchronization state could not be persisted.' );
			}
			if ( ! $written ) {
				continue;
			}

			$this->invalidate_option_cache();

			return true;
		}

		return false;
	}

	/**
	 * Read the exact serialized option without request-local WordPress caches.
	 *
	 * @return array{exists: bool, conflict: bool, serialized: string, autoload: string, operations: array<string, array<string, mixed>>}
	 */
	private function read_state_snapshot( bool $for_update = false ): array {
		$query = $for_update
		? $this->wpdb->prepare(
			'SELECT option_value, autoload FROM %i WHERE option_name = %s FOR UPDATE',
			$this->wpdb->options,
			self::OPTION
		)
		: $this->wpdb->prepare(
			'SELECT option_value, autoload FROM %i WHERE option_name = %s LIMIT 1',
			$this->wpdb->options,
			self::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			if ( '' !== $this->wpdb->last_error ) {
				if ( str_contains( $this->wpdb->last_error, 'Record has changed since last read' ) ) {
					return array(
						'exists'     => false,
						'conflict'   => true,
						'serialized' => '',
						'autoload'   => '',
						'operations' => array(),
					);
				}
				throw new RuntimeException( 'The synchronization state could not be read.' );
			}

			return array(
				'exists'     => false,
				'conflict'   => false,
				'serialized' => '',
				'autoload'   => '',
				'operations' => array(),
			);
		}
		$serialized = (string) $row['option_value'];
		$value      = maybe_unserialize( $serialized );

		return array(
			'exists'     => true,
			'conflict'   => false,
			'serialized' => $serialized,
			'autoload'   => (string) $row['autoload'],
			'operations' => is_array( $value ) ? $value : array(),
		);
	}

	/**
	 * Queue state persistence until a caller-owned transaction commits.
	 *
	 * @param array<string, mixed> $operation Operation state.
	 */
	private function defer_operation_state( array $operation ): void {
		$this->transaction_operations_pending[ (string) $operation['id'] ] = $operation;
		$this->publications->defer_durability(
			'sync-state-store:' . spl_object_id( $this ),
			function (): void {
				$pending                              = $this->transaction_operations_pending;
				$this->transaction_operations_pending = array();
				foreach ( $pending as $queued ) {
					$this->store_operation_state( $queued );
				}
			},
			function (): void {
				$this->transaction_operations_pending = array();
			}
		);
	}

	/**
	 * @return bool|null True on write, false on conflict, null on SQL failure.
	 */
	private function update_state_snapshot( string $previous, string $next ): ?bool {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET option_value = %s, autoload = %s
			WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->wpdb->options,
			$next,
			'off',
			self::OPTION,
			$previous
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$updated = $this->wpdb->query( $query );

		return false === $updated ? null : 1 === $updated;
	}

	/**
	 * @return bool|null True on insert, false on conflict, null on SQL failure.
	 */
	private function insert_state_snapshot( string $serialized ): ?bool {
		$query = $this->wpdb->prepare(
			'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
			$this->wpdb->options,
			self::OPTION,
			$serialized,
			'off'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$inserted = $this->wpdb->query( $query );

		return false === $inserted ? null : 1 === $inserted;
	}

	private function invalidate_option_cache(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * @param array<string, Field_Definition> $definitions    Selected target fields.
	 * @param array<string, mixed>            $planned_values Mapped values keyed by field.
	 * @param array<int, string>              $locked_keys    Acquired global union.
	 * @return array<string, array{snapshot: mixed, keys: array<int, string>}>
	 */
	private function acquire_taxonomy_reservations(
		int $target_id,
		array $definitions,
		array $planned_values,
		array &$locked_keys
	): array {
		for ( $attempt = 0; 3 > $attempt; ++$attempt ) {
			$discovered = $this->discover_taxonomy_reservations( $target_id, $definitions, $planned_values );
			if ( array() === $discovered ) {
				return array();
			}
			$union = array();
			foreach ( $discovered as $reservation ) {
				$union = array_merge( $union, $reservation['keys'] );
			}
			$locked = $this->assignment_lock->acquire( $union );
			if ( $locked instanceof WP_Error ) {
				throw new RuntimeException( 'The synchronization target could not acquire its taxonomy reservation.' );
			}
			$locked_keys = $locked;
			try {
				$authoritative = $this->discover_taxonomy_reservations( $target_id, $definitions, $planned_values );
				if ( $discovered === $authoritative ) {
					return $authoritative;
				}
			} catch ( Throwable $error ) {
				$this->assignment_lock->release( $locked_keys );
				$locked_keys = array();
				throw $error;
			}
			$this->assignment_lock->release( $locked_keys );
			$locked_keys = array();
		}

		throw new RuntimeException( 'The synchronization target taxonomy assignments changed while their reservation was acquired.' );
	}

	/**
	 * @param array<string, Field_Definition> $definitions    Selected target fields.
	 * @param array<string, mixed>            $planned_values Mapped values keyed by field.
	 * @return array<string, array{snapshot: mixed, keys: array<int, string>}>
	 */
	private function discover_taxonomy_reservations( int $target_id, array $definitions, array $planned_values ): array {
		$reservations = array();
		foreach ( $definitions as $field_key => $definition ) {
			if ( ! $definition->has_snapshot_reservation() ) {
				continue;
			}
			$reservations[ $field_key ] = $definition->prepare_snapshot_reservation(
				$target_id,
				$planned_values[ $field_key ] ?? null
			);
		}

		return $reservations;
	}

	/**
	 * @param array<string, Field_Definition> $definitions Fields.
	 * @param array<string, mixed>            $snapshots   Previous values.
	 */
	private function restore_target_snapshots( int $target_id, array $definitions, array $snapshots ): void {
		foreach ( array_reverse( $definitions, true ) as $field_key => $definition ) {
			$snapshot = $snapshots[ $field_key ];
			if ( $definition->snapshot_matches( $target_id, $snapshot ) ) {
				continue;
			}
			$definition->restore_snapshot( $target_id, $snapshot );
		}
	}

	private function rollback_savepoint( string $savepoint ): bool {
		$rolled_back = $this->transaction->rollback_to_savepoint( $savepoint );
		$released    = $this->transaction->release_savepoint( $savepoint );

		return $rolled_back && $released;
	}

	private function next_savepoint(): string {
		++self::$savepoint_sequence;

		return 'pwmlang_sync_target_' . self::$savepoint_sequence;
	}

	/**
	 * @param array<string, mixed> $target Target state.
	 */
	private function omit_target_fields( array &$target ): void {
		foreach ( (array) ( $target['fields'] ?? array() ) as $field_key => $_state ) {
			$target['fields'][ $field_key ] = array(
				'status' => 'omitted',
				'error'  => '',
			);
		}
	}

	/**
	 * @param array<string, mixed> $operation Operation state.
	 * @return array<int, string>
	 */
	private function completed_field_keys( array $operation ): array {
		$completed = array();
		foreach ( array_map( 'strval', (array) $operation['field_keys'] ) as $field_key ) {
			$field_complete = true;
			foreach ( (array) $operation['targets'] as $target ) {
				if ( 'omitted' === ( $target['status'] ?? '' ) ) {
					continue;
				}
				if ( 'complete' !== ( $target['fields'][ $field_key ]['status'] ?? '' ) ) {
					$field_complete = false;
					break;
				}
			}
			if ( $field_complete ) {
				$completed[] = $field_key;
			}
		}

		return $completed;
	}

	/**
	 * @param array<string, mixed>|null $operation Operation.
	 * @return array<string, mixed>|null
	 */
	private function redact_operation( ?array $operation ): ?array {
		return null === $operation ? null : Sync_Operation::from_array( $operation )->to_public_array();
	}

	private function source_post( int $source_id ): ?WP_Post {
		$post = get_post( $source_id );

		return $post instanceof WP_Post && ! wp_is_post_revision( $source_id ) && ! wp_is_post_autosave( $source_id )
		? $post
		: null;
	}
}
