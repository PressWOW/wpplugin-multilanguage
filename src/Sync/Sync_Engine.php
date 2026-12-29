<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use DomainException;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Repository_Conflict;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Options\Option_CAS_Store;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Field_Adapter;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

/** Coordinates field copies, locked linked-field propagation, atomic target writes, CAS operation state, and after-commit events. */
final class Sync_Engine {

	public const OPTION                    = 'pwmlang_sync_operations';
	public const STATUS_PARTICIPATION_META = '_pwmlang_status_linked';
	private const MAX_OPERATIONS           = 25;
	private const WRITE_ATTEMPTS           = 5;
	private const GROUP_LOCK_ATTEMPTS      = 3;

	/** @var array<string, true> */
	private static array $active_guards   = array();
	private static int $savepoint_counter = 0;
	/** @var array<string, array<string, mixed>> */
	private array $transaction_operations_pending = array();
	private bool $caller_owns_transaction         = false;
	private Transaction $transaction;
	private After_Commit_Publications $publications;
	private Term_Assignment_Lock $assignment_lock;
	private Option_CAS_Store $store;
	private Term_Identity_Reader $term_identities;

	public function __construct( private Sync_Plan $plan, private Post_Translation_Repository $posts, private Term_Translation_Repository $terms, private Language_Catalog $languages, private Language_Availability $availability, private Group_Lock $group_lock, private wpdb $wpdb, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null, ?Term_Assignment_Lock $assignment_lock = null, ?Term_Identity_Reader $term_identities = null ) {
		$tables                = array( $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->termmeta );
		$base_transaction      = $transaction ?? new Transaction( $wpdb, $tables, publications: $publications );
		$this->publications    = $publications ?? new After_Commit_Publications( $wpdb, $base_transaction );
		$this->transaction     = $base_transaction->with_tables( $tables, null, $this->publications );
		$this->assignment_lock = $assignment_lock ?? new Term_Assignment_Lock( $wpdb );
		$this->store           = new Option_CAS_Store( $wpdb, self::OPTION );
		$this->term_identities = $term_identities ?? new Term_Identity_Reader( $wpdb );
	}
	public static function is_guarded( string $object_kind, int $object_id ): bool {
		return isset( self::$active_guards[ $object_kind . ':' . $object_id ] );
	}
	/**
	 * @template T
	 * @param callable(): T $operation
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
	public function copy_post( int $source_id, int $target_id ): void {
		$this->copy_fields( 'post', '', $source_id, $target_id );
	}
	public function copy_post_translation( int $source_id, int $target_id ): void {
		$this->copy_fields( 'post', '', $source_id, $target_id, array( 'status' ) );
	}
	public function copy_term( int $source_term_taxonomy_id, int $target_term_taxonomy_id, string $taxonomy ): void {
		$this->copy_fields( 'term', $taxonomy, $source_term_taxonomy_id, $target_term_taxonomy_id );
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function initialize_post_group( int $member_id, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'post', '', $member_id, $field_keys, true, false )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function initialize_post_group_as_system( int $member_id, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'post', '', $member_id, $field_keys, true, true )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function initialize_term_group( int $member_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'term', $taxonomy, $member_id, $field_keys, true, false )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function initialize_term_group_as_system( int $member_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'term', $taxonomy, $member_id, $field_keys, true, true )?->to_public_array();
	}
	public function post_saved( int $post_id, WP_Post $post, bool $update ): void {
		unset( $update );
		if ( ! self::is_guarded( 'post', $post_id ) && 'trash' !== $post->post_status && ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			$this->synchronize( 'post', '', $post_id, null, false, false );
		}
	}
	public function post_taxonomy_assignment_changed( int $post_id, string $field_key, ?Field_Definition $field = null ): void {
		if ( ! self::is_guarded( 'post', $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
			$this->synchronize( 'post', '', $post_id, array( $field_key ), false, false, null === $field ? null : array( $field_key => $field ) );
		}
	}
	public function term_saved( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		unset( $term_id );
		if ( ! self::is_guarded( 'term', $term_taxonomy_id ) ) {
			$this->synchronize( 'term', $taxonomy, $term_taxonomy_id, null, false, false );
		}
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function synchronize_post( int $source_id, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'post', '', $source_id, $field_keys, false, false )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function synchronize_post_as_system( int $source_id, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'post', '', $source_id, $field_keys, false, true )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function synchronize_term( int $source_term_taxonomy_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'term', $taxonomy, $source_term_taxonomy_id, $field_keys, false, false )?->to_public_array();
	}
	/**
	 * @param array<int, string>|null $field_keys
	 * @return array<string, mixed>|null
	 */
	public function synchronize_term_as_system( int $source_term_taxonomy_id, string $taxonomy, ?array $field_keys = null ): ?array {
		return $this->synchronize( 'term', $taxonomy, $source_term_taxonomy_id, $field_keys, false, true )?->to_public_array();
	}
	/** @return array<string, mixed>|null */
	public function retry( string $operation_id ): ?array {
		return $this->do_retry( $operation_id, false )?->to_public_array();
	}
	/** @return array<string, mixed>|null */
	public function retry_as_system( string $operation_id ): ?array {
		return $this->do_retry( $operation_id, true )?->to_public_array();
	}
	/** @return array<string, mixed>|null */
	public function operation( string $operation_id ): ?array {
		return $this->find_operation( $operation_id )?->to_public_array();
	}
	/**
	 * @template T
	 * @param array<string, Field_Definition> $definitions
	 * @param array<string, mixed>            $planned_values
	 * @param callable(): T                   $mutation
	 * @return T
	 */
	public function run_target_mutation( int $target_id, array $definitions, array $planned_values, callable $mutation ): mixed {
		$snapshots   = array();
		$locked_keys = array();
		$scope_token = '';
		try {
			$reservations = $this->acquire_taxonomy_reservations( $target_id, $definitions, $planned_values, $locked_keys );
			$scope_token  = array() !== $locked_keys ? $this->assignment_lock->begin_closed_scope( $locked_keys ) : '';
			foreach ( $reservations as $k => $reservation ) {
				$snapshots[ $k ] = $reservation['snapshot'];
				$definitions[ $k ]->activate_snapshot_reservation( $target_id, $locked_keys );
			}
			foreach ( array_diff_key( $definitions, $snapshots ) as $k => $def ) {
				$snapshots[ $k ] = $def->snapshot_for_restore( $target_id, $planned_values[ $k ] ?? null );
			}
			$invalidate = static function () use ( $target_id, $definitions, $snapshots ): void {
				foreach ( $definitions as $k => $def ) {
					$def->invalidate_snapshot_cache( $target_id, $snapshots[ $k ] );
				}
			};
			$compensate = static function () use ( $target_id, $definitions, $snapshots ): void {
				try {
					foreach ( array_reverse( $definitions, true ) as $k => $def ) {
						if ( ! $def->snapshot_matches( $target_id, $snapshots[ $k ] ) ) {
							$def->restore_snapshot( $target_id, $snapshots[ $k ] );
						}
					}
				} catch ( Throwable $error ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve recovery failure.
					throw new RuntimeException( 'The synchronization target failed and its previous state could not be restored.', 0, $error );
				}
			};
			return $this->transaction->run_with_savepoint( 'pwmlang_sync_target_' . ( ++self::$savepoint_counter ), $mutation, $invalidate, $compensate );
		} finally {
			try {
				foreach ( array_reverse( array_intersect_key( $definitions, $snapshots ), true ) as $k => $def ) {
					$def->release_snapshot( $target_id, $snapshots[ $k ] );
				}
			} finally {
				if ( '' !== $scope_token ) {
					$this->assignment_lock->end_closed_scope( $scope_token );
				}
				$this->assignment_lock->release( $locked_keys );
			}
		}
	}
	/** @return array<string, array<string, mixed>> */
	public function all_operation_states(): array {
		/** @var array<string, array<string, mixed>> $stored */
		$stored = array_filter( $this->store->snapshot( false, 'The synchronization state could not be read.' )['value'], 'is_array' );
		return array_replace( $stored, $this->transaction_operations_pending );
	}
	/** @param array<string, mixed> $operation */
	public function store_operation_state( array $operation ): void {
		if ( $this->persist_operation_state( $operation ) ) {
			return;
		}
		if ( ! $this->caller_owns_transaction ) {
			throw new RuntimeException( 'The synchronization state changed concurrently too many times.' );
		}
		$this->transaction_operations_pending[ (string) $operation['id'] ] = $operation;
		$this->publications->defer_durability( 'sync-state-store:' . spl_object_id( $this ), fn(): null => $this->flush_deferred_operations( true ), fn(): null => $this->flush_deferred_operations( false ) );
	}
	/**
	 * @template T
	 * @param callable(): T $operation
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
	private function flush_deferred_operations( bool $persist ): null {
		$pending                              = $this->transaction_operations_pending;
		$this->transaction_operations_pending = array();
		if ( $persist ) {
			foreach ( $pending as $queued ) {
				$this->store_operation_state( $queued );
			}
		}
		return null;
	}
	/** @param array<int, string> $excluded_keys */
	private function copy_fields( string $kind, string $type, int $source_id, int $target_id, array $excluded_keys = array() ): void {
		if ( 'post' === $kind && '' === $type ) {
			$post = get_post( $source_id );
			$type = $post instanceof WP_Post && ! wp_is_post_revision( $source_id ) && ! wp_is_post_autosave( $source_id ) ? $post->post_type : '';
		}
		$row             = '' === $type ? null : ( 'post' === $kind ? $this->posts : $this->terms )->find_by_object( $target_id );
		$target_language = is_array( $row ) ? $this->availability->canonical_code( (string) $row['language'] ) : '';
		if ( '' === $target_language ) {
			return;
		}
		$definitions = array();
		$values      = array();
		foreach ( array_diff_key( $this->plan->copy_fields( $kind, $type ), array_fill_keys( $excluded_keys, true ) ) as $key => $def ) {
			$value = $def->map_for_target( $def->read( $source_id ), $source_id, $target_id, $target_language );
			if ( ! $def->stored_value_matches( $target_id, $value ) ) {
				$definitions[ $key ] = $def;
				$values[ $key ]      = $value;
			}
		}
		if ( array() !== $definitions ) {
			self::run_guarded( $kind, $target_id, fn(): null => $this->write_target_fields( $target_id, $definitions, $values ) );
		}
	}
	private function do_retry( string $operation_id, bool $as_system ): ?Sync_Operation {
		return $this->with_transaction_context(
			function () use ( $operation_id, $as_system ): ?Sync_Operation {
				$op = $this->find_operation( $operation_id );
				return null === $op || $op->is_complete() ? $op : $this->group_lock->run(
					$op->group_id,
					function () use ( $op, $as_system ): Sync_Operation {
						$op = $this->find_operation( $op->id ) ?? $op;
						return $op->complete ? $op : $this->execute_locked( $op, ( 'post' === $op->kind ? $this->posts : $this->terms )->find_group_for_update( $op->group_id ), $as_system );
					}
				);
			}
		);
	}
	/**
	 * @param array<int, string>|null              $field_keys
	 * @param array<string, Field_Definition>|null $preloaded
	 */
	private function synchronize( string $kind, string $type, int $source_id, ?array $field_keys, bool $initialization, bool $as_system, ?array $preloaded = null ): ?Sync_Operation {
		if ( ! $initialization && self::is_guarded( $kind, $source_id ) ) {
			return null;
		}
		if ( ! $initialization && 'post' === $kind && '' === $type ) {
			$post = get_post( $source_id );
			$type = $post instanceof WP_Post && ! wp_is_post_revision( $source_id ) && ! wp_is_post_autosave( $source_id ) && 'trash' !== $post->post_status ? $post->post_type : '';
			if ( '' === $type ) {
				return null;
			}
		}
		$previous                      = $this->caller_owns_transaction;
		$this->caller_owns_transaction = $previous || $this->transaction->is_active();
		try {
			$repo = 'post' === $kind ? $this->posts : $this->terms;
			for ( $attempt = 0; $attempt < self::GROUP_LOCK_ATTEMPTS; ++$attempt ) {
				$membership = $repo->find_by_object( $source_id );
				if ( null === $membership || ( $initialization && 'term' === $kind && (string) ( $membership['taxonomy'] ?? '' ) !== $type ) ) {
					return null;
				}
				$group_id = (string) $membership['group_id'];
				$changed  = false;
				$result   = $this->group_lock->run(
					$group_id,
					function () use ( $repo, $kind, $type, $source_id, $field_keys, $initialization, $as_system, $preloaded, $group_id, &$changed ): ?Sync_Operation {
						$locked = $repo->find_by_object_for_update( $source_id );
						if ( null !== $locked && $group_id === (string) $locked['group_id'] ) {
							return $this->synchronize_locked( $kind, $type, $source_id, $field_keys, $initialization, $group_id, $as_system, $preloaded );
						}
						$changed = null !== $locked && $this->caller_owns_transaction ? throw new Repository_Conflict( 'The translation group changed inside an active transaction; retry.' ) : null !== $locked;
						return null;
					}
				);
				if ( ! $changed ) {
					return $result;
				}
			}
			throw new Repository_Conflict( 'The translation group kept changing during synchronization; retry.' );
		} finally {
			$this->caller_owns_transaction = $previous;
		}
	}
	/**
	 * @param array<int, string>|null              $field_keys
	 * @param array<string, Field_Definition>|null $preloaded
	 */
	private function synchronize_locked( string $kind, string $type, int $source_id, ?array $field_keys, bool $initialization, string $group_id, bool $as_system, ?array $preloaded ): ?Sync_Operation {
		$rows   = ( 'post' === $kind ? $this->posts : $this->terms )->find_group_for_update( $group_id );
		$id_key = 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
		$base   = 2 > count( $rows ) ? null : $this->base_member( $rows, $id_key );
		if ( 2 > count( $rows ) || ( $initialization && null === $base ) ) {
			return null;
		}
		if ( $initialization ) {
			$source_id = (int) $base[ $id_key ];
			$post      = 'post' === $kind ? get_post( $source_id ) : null;
			if ( self::is_guarded( $kind, $source_id ) || ( 'post' === $kind && ! $post instanceof WP_Post ) ) {
				return null;
			}
			$type = $post instanceof WP_Post ? $post->post_type : $type;
		}
		$definitions = $preloaded ?? ( null === $field_keys ? $this->plan->linked_fields( $kind, $type ) : array_intersect_key( $this->plan->linked_fields( $kind, $type ), array_fill_keys( $field_keys, true ) ) );
		if ( array() === $definitions ) {
			return null;
		}
		$targets = array();
		foreach ( $rows as $row ) {
			if ( (int) $row[ $id_key ] !== $source_id ) {
				$targets[ $this->availability->canonical_code( (string) $row['language'] ) ] = (int) $row[ $id_key ];
			}
		}
		if ( ! $as_system && ! $this->can_edit_object_ids( $kind, $type, array_values( $targets ) ) ) {
			return null;
		}
		$source_values = array();
		foreach ( $definitions as $key => $def ) {
			if ( 'status' === $key && ( null === $base || ( (int) $base[ $id_key ] !== $source_id && ! $this->status_participates( $source_id, get_post_status( (int) $base[ $id_key ] ), (string) $base['group_id'], false ) ) ) ) {
				continue;
			}
			$value = $def->read( $source_id );
			if ( 'status' !== $key || 'trash' !== $value ) {
				$source_values[ $key ] = $value;
			}
		}
		if ( array() === $source_values ) {
			return null;
		}
		ksort( $targets, SORT_STRING );
		$candidate = Sync_Operation::for_sync( $kind, $type, $group_id, $source_id, $source_values, $targets );
		$persisted = $this->find_operation( $candidate->id() );
		if ( null !== $persisted && ! $persisted->is_complete() ) {
			return $this->execute_locked( $persisted, $rows, $as_system, $definitions );
		}
		if ( null !== $persisted && $this->completed_is_current( $persisted, $definitions, $rows ) ) {
			return $persisted;
		}
		$candidate = null !== $persisted ? $candidate->with_created_at( $persisted->created_at() ) : $candidate;
		$this->store_operation_state( $candidate->to_array() );
		return $this->execute_locked( $candidate, $rows, $as_system, $definitions );
	}
	/**
	 * @param array<int, array<string, scalar>>    $members
	 * @param array<string, Field_Definition>|null $resolved_definitions
	 */
	private function execute_locked( Sync_Operation $operation, array $members, bool $as_system, ?array $resolved_definitions = null ): Sync_Operation {
		$kind        = $operation->kind;
		$type        = $operation->type;
		$source_id   = $operation->source_id;
		$definitions = array_intersect_key( $resolved_definitions ?? $this->plan->linked_fields( $kind, $type ), array_fill_keys( $operation->field_keys, true ) );
		if ( ! $as_system && ! $this->can_edit_object_ids( $kind, $type, array_keys( $operation->targets ) ) ) {
			return $operation;
		}
		$member_languages = $this->member_languages( $kind, $operation->group_id, $members );
		$superseded       = array_any( $operation->values, static fn( mixed $v, string $k ): bool => ! isset( $definitions[ $k ] ) || ! self::safe_check( static fn(): bool => $definitions[ $k ]->source_value_matches( $source_id, $v ) ) );
		$early            = $superseded ? $operation->supersede() : ( ! isset( $member_languages[ $source_id ] ) ? $operation->omit_unfinished_targets() : null );
		if ( null !== $early ) {
			$this->store_operation_state( $early->to_array() );
			return $early;
		}
		$was_complete = $operation->complete;
		$successful   = array();
		$target_ids   = array_keys( $operation->targets );
		sort( $target_ids, SORT_NUMERIC );
		foreach ( $target_ids as $target_id ) {
			$target = $operation->targets[ $target_id ];
			if ( 'complete' === $target['status'] ) {
				$successful[] = $target_id;
			} elseif ( ! isset( $member_languages[ $target_id ] ) || ! $this->availability->codes_match( $member_languages[ $target_id ], $target['language'] ) || ( 'post' === $kind && 'trash' === get_post_status( $target_id ) ) ) {
				$operation = $operation->with_target_omitted( $target_id );
			} else {
				$operation = $this->execute_target( $operation, $target_id, $definitions, $successful );
			}
		}
		$all_complete = array_all( $operation->targets, static fn( array $t ): bool => 'complete' === $t['status'] || 'omitted' === $t['status'] );
		$operation    = $operation->with_completion( $all_complete );
		$this->store_operation_state( $operation->to_array() );
		if ( $all_complete && ! $was_complete && array() !== $successful ) {
			$ids = 'term' === $kind ? $this->term_identities->term_ids( array_merge( array( $source_id ), $successful ), $type ) : array();
			if ( 'term' !== $kind || isset( $ids[ $source_id ] ) ) {
				$pub_targets = 'term' === $kind ? array_values( array_filter( array_map( static fn( int $id ): int => $ids[ $id ] ?? 0, $successful ) ) ) : $successful;
				$this->publications->publish_action( 'pwmlang_object_synchronized', array( $kind, 'term' === $kind ? $ids[ $source_id ] : $source_id, $pub_targets, $operation->completed_field_keys(), $operation->id(), 'term' === $kind ? $type : '' ), 'sync:' . $operation->id() );
			}
		}
		return $operation;
	}
	/**
	 * @param array<string, Field_Definition> $definitions
	 * @param array<int, int>                 $successful
	 */
	private function execute_target( Sync_Operation $operation, int $target_id, array $definitions, array &$successful ): Sync_Operation {
		$target  = $operation->targets[ $target_id ];
		$fields  = $target['fields'];
		$pending = false;
		$planned = array();
		try {
			self::run_guarded(
				$operation->kind,
				$target_id,
				function () use ( $operation, $target_id, $target, $definitions, &$fields, &$pending, &$planned ): void {
					$planned_values = array();
					foreach ( array_intersect_key( $definitions, $operation->values ) as $k => $def ) {
						if ( 'complete' === ( $fields[ $k ]['status'] ?? '' ) ) {
							continue;
						}
						if ( 'status' === $k && ! $this->status_participates( $target_id, (string) $operation->values[ $k ], $operation->group_id, true ) ) {
							$fields[ $k ] = Sync_Operation::field_state( 'pending' );
							$pending      = true;
							continue;
						}
						$planned[ $k ]        = $def;
						$planned_values[ $k ] = $def->map_for_target( $operation->values[ $k ], $operation->source_id, $target_id, $target['language'] );
					}
					if ( array() !== $planned ) {
						$this->run_target_mutation( $target_id, $planned, $planned_values, fn(): null => $this->write_target_fields( $target_id, $planned, $planned_values ) );
						$fields = array_replace( $fields, array_fill_keys( array_keys( $planned ), Sync_Operation::field_state( 'complete' ) ) );
					}
				}
			);
		} catch ( Throwable $error ) {
			$error_class = substr( get_class( $error ), 0, 120 );
			return $operation->with_target_result( $target_id, 'failed', $error_class, array_replace( $fields, array_fill_keys( array_keys( $planned ), Sync_Operation::field_state( 'failed', $error_class ) ) ) );
		}
		if ( ! $pending ) {
			$successful[] = $target_id;
		}
		return $operation->with_target_result( $target_id, $pending ? 'pending' : 'complete', '', $fields );
	}
	/**
	 * @param array<string, Field_Definition> $definitions
	 * @param array<string, mixed>            $values
	 */
	private function write_target_fields( int $target_id, array $definitions, array $values ): null {
		$post_columns     = array();
		$term_args        = array();
		$term_adapter     = null;
		$term_lookup_slug = null;
		$other            = array();
		foreach ( $definitions as $k => $def ) {
			if ( ! $def->stored_value_matches( $target_id, $values[ $k ] ) ) {
				if ( $def->adapter instanceof Post_Field_Adapter ) {
					$post_columns += $def->adapter->column_values( $values[ $k ] );
				} elseif ( $def->adapter instanceof Term_Field_Adapter ) {
					$term_adapter     = $def->adapter;
					$term_args       += $def->adapter->field_arg( $values[ $k ] );
					$term_lookup_slug = 'slug' === $k ? (string) $values[ $k ] : $term_lookup_slug;
				} else {
					$other[ $k ] = $def;
				}
			}
		}
		Post_Field_Adapter::write_batch( $target_id, $post_columns );
		if ( array() !== $term_args && null !== $term_adapter ) {
			$term = $term_adapter->term( $target_id );
			Term_Field_Adapter::write_batch( $term, $term_args, $term_lookup_slug ?? $term->slug );
		}
		foreach ( $other as $k => $def ) {
			$def->write( $target_id, $values[ $k ] );
		}
		return null;
	}
	/**
	 * @param array<string, Field_Definition>   $definitions
	 * @param array<int, array<string, scalar>> $members
	 */
	private function completed_is_current( Sync_Operation $operation, array $definitions, array $members ): bool {
		$member_languages = $this->member_languages( $operation->kind, $operation->group_id, $members );
		$has_source       = isset( $member_languages[ $operation->source_id ] );
		unset( $member_languages[ $operation->source_id ] );
		if ( ! $has_source || count( $member_languages ) !== count( $operation->targets ) || array() !== array_diff_key( $member_languages, $operation->targets ) ) {
			return false;
		}
		foreach ( $operation->targets as $target_id => $target ) {
			$active = $this->availability->codes_match( $member_languages[ $target_id ], $target['language'] ) && ( 'post' !== $operation->kind || 'trash' !== get_post_status( $target_id ) );
			if ( 'omitted' === $target['status'] ? $active : ( ! $active || 'complete' !== $target['status'] || ! array_all( $operation->values, fn( mixed $v, string $k ): bool => isset( $definitions[ $k ] ) && ( 'status' !== $k || $this->status_participates( $target_id, (string) $v, $operation->group_id, true ) ) && self::safe_check( static fn(): bool => $definitions[ $k ]->stored_value_matches( $target_id, $definitions[ $k ]->map_for_target( $v, $operation->source_id, $target_id, $target['language'] ) ) ) ) ) ) {
				return false;
			}
		}
		return true;
	}
	private function status_participates( int $post_id, string|false $expected_status, string $group_id, bool $reject_trash_meta ): bool {
		if ( $reject_trash_meta && 'trash' === $expected_status ) {
			return false;
		}
		if ( ( ! $reject_trash_meta || '' !== $group_id ) && (string) get_post_meta( $post_id, self::STATUS_PARTICIPATION_META, true ) === $group_id ) {
			return true;
		}
		if ( false !== $expected_status && 'trash' !== $expected_status && get_post_status( $post_id ) === $expected_status ) {
			update_post_meta( $post_id, self::STATUS_PARTICIPATION_META, $group_id );
			return true;
		}
		return false;
	}
	/**
	 * @param array<int, array<string, scalar>> $members
	 * @return array<int, string>
	 */
	private function member_languages( string $kind, string $group_id, array $members ): array {
		$id_key = 'post' === $kind ? 'post_id' : 'term_taxonomy_id';
		$map    = array();
		foreach ( $members as $row ) {
			if ( (string) ( $row['group_id'] ?? '' ) === $group_id ) {
				$map[ (int) ( $row[ $id_key ] ?? 0 ) ] = (string) ( $row['language'] ?? '' );
			}
		}
		return $map;
	}
	/** @param array<int, int> $object_ids */
	private function can_edit_object_ids( string $kind, string $type, array $object_ids ): bool {
		if ( ! is_user_logged_in() || ( 'post' !== $kind && 'term' !== $kind ) ) {
			return false;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $object_ids ) ) ) );
		if ( 'term' === $kind ) {
			$term_ids = $this->term_identities->term_ids( $ids, $type );
			if ( count( $term_ids ) !== count( $ids ) ) {
				return false;
			}
			$ids = array_values( $term_ids );
		}
		$cap = 'term' === $kind ? 'edit_term' : 'edit_post';
		return array_all( $ids, static fn( int $id ): bool => current_user_can( $cap, $id ) );
	}
	/**
	 * @param array<int, array<string, scalar>> $rows
	 * @return array<string, scalar>|null
	 */
	private function base_member( array $rows, string $id_key ): ?array {
		$default = $this->languages->default();
		$found   = null === $default ? null : array_find( $rows, fn( array $r ): bool => $this->availability->codes_match( $default->code, (string) $r['language'] ) );
		if ( null !== $found ) {
			return $found;
		}
		usort( $rows, static fn( array $a, array $b ): int => ( ( strcmp( (string) $a['created_at'], (string) $b['created_at'] ) <=> 0 ) * 2 ) + ( (int) $a[ $id_key ] <=> (int) $b[ $id_key ] ) );
		return $rows[0] ?? null;
	}
	private function find_operation( string $operation_id ): ?Sync_Operation {
		$state = $this->all_operation_states()[ $operation_id ] ?? null;
		try {
			$op = is_array( $state ) ? Sync_Operation::from_array( $state ) : null;
			return null !== $op && $op->id() === $operation_id ? $op : null;
		} catch ( DomainException ) {
			return null;
		}
	}
	/** @param array<string, mixed> $operation */
	private function persist_operation_state( array $operation ): bool {
		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; ++$attempt ) {
			try {
				$snapshot = $this->store->snapshot( ! $this->caller_owns_transaction, 'The synchronization state could not be read.' );
			} catch ( RuntimeException $error ) {
				if ( str_contains( (string) $this->wpdb->last_error, 'Record has changed since last read' ) ) {
					return false;
				}
				throw $error;
			}
			$operations                              = array_filter( $snapshot['value'], 'is_array' );
			$operations[ (string) $operation['id'] ] = $operation;
			if ( self::MAX_OPERATIONS < count( $operations ) ) {
				uasort( $operations, static fn( array $a, array $b ): int => (int) ( $a['created_at'] ?? 0 ) <=> (int) ( $b['created_at'] ?? 0 ) );
				$operations = array_slice( $operations, -self::MAX_OPERATIONS, null, true );
			}
			$serialized = maybe_serialize( $operations );
			$written    = $snapshot['exists'] && $snapshot['raw'] === $serialized && $this->store->is_nonautoload_value( $snapshot['autoload'] ) ? true : $this->store->write_snapshot( $snapshot, $serialized );
			if ( true === ( $written ?? throw new RuntimeException( 'The synchronization state could not be persisted.' ) ) ) {
				$this->store->invalidate_cache();
				return true;
			}
		}
		return false;
	}
	/**
	 * @param array<string, Field_Definition> $definitions
	 * @param array<string, mixed>            $planned_values
	 * @param array<int, string>              $locked_keys
	 * @return array<string, array{snapshot: mixed, keys: array<int, string>}>
	 */
	private function acquire_taxonomy_reservations( int $target_id, array $definitions, array $planned_values, array &$locked_keys ): array {
		$reservable = array_filter( $definitions, static fn( Field_Definition $d ): bool => $d->has_snapshot_reservation() );
		if ( array() === $reservable ) {
			return array();
		}
		$keys     = array_keys( $reservable );
		$discover = static fn(): array => array_combine( $keys, array_map( static fn( string $k ): array => $reservable[ $k ]->prepare_snapshot_reservation( $target_id, $planned_values[ $k ] ?? null ), $keys ) );
		for ( $attempt = 0; 3 > $attempt; ++$attempt ) {
			$discovered  = $discover();
			$locked      = $this->assignment_lock->acquire( array_merge( ...array_values( array_column( $discovered, 'keys' ) ) ) );
			$locked_keys = $locked instanceof WP_Error ? throw new RuntimeException( 'The synchronization target could not acquire its taxonomy reservation.' ) : $locked;
			$ok          = false;
			try {
				if ( $discovered === $discover() ) {
					$ok = true;
					return $discovered;
				}
			} finally {
				if ( ! $ok ) {
					$this->assignment_lock->release( $locked_keys );
					$locked_keys = array();
				}
			}
		}
		throw new RuntimeException( 'The synchronization target taxonomy assignments changed while their reservation was acquired.' );
	}
	/** @param callable(): bool $check */
	private static function safe_check( callable $check ): bool {
		try {
			return $check();
		} catch ( Throwable ) {
			return false;
		}
	}
}
