<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use wpdb;

final class Post_Translation_Repository extends Abstract_Translation_Repository {

	public function __construct(
		wpdb $wpdb,
		Group_Lock $group_lock,
		Cache_Versions $cache_versions,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Closure $transaction_support = null,
		?Closure $transaction_state = null,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$table = $wpdb->prefix . 'pwmlang_post_translations';
		parent::__construct( $wpdb, $table, 'post_id', array( $wpdb->posts, $wpdb->postmeta, $table ), 'post', $group_lock, $cache_versions, $uuid_generator, $mutation_checkpoint, $transaction_support, $transaction_state, $transaction, $publications );
	}

	public function insert_member( int $post_id, string $language, ?string $group_id = null ): string {
		return $this->require_group_id( $this->insert_member_with_outcome( $post_id, $language, $group_id ) );
	}

	public function insert_member_with_outcome( int $post_id, string $language, ?string $group_id = null ): Repository_Mutation {
		return $this->store->insert( $this->transaction, $post_id, $post_id, null, $language, $group_id, true );
	}

	public function insert_member_from_source_with_outcome( int $post_id, string $language, int $source_post_id ): Repository_Mutation {
		return $this->store->insert_from_source( $this->transaction, $post_id, $post_id, null, $language, $source_post_id );
	}

	public function replace_member( string $group_id, int $post_id, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return $this->replace_member_internal( $group_id, $post_id, $language, $replace_occupied, null );
	}

	public function replace_member_from_source( int $source_post_id, int $post_id, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return $this->replace_member_internal( $this->require_source_group_id( $source_post_id ), $post_id, $language, $replace_occupied, $source_post_id );
	}

	/** @param Closure(array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}): void|null $before_commit */
	public function change_language( int $post_id, string $language, ?Closure $before_commit = null ): Repository_Mutation {
		return $this->store->change_language( $this->transaction, $post_id, $post_id, null, $language, $before_commit );
	}

	private function replace_member_internal( string $group_id, int $post_id, string $language, bool $replace_occupied, ?int $source_post_id ): Repository_Mutation {
		return $this->store->replace( $this->transaction, $post_id, $post_id, null, $group_id, $language, $replace_occupied, $source_post_id, fn(): Repository_Mutation => $this->insert_member_with_outcome( $post_id, $language, null ) );
	}
}
