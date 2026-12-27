<?php
/**
 * Term-translation creation orchestration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use DomainException;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use Throwable;
use WP_Error;
use WP_Taxonomy;
use WP_Term;

/** Authorizes, locks, creates, cleans up, and publishes one term translation. */
final class Term_Translation_Creation_Service {

	private static int $event_sequence = 0;

	private Reference_Resolution_Policy $references;

	public function __construct(
		private Content_Mode_Registry $types,
		private Term_Translations $translations,
		private Sync_Engine $synchronizer,
		private Term_Language_Hooks $lifecycle,
		private Term_Assignment_Lock $locks,
		?Reference_Resolution_Policy $references = null
	) {
		$this->references = $references ?? new Reference_Resolution_Policy();
	}

	/** @return int|WP_Error Target term-taxonomy ID. */
	public function create( int $source_term_taxonomy_id, string $target_language ): int|WP_Error {
		$request = $this->authorize( $source_term_taxonomy_id, $target_language );
		if ( $request instanceof WP_Error ) {
			return $request;
		}
		$locked = $this->locks->acquire(
			array(
				Term_Assignment_Lock::creation_key( $source_term_taxonomy_id, $target_language ),
				Term_Assignment_Lock::term_key( $request['source']['term_id'] ),
			)
		);
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$target_term_id          = 0;
		$target_term_taxonomy_id = 0;
		try {
			if ( $request['same_language'] ) {
				return $source_term_taxonomy_id;
			}
			if ( $this->translations->get_map( $source_term_taxonomy_id )->is_empty() ) {
				$this->translations->attach(
					$source_term_taxonomy_id,
					$request['source']['term_id'],
					$request['source']['taxonomy'],
					$request['source_language']
				);
			}
			$existing = $this->translations->get_translation( $source_term_taxonomy_id, $target_language );
			if ( null !== $existing ) {
				return $existing;
			}
			$source_term = get_term( $request['source']['term_id'], $request['source']['taxonomy'] );
			if ( ! $source_term instanceof WP_Term ) {
				return $this->error( 'pwmlang_invalid_source_term', __( 'The source term is unavailable.', 'presswow-multilanguage' ), 404 );
			}
			$parent = $this->mapped_parent( $source_term, $target_language );
			$result = $this->lifecycle->with_language(
				$target_language,
				static fn(): array|WP_Error => wp_insert_term(
					$source_term->name,
					$source_term->taxonomy,
					array(
						'description'      => $source_term->description,
						'slug'             => $source_term->slug,
						'parent'           => $parent,
						'pwmlang_language' => $target_language,
					)
				)
			);
			if ( $result instanceof WP_Error ) {
				if ( 'term_exists' === $result->get_error_code() ) {
					$winner = $this->winner_after_create_collision( $source_term_taxonomy_id, $target_language );
					if ( null !== $winner ) {
						return $winner;
					}
				}
				return $result;
			}
			$target_term_id          = (int) $result['term_id'];
			$target_term_taxonomy_id = (int) $result['term_taxonomy_id'];
			$this->translations->replace(
				$source_term_taxonomy_id,
				$target_term_taxonomy_id,
				$target_term_id,
				$source_term->taxonomy,
				$target_language,
				false
			);
			$this->synchronizer->copy_term( $source_term_taxonomy_id, $target_term_taxonomy_id, $source_term->taxonomy );
			$this->synchronizer->initialize_term_group( $target_term_taxonomy_id, $source_term->taxonomy );
		} catch ( Translation_Conflict ) {
			$this->cleanup( $target_term_id, $request['source']['taxonomy'] );
			$existing = $this->winner_after_create_collision( $source_term_taxonomy_id, $target_language );

			return null !== $existing
			? $existing
			: $this->error( 'pwmlang_term_translation_conflict', __( 'The term translation group changed.', 'presswow-multilanguage' ), 409 );
		} catch ( DomainException ) {
			$this->cleanup( $target_term_id, $request['source']['taxonomy'] );
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		} catch ( Throwable ) {
			$this->cleanup( $target_term_id, $request['source']['taxonomy'] );
			return $this->error( 'pwmlang_term_translation_creation_failed', __( 'The term translation could not be created.', 'presswow-multilanguage' ), 500 );
		} finally {
			$this->locks->release( $locked );
		}

		$this->publish_created( $source_term_taxonomy_id, $target_term_taxonomy_id, $target_language );

		return $target_term_taxonomy_id;
	}

