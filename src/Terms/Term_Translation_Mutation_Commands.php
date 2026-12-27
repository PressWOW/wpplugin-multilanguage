<?php
/**
 * Term-translation group mutation commands.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use DomainException;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use PressWOW\MultiLanguage\Translations\Translation_Map;
use Throwable;
use WP_Error;
use WP_Taxonomy;

/** Owns link, unlink, and language-change commands under stable group authorization locks. */
final class Term_Translation_Mutation_Commands {

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Translations $translations,
		private Term_Translation_Repository $term_repository,
		private Term_Assignment_Coordinator $assignments,
		private Term_Language_Hooks $lifecycle,
		private Term_Assignment_Lock $locks
	) {}

	public function link(
		int $source_term_taxonomy_id,
		int $target_term_taxonomy_id,
		string $language,
		bool $confirmed = false
	): Translation_Map|WP_Error {
		$source = $this->lifecycle->taxonomy_record( $source_term_taxonomy_id );
		$target = $this->lifecycle->taxonomy_record( $target_term_taxonomy_id );
		if ( null === $source || null === $target ) {
			return $this->error( 'pwmlang_invalid_target_term', __( 'The target term is unavailable.', 'presswow-multilanguage' ), 404 );
		}
		if ( $source['taxonomy'] !== $target['taxonomy'] || ! $this->types->is_linked_taxonomy( $source['taxonomy'] ) ) {
			return $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 );
		}
		if ( ! $this->lifecycle->accepts_write( $language ) ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		}
		$locks = $this->acquire_stable_group_authorization( array( $source_term_taxonomy_id, $target_term_taxonomy_id ) );
		if ( $locks instanceof WP_Error ) {
			return $locks;
		}
		try {
			if ( ! $this->lifecycle->codes_match( $language, $this->lifecycle->language( $target['term_id'] ) ) ) {
				$error = $this->assignments->can_change_term_language( $target_term_taxonomy_id, $language );
				if ( $error instanceof WP_Error ) {
					return $error;
				}
			}

			return $this->translations->replace(
				$source_term_taxonomy_id,
				$target_term_taxonomy_id,
				$target['term_id'],
				$target['taxonomy'],
				$language,
				$confirmed
			);
		} catch ( Translation_Conflict $error ) {
			return $this->error(
				$error->requires_confirmation() ? 'pwmlang_term_replacement_confirmation_required' : 'pwmlang_term_link_conflict',
				__( 'The term could not be linked to that translation group.', 'presswow-multilanguage' ),
				409
			);
		} catch ( DomainException ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_term_link_failed', __( 'The term could not be linked to that translation group.', 'presswow-multilanguage' ), 409 );
		} finally {
			$this->locks->release( $locks );
		}
	}

	public function unlink( int $term_taxonomy_id ): Translation_Map|WP_Error {
		$row = $this->lifecycle->taxonomy_record( $term_taxonomy_id );
		if ( null === $row || ! $this->types->is_linked_taxonomy( $row['taxonomy'] ) ) {
			return $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 );
		}
		$locks = $this->acquire_stable_group_authorization( array( $term_taxonomy_id ) );
		if ( $locks instanceof WP_Error ) {
			return $locks;
		}
		try {
			return $this->translations->unlink( $term_taxonomy_id );
		} catch ( Translation_Conflict ) {
			return $this->error( 'pwmlang_term_unlink_conflict', __( 'The term could not be removed from its translation group.', 'presswow-multilanguage' ), 409 );
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_term_unlink_failed', __( 'The term could not be removed from its translation group.', 'presswow-multilanguage' ), 409 );
		} finally {
			$this->locks->release( $locks );
		}
	}

	public function change_language( int $term_taxonomy_id, string $language ): Translation_Map|WP_Error {
		$row = $this->lifecycle->taxonomy_record( $term_taxonomy_id );
		if ( null === $row || ! $this->types->is_linked_taxonomy( $row['taxonomy'] ) ) {
			return $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 );
		}
		if ( ! $this->lifecycle->accepts_write( $language ) ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		}
		$locks = $this->acquire_stable_group_authorization( array( $term_taxonomy_id ) );
		if ( $locks instanceof WP_Error ) {
			return $locks;
		}
		try {
			$error = $this->assignments->can_change_term_language( $term_taxonomy_id, $language );
			if ( $error instanceof WP_Error ) {
				return $error;
			}

			return $this->translations->change_language( $term_taxonomy_id, $language );
		} catch ( Translation_Conflict ) {
			return $this->error( 'pwmlang_term_language_conflict', __( 'The term language conflicts with its translation group.', 'presswow-multilanguage' ), 409 );
		} catch ( DomainException ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		} catch ( Throwable ) {
			return $this->error( 'pwmlang_term_language_change_failed', __( 'The term language could not be changed.', 'presswow-multilanguage' ), 409 );
		} finally {
			$this->locks->release( $locks );
		}
	}

	/**
	 * Lock every current group member before checking per-term capabilities.
	 *
	 * @param array<int, int> $seed_term_taxonomy_ids Terms whose groups are affected.
	 * @return array<int, string>|WP_Error Acquired lock keys.
	 */
	private function acquire_stable_group_authorization( array $seed_term_taxonomy_ids ): array|WP_Error {
		$expected = $this->affected_members( $seed_term_taxonomy_ids );
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$locks = $this->acquire_member_locks( $expected );
			if ( $locks instanceof WP_Error ) {
				return $locks;
			}
			$current = $this->affected_members( $seed_term_taxonomy_ids );
			if ( $current === $expected ) {
				$error = $this->require_edit_capabilities( $current );
				if ( $error instanceof WP_Error ) {
					$this->locks->release( $locks );
					return $error;
				}

				return $locks;
			}
			$this->locks->release( $locks );
			$expected = $current;
		}

		return new WP_Error(
			'pwmlang_term_group_changed',
			__( 'The term translation group changed while access was being checked. Please retry.', 'presswow-multilanguage' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * @param array<int, int> $term_taxonomy_ids Term-taxonomy IDs.
	 * @return array<int, string>|WP_Error
	 */
	private function acquire_member_locks( array $term_taxonomy_ids ): array|WP_Error {
		$keys = array();
		foreach ( array_values( array_unique( array_map( 'intval', $term_taxonomy_ids ) ) ) as $term_taxonomy_id ) {
			$row = $this->lifecycle->taxonomy_record( $term_taxonomy_id );
			if ( null !== $row ) {
				$keys[] = Term_Assignment_Lock::term_key( $row['term_id'] );
			}
		}

		return $this->locks->acquire( $keys );
	}

	/**
	 * @param array<int, int> $seed_term_taxonomy_ids Seed term-taxonomy IDs.
	 * @return array<int, int>
	 */
	private function affected_members( array $seed_term_taxonomy_ids ): array {
		$members = array_values( array_unique( array_filter( array_map( 'intval', $seed_term_taxonomy_ids ) ) ) );
		foreach ( $members as $term_taxonomy_id ) {
			$membership = $this->term_repository->find_by_object( $term_taxonomy_id );
			if ( null === $membership ) {
				continue;
			}
			foreach ( $this->term_repository->find_group( (string) $membership['group_id'] ) as $row ) {
				$members[] = (int) $row['term_taxonomy_id'];
			}
		}
		$members = array_values( array_unique( array_map( 'intval', $members ) ) );
		sort( $members, SORT_NUMERIC );

		return $members;
	}

	/** @param array<int, int> $term_taxonomy_ids */
	private function require_edit_capabilities( array $term_taxonomy_ids ): true|WP_Error {
		foreach ( $term_taxonomy_ids as $term_taxonomy_id ) {
			$row      = $this->lifecycle->taxonomy_record( $term_taxonomy_id );
			$taxonomy = null === $row ? false : get_taxonomy( $row['taxonomy'] );
			if ( null === $row || ! $taxonomy instanceof WP_Taxonomy || ! current_user_can( $taxonomy->cap->edit_terms, $row['term_id'] ) ) {
				return $this->error( 'pwmlang_cannot_edit_affected_term', __( 'You are not allowed to edit every affected term.', 'presswow-multilanguage' ), 403 );
			}
		}

		return true;
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
