<?php
/**
 * Term translation membership persistence.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use wpdb;

/**
 * Exposes the term membership API backed by the shared membership store.
 */
final class Term_Translation_Repository {

	private Group_Membership_Store $store;

	private Transaction $transaction;

	public function __construct(
		private wpdb $wpdb,
		Group_Lock $group_lock,
		Cache_Versions $cache_versions,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Closure $transaction_support = null,
		?Closure $transaction_state = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$table             = $this->wpdb->prefix . 'pwmlang_term_translations';
		$tables            = array( $this->wpdb->terms, $this->wpdb->term_taxonomy, $table );
		$this->transaction = null !== $transaction
		? $transaction->with_tables( $tables, $transaction_support, $publications )
		: new Transaction(
			$this->wpdb,
			$tables,
			$transaction_state,
			$transaction_support,
			$publications
		);
		$this->store       = new Group_Membership_Store(
			$this->wpdb,
			$table,
			'term_taxonomy_id',
			'term_taxonomy_id',
			$group_lock,
			$cache_versions,
			$uuid_generator,
			$mutation_checkpoint,
			write_conflict_message: 'The requested term translation membership conflicts with existing data.'
		);
	}

	/** @return array<string, scalar>|null */
	public function find_by_object( int $term_taxonomy_id ): ?array {
		return $this->store->find_by_object( $term_taxonomy_id );
	}

	/** @return array<string, scalar>|null */
	public function find_by_object_for_update( int $term_taxonomy_id ): ?array {
		return $this->store->find_by_object_for_update(
			$term_taxonomy_id,
			'The term translation membership changed; retry.'
		);
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group( string $group_id ): array {
		return $this->store->find_group( $group_id );
	}

	/** @return array<int, array<string, scalar>> */
	public function find_group_for_update( string $group_id ): array {
		return $this->store->find_group_for_update(
			$group_id,
			'The term translation group changed; retry.'
		);
	}

	public function insert_member(
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		?string $group_id = null
	): string {
		$outcome = $this->insert_member_with_outcome(
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language,
			$group_id
		);
		if ( null === $outcome->current ) {
			throw new Repository_Conflict( 'The term membership insert did not return a durable result.' );
		}

		return $outcome->current['group_id'];
	}

	public function insert_member_with_outcome(
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		?string $group_id = null
	): Repository_Mutation {
		return $this->store->insert(
			$this->transaction,
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language,
			$group_id,
			true
		);
	}

	public function insert_member_from_source_with_outcome(
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		int $source_term_taxonomy_id
	): Repository_Mutation {
		return $this->store->insert_from_source(
			$this->transaction,
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language,
			$source_term_taxonomy_id
		);
	}

	public function replace_member(
		string $group_id,
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		bool $replace_occupied = true
	): Repository_Mutation {
		return $this->replace_member_internal(
			$group_id,
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language,
			$replace_occupied,
			null
		);
	}

	public function replace_member_from_source(
		int $source_term_taxonomy_id,
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		bool $replace_occupied = true
	): Repository_Mutation {
		$source = $this->find_by_object( $source_term_taxonomy_id );
		if ( null === $source ) {
			throw new Repository_Conflict( 'The selected source term is no longer grouped.' );
		}

		return $this->replace_member_internal(
			(string) $source['group_id'],
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language,
			$replace_occupied,
			$source_term_taxonomy_id
		);
	}

	public function remove_member_with_outcome( int $term_taxonomy_id ): Repository_Mutation {
		return $this->store->remove( $this->transaction, $term_taxonomy_id );
	}

	public function change_language( int $term_taxonomy_id, string $language ): Repository_Mutation {
		$membership = $this->find_by_object( $term_taxonomy_id );
		if ( null !== $membership ) {
			$term_id  = (int) $membership['term_id'];
			$taxonomy = (string) $membership['taxonomy'];
		} else {
			$row      = $this->store->lock_object_or_fail( $term_taxonomy_id );
			$term_id  = (int) $row['term_id'];
			$taxonomy = (string) $row['taxonomy'];
		}

		return $this->store->change_language(
			$this->transaction,
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$language
		);
	}

	private function replace_member_internal(
		string $group_id,
		int $term_taxonomy_id,
		int $term_id,
		string $taxonomy,
		string $language,
		bool $replace_occupied,
		?int $source_term_taxonomy_id
	): Repository_Mutation {
		return $this->store->replace(
			$this->transaction,
			$term_taxonomy_id,
			$term_id,
			$taxonomy,
			$group_id,
			$language,
			$replace_occupied,
			$source_term_taxonomy_id,
			fn(): Repository_Mutation => $this->insert_member_with_outcome(
				$term_taxonomy_id,
				$term_id,
				$taxonomy,
				$language,
				null
			)
		);
	}
}