	/**
	 * @return array{
	 *     source: array{term_taxonomy_id: int, term_id: int, taxonomy: string, parent: int},
	 *     source_language: string,
	 *     target_language: string,
	 *     same_language: bool
	 * }|WP_Error
	 */
	private function authorize( int $source_term_taxonomy_id, string $target_language ): array|WP_Error {
		$source = $this->lifecycle->taxonomy_record( $source_term_taxonomy_id );
		if ( null === $source ) {
			return $this->error( 'pwmlang_invalid_source_term', __( 'The source term is unavailable.', 'presswow-multilanguage' ), 404 );
		}
		$taxonomy = get_taxonomy( $source['taxonomy'] );
		if ( ! $taxonomy instanceof WP_Taxonomy ) {
			return $this->error( 'pwmlang_invalid_taxonomy', __( 'The source taxonomy is unavailable.', 'presswow-multilanguage' ), 404 );
		}
		if ( ! $this->types->is_linked_taxonomy( $source['taxonomy'] ) ) {
			return $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 );
		}
		if ( ! current_user_can( $taxonomy->cap->manage_terms ) || ! current_user_can( $taxonomy->cap->edit_terms ) ) {
			return $this->error( 'pwmlang_cannot_create_term_translation', __( 'You are not allowed to create term translations.', 'presswow-multilanguage' ), 403 );
		}
		if ( ! $this->lifecycle->accepts_write( $target_language ) ) {
			return $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 );
		}
		$source_language = $this->lifecycle->language( $source['term_id'] );
		if ( '' !== $source_language ) {
			$source_language = $this->lifecycle->canonical_code( $source_language );
		}
		if ( '' === $source_language || ! $this->lifecycle->accepts_write( $source_language ) ) {
			return $this->error( 'pwmlang_source_language_missing', __( 'The source term has no language.', 'presswow-multilanguage' ), 409 );
		}

		return array(
			'source'          => $source,
			'source_language' => $source_language,
			'target_language' => $target_language,
			'same_language'   => $this->lifecycle->codes_match( $source_language, $target_language ),
		);
	}

	private function mapped_parent( WP_Term $source, string $language ): int {
		if ( 1 > $source->parent ) {
			return 0;
		}
		$source_parent_tt = $this->lifecycle->taxonomy_id( $source->parent, $source->taxonomy );
		$source_parent    = 0 < $source_parent_tt ? $this->lifecycle->taxonomy_record( $source_parent_tt ) : null;
		$target_parent_tt = 0 < $source_parent_tt ? $this->translations->get_translation( $source_parent_tt, $language ) : null;
		$target           = null === $target_parent_tt ? null : $this->lifecycle->taxonomy_record( $target_parent_tt );
		$resolution       = $this->references->resolve(
			Reference_Kind::TERM_PARENT,
			$language,
			new Reference_Candidate(
				$source->parent,
				null === $source_parent ? '' : $this->lifecycle->language( $source_parent['term_id'] ),
				null !== $source_parent
			),
			null === $target
			? null
			: new Reference_Candidate( $target['term_id'], $this->lifecycle->language( $target['term_id'] ), true ),
			Reference_Failure_Mode::CLEAR
		);

		return in_array( $resolution->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true )
		? $resolution->object_id()
		: 0;
	}

	private function winner_after_create_collision( int $source_term_taxonomy_id, string $language ): ?int {
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			try {
				$winner = $this->translations->get_translation( $source_term_taxonomy_id, $language );
			} catch ( Throwable ) {
				$winner = null;
			}
			if ( null !== $winner ) {
				return $winner;
			}
			usleep( 20000 );
		}

		return null;
	}

	private function cleanup( int $term_id, string $taxonomy ): void {
		if ( 0 < $term_id && term_exists( $term_id, $taxonomy ) ) {
			wp_delete_term( $term_id, $taxonomy );
		}
	}

	private function publish_created( int $source_id, int $target_id, string $language ): void {
		$source = $this->lifecycle->taxonomy_record( $source_id );
		$target = $this->lifecycle->taxonomy_record( $target_id );
		if ( null === $source || null === $target || $source['taxonomy'] !== $target['taxonomy'] ) {
			return;
		}
		$source_term_id = $source['term_id'];
		$target_term_id = $target['term_id'];
		$taxonomy       = $source['taxonomy'];
		$callback       = static function () use ( $source_term_id, $target_term_id, $language, $taxonomy ): void {
			try {
				/**
				 * Fires after a term translation is durably created.
				 *
				 * @param string $object_kind    Always `term`.
				 * @param int    $source_term_id Source term ID.
				 * @param int    $target_term_id Target term ID.
				 * @param string $language       Target language code.
				 * @param string $taxonomy       Taxonomy name.
				 */
				do_action( 'pwmlang_translation_created', 'term', $source_term_id, $target_term_id, $language, $taxonomy );
			} catch ( Throwable $error ) {
				try {
					/**
					 * Fires when a lifecycle observer throws after a durable mutation.
					 *
					 * @param string    $hook  Failed lifecycle hook.
					 * @param Throwable $error Observer failure.
					 */
					do_action( 'pwmlang_lifecycle_observer_failed', 'pwmlang_translation_created', $error );
				} catch ( Throwable ) {
					return;
				}
			}
		};
		++self::$event_sequence;
		$this->lifecycle->publish_after_commit( 'term-translation-created:' . self::$event_sequence, $callback );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
