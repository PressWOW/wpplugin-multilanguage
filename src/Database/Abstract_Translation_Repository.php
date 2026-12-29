<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use wpdb;

abstract class Abstract_Translation_Repository {

	protected Group_Membership_Store $store;
	protected Transaction $transaction;

	/** @param array<int, string> $tables */
	public function __construct(
		protected wpdb $wpdb,
		string $table,
		string $object_column,
		array $tables,
		private string $kind,
		Group_Lock $group_lock,
		Cache_Versions $cache_versions,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Closure $transaction_support = null,
		?Closure $transaction_state = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->transaction = null !== $transaction ? $transaction->with_tables( $tables, $transaction_support, $publications ) : new Transaction( $wpdb, $tables, $transaction_state, $transaction_support, $publications );
		$this->store       = new Group_Membership_Store( $wpdb, $table, $object_column, $object_column, $group_lock, $cache_versions, $uuid_generator, $mutation_checkpoint, write_conflict_message: "The requested {$kind} translation membership conflicts with existing data." );
	}

	/** @return array<string, scalar>|null */
	public function find_by_object( int $object_id ): ?array {
		return $this->store->find_by_object( $object_id );
	}

	/** @return array<string, scalar>|null */
	public function find_by_object_for_update( int $object_id ): ?array {
		return $this->store->find_by_object_for_update( $object_id, "The {$this->kind} translation membership changed; retry." );
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group( string $group_id ): array {
		return $this->store->find_group( $group_id );
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group_for_update( string $group_id ): array {
		return $this->store->find_group_for_update( $group_id, "The {$this->kind} translation group changed; retry." );
	}

	public function remove_member_with_outcome( int $object_id ): Repository_Mutation {
		return $this->store->remove( $this->transaction, $object_id );
	}

	protected function require_group_id( Repository_Mutation $outcome ): string {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal kind string.
		return $outcome->current['group_id'] ?? throw new Repository_Conflict( "The {$this->kind} membership insert did not return a durable result." );
	}

	protected function require_source_group_id( int $source_object_id ): string {
		$source = $this->find_by_object( $source_object_id );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal kind string.
		return null !== $source ? (string) $source['group_id'] : throw new Repository_Conflict( "The selected source {$this->kind} is no longer grouped." );
	}
}
