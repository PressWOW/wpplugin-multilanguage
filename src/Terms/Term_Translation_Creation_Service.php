<?php
/**
 * Term-translation creation orchestration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use DomainException;
use PressWOW\MultiLanguage\Content\Reference\{Reference_Candidate, Reference_Failure_Mode, Reference_Kind, Reference_Outcome, Reference_Resolution_Policy};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Translations\{Term_Translations, Translation_Conflict};
use Throwable;
use WP_Error;
use WP_Taxonomy;
use WP_Term;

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
		$availability     = $translations->availability();
		$this->references = $references ?? new Reference_Resolution_Policy( array( $availability, 'canonical_code' ), array( $availability, 'is_registered_storage_readable' ) );
	}

	/** @return int|WP_Error Target term-taxonomy ID. */
	public function create( int $source_term_taxonomy_id, string $target_language ): int|WP_Error {
		$request = $this->authorize( $source_term_taxonomy_id, $target_language );
		if ( $request instanceof WP_Error ) {
			return $request;
		}
		list( $source_term_id, $source_taxonomy, $source_language, $same_language ) = $request;
		$locked = $this->locks->acquire( array( Term_Assignment_Lock::creation_key( $source_term_taxonomy_id, $target_language ), Term_Assignment_Lock::term_key( $source_term_id ) ) );
		if ( $locked instanceof WP_Error ) {
			return $locked;
		}
		$target_term_id = 0;
		try {
			if ( $same_language ) {
				return $source_term_taxonomy_id;
			}
			if ( $this->translations->get_map( $source_term_taxonomy_id )->is_empty() ) {
				$this->translations->attach( $source_term_taxonomy_id, $source_term_id, $source_taxonomy, $source_language );
			}
			$existing = $this->translations->get_translation( $source_term_taxonomy_id, $target_language );
			if ( null !== $existing ) {
				return $existing;
			}
			$source_term = get_term( $source_term_id, $source_taxonomy );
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
				return 'term_exists' === $result->get_error_code() ? ( $this->winner_after_create_collision( $source_term_taxonomy_id, $target_language ) ?? $result ) : $result;
			}
			$target_term_id          = (int) $result['term_id'];
			$target_term_taxonomy_id = (int) $result['term_taxonomy_id'];
			$this->translations->replace( $source_term_taxonomy_id, $target_term_taxonomy_id, $target_term_id, $source_term->taxonomy, $target_language, false );
			$this->synchronizer->copy_term( $source_term_taxonomy_id, $target_term_taxonomy_id, $source_term->taxonomy );
			$this->synchronizer->initialize_term_group( $target_term_taxonomy_id, $source_term->taxonomy );
		} catch ( Throwable $error ) {
			if ( 0 < $target_term_id && term_exists( $target_term_id, $source_taxonomy ) ) {
				wp_delete_term( $target_term_id, $source_taxonomy );
			}
			if ( $error instanceof Translation_Conflict ) {
				return $this->winner_after_create_collision( $source_term_taxonomy_id, $target_language )
				?? $this->error( 'pwmlang_term_translation_conflict', __( 'The term translation group changed.', 'presswow-multilanguage' ), 409 );
			}
			return $error instanceof DomainException
			? $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 )
			: $this->error( 'pwmlang_term_translation_creation_failed', __( 'The term translation could not be created.', 'presswow-multilanguage' ), 500 );
		} finally {
			$this->locks->release( $locked );
		}
		$records = $this->lifecycle->taxonomy_records( array( $source_term_taxonomy_id, $target_term_taxonomy_id ) );
		$src     = $records[ $source_term_taxonomy_id ] ?? null;
		$tgt     = $records[ $target_term_taxonomy_id ] ?? null;
		if ( null !== $src && null !== $tgt && $src[1] === $tgt[1] ) {
			$this->lifecycle->publish_action( 'pwmlang_translation_created', array( 'term', $src[0], $tgt[0], $target_language, $src[1] ), 'term-translation-created:' . ( ++self::$event_sequence ) );
		}
		return $target_term_taxonomy_id;
	}

	/** @return array{0: int, 1: string, 2: string, 3: bool}|WP_Error */
	private function authorize( int $source_term_taxonomy_id, string $target_language ): array|WP_Error {
		$source   = $this->lifecycle->taxonomy_record( $source_term_taxonomy_id );
		$taxonomy = null === $source ? false : get_taxonomy( $source[1] );
		$src_lang = null === $source ? '' : $this->lifecycle->canonical_language( $source[0] );
		return match ( true ) {
			null === $source                                                                           => $this->error( 'pwmlang_invalid_source_term', __( 'The source term is unavailable.', 'presswow-multilanguage' ), 404 ),
			! $taxonomy instanceof WP_Taxonomy                                                         => $this->error( 'pwmlang_invalid_taxonomy', __( 'The source taxonomy is unavailable.', 'presswow-multilanguage' ), 404 ),
			! $this->types->is_linked_taxonomy( $source[1] )                                           => $this->error( 'pwmlang_taxonomy_not_enabled', __( 'The taxonomy is not enabled for multilingual terms.', 'presswow-multilanguage' ), 409 ),
			! current_user_can( $taxonomy->cap->manage_terms ) || ! current_user_can( $taxonomy->cap->edit_terms ) => $this->error( 'pwmlang_cannot_create_term_translation', __( 'You are not allowed to create term translations.', 'presswow-multilanguage' ), 403 ),
			! $this->lifecycle->accepts_write( $target_language )                                      => $this->error( 'pwmlang_invalid_target_language', __( 'The target language is unavailable.', 'presswow-multilanguage' ), 400 ),
			'' === $src_lang || ! $this->lifecycle->accepts_write( $src_lang )                         => $this->error( 'pwmlang_source_language_missing', __( 'The source term has no language.', 'presswow-multilanguage' ), 409 ),
			default                                                                                    => array( $source[0], $source[1], $src_lang, $this->lifecycle->codes_match( $src_lang, $target_language ) ),
		};
	}

	private function mapped_parent( WP_Term $source, string $language ): int {
		if ( 1 > $source->parent ) {
			return 0;
		}
		$source_tt  = $this->lifecycle->taxonomy_id( $source->parent, $source->taxonomy );
		$target_tt  = 0 < $source_tt ? $this->translations->get_translation( $source_tt, $language ) : null;
		$records    = $this->lifecycle->taxonomy_records( array_filter( array( $source_tt, $target_tt ?? 0 ) ) );
		$src        = $records[ $source_tt ] ?? null;
		$tgt        = null === $target_tt ? null : ( $records[ $target_tt ] ?? null );
		$resolution = $this->references->resolve( Reference_Kind::TERM_PARENT, $language, new Reference_Candidate( $source->parent, null === $src ? '' : $this->lifecycle->language( $src[0] ), null !== $src ), null === $tgt ? null : new Reference_Candidate( $tgt[0], $this->lifecycle->language( $tgt[0] ), true ), Reference_Failure_Mode::CLEAR );
		return in_array( $resolution->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true ) ? $resolution->object_id() : 0;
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

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
