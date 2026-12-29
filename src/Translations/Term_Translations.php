<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Repository_Mutation;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use wpdb;

/** Capability-neutral, taxonomy-bound term translation-group operations and lifecycle publication. */
final class Term_Translations extends Abstract_Translation_Service {

	public function __construct( private Term_Translation_Repository $repository, Language_Catalog $languages, Language_Availability $availability, Cache_Versions $cache_versions, wpdb $wpdb, ?Language_Mutation_Barrier $barrier = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null ) {
		parent::__construct( $repository, $languages, $availability, $cache_versions, $wpdb, 'term', array(), $barrier, $transaction, $publications );
	}

	public function register_hooks(): void {
		add_action( 'delete_term', array( $this, 'delete_term' ), 10, 4 );
	}

	public function attach( int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, ?int $source_term_taxonomy_id = null ): Translation_Map {
		return $this->with_barrier(
			fn(): Translation_Map => $this->attach_object(
				$term_taxonomy_id,
				$language,
				$source_term_taxonomy_id,
				fn(): Repository_Mutation => null === $source_term_taxonomy_id ? $this->repository->insert_member_with_outcome( $term_taxonomy_id, $term_id, $taxonomy, $language, null ) : $this->repository->insert_member_from_source_with_outcome( $term_taxonomy_id, $term_id, $taxonomy, $language, $source_term_taxonomy_id ),
				$taxonomy,
				fn(): Translation_Map => $this->replace( (int) $source_term_taxonomy_id, $term_taxonomy_id, $term_id, $taxonomy, $language )
			)
		);
	}

	public function replace( int $source_term_taxonomy_id, int $term_taxonomy_id, int $term_id, string $taxonomy, string $language, bool $confirmed = false ): Translation_Map {
		return $this->with_barrier(
			function () use ( $source_term_taxonomy_id, $term_taxonomy_id, $term_id, $taxonomy, $language, $confirmed ): Translation_Map {
				$this->assert_language( $language );
				$occupied = $this->assert_source_group( $source_term_taxonomy_id, $language, $taxonomy, false )->get( $language );
				if ( null !== $occupied && $term_taxonomy_id !== $occupied && ! $confirmed ) {
					throw new Translation_Conflict( 'The translation group already contains that language.', true );
				}
				$this->run_mutation( fn(): Repository_Mutation => $this->repository->replace_member_from_source( $source_term_taxonomy_id, $term_taxonomy_id, $term_id, $taxonomy, $language, $confirmed ), 'The term could not replace the requested translation membership.', true );
				return $this->get_map( $term_taxonomy_id );
			}
		);
	}

	public function unlink( int $term_taxonomy_id ): Translation_Map {
		return $this->with_barrier( fn(): Translation_Map => $this->unlink_object( $term_taxonomy_id ) );
	}

	public function change_language( int $term_taxonomy_id, string $language ): Translation_Map {
		return $this->with_barrier(
			fn(): Translation_Map => $this->execute_language_change( $term_taxonomy_id, $language, fn(): Repository_Mutation => $this->repository->change_language( $term_taxonomy_id, $language ) )->map
		);
	}

	public function delete_term( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '', mixed $term = null ): void {
		unset( $term_id, $taxonomy, $term );
		$this->handle_object_deleted( $term_taxonomy_id );
	}
}
