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
use PressWOW\MultiLanguage\Translations\{Term_Translations, Translation_Conflict, Translation_Map};
use Throwable;
use WP_Error;

final class Term_Translation_Mutation_Commands {

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Translations $translations,
		private Term_Translation_Repository $term_repository,
		private Term_Assignment_Coordinator $assignments,
		private Term_Language_Hooks $lifecycle,
		private Term_Assignment_Lock $locks
	) {}

	public function link( int $source_term_taxonomy_id, int $target_term_taxonomy_id, string $language, bool $confirmed = false ): Translation_Map|WP_Error {
		$records = $this->lifecycle->taxonomy_records( array( $source_term_taxonomy_id, $target_term_taxonomy_id ) );
		$source  = $records[ $source_term_taxonomy_id ] ?? null;
		$target  = $records[ $target_term_taxonomy_id ] ?? null;
		$invalid = match ( true ) {
			null === $source || null === $target                                        => $this->error( 'pwmlang_invalid_target_term', __( 'The target term is unavailable.', 'presswow-multilanguage' ), 404 ),
			$source[1] !== $target[1] || ! $this->types->is_linked_taxonomy( $source[1] ) => $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 ),
			! $this->lifecycle->accepts_write( $language )                              => $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 ),
			default                                                                     => null,
		};
		if ( null !== $invalid ) {
			return $invalid;
		}
		$msg = __( 'The term could not be linked to that translation group.', 'presswow-multilanguage' );
		return $this->run_locked(
			array( $source_term_taxonomy_id, $target_term_taxonomy_id ),
			function () use ( $source_term_taxonomy_id, $target_term_taxonomy_id, $target, $language, $confirmed ): Translation_Map|WP_Error {
				$error = $this->lifecycle->term_matches_language( $target[0], $language ) ? true : $this->assignments->can_change_term_language( $target_term_taxonomy_id, $language );
				return $error instanceof WP_Error ? $error : $this->translations->replace( $source_term_taxonomy_id, $target_term_taxonomy_id, $target[0], $target[1], $language, $confirmed );
			},
			array( 'pwmlang_term_link_conflict', $msg, 'pwmlang_term_link_failed', $msg ),
			true
		);
	}

	public function unlink( int $term_taxonomy_id ): Translation_Map|WP_Error {
		$invalid = $this->require_linked_term( $term_taxonomy_id );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}
		$msg = __( 'The term could not be removed from its translation group.', 'presswow-multilanguage' );
		return $this->run_locked( array( $term_taxonomy_id ), fn(): Translation_Map => $this->translations->unlink( $term_taxonomy_id ), array( 'pwmlang_term_unlink_conflict', $msg, 'pwmlang_term_unlink_failed', $msg ) );
	}

	public function change_language( int $term_taxonomy_id, string $language ): Translation_Map|WP_Error {
		$invalid = $this->require_linked_term( $term_taxonomy_id, $language );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}
		return $this->run_locked(
			array( $term_taxonomy_id ),
			function () use ( $term_taxonomy_id, $language ): Translation_Map|WP_Error {
				$error = $this->assignments->can_change_term_language( $term_taxonomy_id, $language );
				return $error instanceof WP_Error ? $error : $this->translations->change_language( $term_taxonomy_id, $language );
			},
			array( 'pwmlang_term_language_conflict', __( 'The term language conflicts with its translation group.', 'presswow-multilanguage' ), 'pwmlang_term_language_change_failed', __( 'The term language could not be changed.', 'presswow-multilanguage' ) )
		);
	}

	private function require_linked_term( int $term_taxonomy_id, ?string $language = null ): ?WP_Error {
		$row = $this->lifecycle->taxonomy_record( $term_taxonomy_id );
		if ( null === $row || ! $this->types->is_linked_taxonomy( $row[1] ) ) {
			return $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 );
		}
		return null !== $language && ! $this->lifecycle->accepts_write( $language )
		? $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 )
		: null;
	}

	/**
	 * @param array<int, int>                                   $seeds
	 * @param callable(): (Translation_Map|WP_Error)            $operation
	 * @param array{0: string, 1: string, 2: string, 3: string} $errors
	 */
	private function run_locked( array $seeds, callable $operation, array $errors, bool $allow_confirmation = false ): Translation_Map|WP_Error {
		$locks = $this->acquire_stable_group_authorization( $seeds );
		if ( $locks instanceof WP_Error ) {
			return $locks;
		}
		try {
			return $operation();
		} catch ( Translation_Conflict $error ) {
			return $this->error( $allow_confirmation && $error->requires_confirmation() ? 'pwmlang_term_replacement_confirmation_required' : $errors[0], $errors[1], 409 );
		} catch ( DomainException ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		} catch ( Throwable ) {
			return $this->error( $errors[2], $errors[3], 409 );
		} finally {
			$this->locks->release( $locks );
		}
	}

	/**
	 * @param array<int, int> $seeds
	 * @return array<int, string>|WP_Error
	 */
	private function acquire_stable_group_authorization( array $seeds ): array|WP_Error {
		$expected = $this->affected_members( $seeds );
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$locks = $this->locks->acquire( array_values( array_map( static fn( array $row ): string => Term_Assignment_Lock::term_key( $row[0] ), $this->lifecycle->taxonomy_records( $expected ) ) ) );
			if ( $locks instanceof WP_Error ) {
				return $locks;
			}
			$current = $this->affected_members( $seeds );
			if ( $current === $expected ) {
				$error = $this->lifecycle->authorize_term_edits( $current );
				if ( $error instanceof WP_Error ) {
					$this->locks->release( $locks );
					return $error;
				}
				return $locks;
			}
			$this->locks->release( $locks );
			$expected = $current;
		}
		return $this->error( 'pwmlang_term_group_changed', __( 'The term translation group changed while access was being checked. Please retry.', 'presswow-multilanguage' ), 409 );
	}

	/**
	 * @param array<int, int> $seeds
	 * @return array<int, int>
	 */
	private function affected_members( array $seeds ): array {
		$members = array_values( array_unique( array_filter( array_map( 'intval', $seeds ) ) ) );
		foreach ( $members as $tt_id ) {
			$membership = $this->term_repository->find_by_object( $tt_id );
			if ( null !== $membership ) {
				foreach ( $this->term_repository->find_group( (string) $membership['group_id'] ) as $row ) {
					$members[] = (int) $row['term_taxonomy_id'];
				}
			}
		}
		$members = array_values( array_unique( array_map( 'intval', $members ) ) );
		sort( $members, SORT_NUMERIC );
		return $members;
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
