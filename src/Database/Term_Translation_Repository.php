<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use Closure;
use wpdb;

final class Term_Translation_Repository extends Abstract_Translation_Repository {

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
		$table = $wpdb->prefix . 'pwmlang_term_translations';
		parent::__construct( $wpdb, $table, 'term_taxonomy_id', array( $wpdb->terms, $wpdb->term_taxonomy, $table ), 'term', $group_lock, $cache_versions, $uuid_generator, $mutation_checkpoint, $transaction_support, $transaction_state, $transaction, $publications );
	}

	public function insert_member( int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, ?string $group_id = null ): string {
		return $this->require_group_id( $this->insert_member_with_outcome( $term_taxonomy_id, $term_id, $taxonomy, $language, $group_id ) );
	}

	public function insert_member_with_outcome( int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, ?string $group_id = null ): Repository_Mutation {
		return $this->store->insert( $this->transaction, $term_taxonomy_id, $term_id, $taxonomy, $language, $group_id, true );
	}

	public function insert_member_from_source_with_outcome( int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, int $source_term_taxonomy_id ): Repository_Mutation {
		return $this->store->insert_from_source( $this->transaction, $term_taxonomy_id, $term_id, $taxonomy, $language, $source_term_taxonomy_id );
	}

	public function replace_member( string $group_id, int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return $this->replace_member_internal( $group_id, $term_taxonomy_id, $term_id, $taxonomy, $language, $replace_occupied, null );
	}

	public function replace_member_from_source( int $source_term_taxonomy_id, int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, bool $replace_occupied = true ): Repository_Mutation {
		return $this->replace_member_internal( $this->require_source_group_id( $source_term_taxonomy_id ), $term_taxonomy_id, $term_id, $taxonomy, $language, $replace_occupied, $source_term_taxonomy_id );
	}

	public function change_language( int $term_taxonomy_id, string $language ): Repository_Mutation {
		$row = $this->find_by_object( $term_taxonomy_id ) ?? $this->store->read_object_or_fail( $term_taxonomy_id );
		return $this->store->change_language( $this->transaction, $term_taxonomy_id, (int) $row['term_id'], (string) $row['taxonomy'], $language );
	}

	private function replace_member_internal( string $group_id, int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, bool $replace_occupied, ?int $source_term_taxonomy_id ): Repository_Mutation {
		return $this->store->replace( $this->transaction, $term_taxonomy_id, $term_id, $taxonomy, $group_id, $language, $replace_occupied, $source_term_taxonomy_id, fn(): Repository_Mutation => $this->insert_member_with_outcome( $term_taxonomy_id, $term_id, $taxonomy, $language, null ) );
	}
}
