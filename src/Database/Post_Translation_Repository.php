<?php
/**
 * Post translation membership persistence.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use wpdb;

/**
 * Exposes the post membership API backed by the shared membership store.
 */
final class Post_Translation_Repository {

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
		$table             = $this->wpdb->prefix . 'pwmlang_post_translations';
		$tables            = array( $this->wpdb->posts, $this->wpdb->postmeta, $table );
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
			'post_id',
			'post_id',
			$group_lock,
			$cache_versions,
			$uuid_generator,
			$mutation_checkpoint,
			write_conflict_message: 'The requested post translation membership conflicts with existing data.'
		);
	}

	/** @return array<string, scalar>|null */
	public function find_by_object( int $post_id ): ?array {
		return $this->store->find_by_object( $post_id );
	}

	/** @return array<string, scalar>|null */
	public function find_by_object_for_update( int $post_id ): ?array {
		return $this->store->find_by_object_for_update(
			$post_id,
			'The post translation membership changed; retry.'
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
			'The post translation group changed; retry.'
		);
	}

	public function insert_member( int $post_id, string $language, ?string $group_id = null ): string {
		$outcome = $this->insert_member_with_outcome( $post_id, $language, $group_id );
		if ( null === $outcome->current ) {
			throw new Repository_Conflict( 'The post membership insert did not return a durable result.' );
		}

		return $outcome->current['group_id'];
	}

	public function insert_member_with_outcome(
		int $post_id,
		string $language,
		?string $group_id = null
	): Repository_Mutation {
		return $this->store->insert(
			$this->transaction,
			$post_id,
			$post_id,
			null,
			$language,
			$group_id,
			true
		);
	}

	public function insert_member_from_source_with_outcome(
		int $post_id,
		string $language,
		int $source_post_id
	): Repository_Mutation {
		return $this->store->insert_from_source(
			$this->transaction,
			$post_id,
			$post_id,
			null,
			$language,
			$source_post_id
		);
	}

	public function replace_member(
		string $group_id,
		int $post_id,
		string $language,
		bool $replace_occupied = true
	): Repository_Mutation {
		return $this->replace_member_internal( $group_id, $post_id, $language, $replace_occupied, null );
	}

	public function replace_member_from_source(
		int $source_post_id,
		int $post_id,
		string $language,
		bool $replace_occupied = true
	): Repository_Mutation {
		$source = $this->find_by_object( $source_post_id );
		if ( null === $source ) {
			throw new Repository_Conflict( 'The selected source post is no longer grouped.' );
		}

		return $this->replace_member_internal(
			(string) $source['group_id'],
			$post_id,
			$language,
			$replace_occupied,
			$source_post_id
		);
	}

	public function remove_member_with_outcome( int $post_id ): Repository_Mutation {
		return $this->store->remove( $this->transaction, $post_id );
	}

	/**
	 * @param Closure(array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}): void|null $before_commit
	 */
	public function change_language(
		int $post_id,
		string $language,
		?Closure $before_commit = null
	): Repository_Mutation {
		return $this->store->change_language(
			$this->transaction,
			$post_id,
			$post_id,
			null,
			$language,
			$before_commit
		);
	}

	private function replace_member_internal(
		string $group_id,
		int $post_id,
		string $language,
		bool $replace_occupied,
		?int $source_post_id
	): Repository_Mutation {
		return $this->store->replace(
			$this->transaction,
			$post_id,
			$post_id,
			null,
			$group_id,
			$language,
			$replace_occupied,
			$source_post_id,
			fn(): Repository_Mutation => $this->insert_member_with_outcome( $post_id, $language, null )
		);
	}
}
