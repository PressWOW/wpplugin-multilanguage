<?php
/**
 * Translation visibility and editability decisions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use DomainException;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Term;

/** Owns mode, visibility, and whole-group capability policy without issuing SQL. */
final class Translation_Visibility_Policy {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Availability $languages,
		private Post_Language_Reader $post_languages,
		private Term_Language_Reader $term_languages,
		private Term_Identity_Reader $term_identities
	) {}

	public function canonical_language( string $language ): string {
		try {
			return $this->languages->canonical_code( $language );
		} catch ( DomainException ) {
			return '';
		}
	}

	public function post_language( int $post_id ): string {
		return $this->canonical_language( $this->post_languages->language( $post_id ) );
	}

	public function term_language( int $term_id ): string {
		return $this->canonical_language( $this->term_languages->language( $term_id ) );
	}

	public function post_is_linked( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type );
	}

	public function term_is_linked( int $term_taxonomy_id ): bool {
		$term = $this->term_from_taxonomy_id( $term_taxonomy_id );

		return $term instanceof WP_Term && $this->types->is_linked_taxonomy( $term->taxonomy );
	}

	public function post_is_integrated( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof WP_Post && $this->types->is_integrated_post_type( $post->post_type );
	}

	public function term_is_integrated( int $term_taxonomy_id ): bool {
		$term = $this->term_from_taxonomy_id( $term_taxonomy_id );

		return $term instanceof WP_Term && $this->types->is_integrated_taxonomy( $term->taxonomy );
	}

	public function post_is_visible( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status || null === $this->types->post_mode( $post->post_type ) ) {
			return false;
		}
		if ( $this->types->is_linked_post_type( $post->post_type ) && ! $this->language_is_public( $this->post_languages->language( $post_id ) ) ) {
			return false;
		}

		return current_user_can( 'edit_post', $post_id ) || is_post_publicly_viewable( $post );
	}

	public function term_is_visible( int $term_taxonomy_id ): bool {
		$term = $this->term_from_taxonomy_id( $term_taxonomy_id );
		if ( ! $term instanceof WP_Term || null === $this->types->taxonomy_mode( $term->taxonomy ) ) {
			return false;
		}
		if ( $this->types->is_linked_taxonomy( $term->taxonomy ) && ! $this->language_is_public( $this->term_languages->language( $term->term_id ) ) ) {
			return false;
		}
		$taxonomy = get_taxonomy( $term->taxonomy );

		return current_user_can( 'edit_term', $term->term_id )
		|| ( false !== $taxonomy && (bool) $taxonomy->publicly_queryable );
	}

	public function post_is_editor_accessible( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof WP_Post
		&& 'trash' !== $post->post_status
		&& $this->types->is_linked_post_type( $post->post_type )
		&& current_user_can( 'edit_post', $post_id );
	}

	/** @param array<string, int> $map */
	public function can_edit_post_group( int $post_id, array $map ): bool {
		if ( ! $this->post_is_linked( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		foreach ( $map as $member_id ) {
			if ( ! current_user_can( 'edit_post', $member_id ) ) {
				return false;
			}
		}

		return true;
	}

	/** @param array<string, int> $map Language-to-term-taxonomy-ID map. */
	public function can_edit_term_group( int $term_taxonomy_id, array $map ): bool {
		if ( ! $this->term_is_linked( $term_taxonomy_id ) ) {
			return false;
		}
		$term_ids = $this->term_identities->term_ids( array( $term_taxonomy_id, ...array_values( $map ) ) );
		if ( ! isset( $term_ids[ $term_taxonomy_id ] ) ) {
			return false;
		}
		foreach ( $term_ids as $term_id ) {
			if ( ! current_user_can( 'edit_term', $term_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, int> $map Language-to-post-ID map.
	 * @return array<string, int>
	 */
	public function public_post_ids( array $map ): array {
		_prime_post_caches( array_values( $map ), false, false );
		$visible = array();
		foreach ( $map as $language => $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post && 'trash' !== $post->post_status && $this->language_is_public( $language )
				&& ( current_user_can( 'edit_post', $post_id ) || is_post_publicly_viewable( $post ) ) ) {
				$visible[ $language ] = $post_id;
			}
		}

		return $visible;
	}

	/**
	 * @param array<string, int> $map Language-to-term-taxonomy-ID map.
	 * @return array<string, int>
	 */
	public function public_term_taxonomy_ids( array $map ): array {
		$term_ids = $this->term_identities->term_ids( array_values( $map ) );
		$visible  = array();
		foreach ( $map as $language => $term_taxonomy_id ) {
			$term_id = $term_ids[ $term_taxonomy_id ] ?? 0;
			$term    = 0 < $term_id ? get_term( $term_id ) : null;
			if ( ! $term instanceof WP_Term || ! $this->language_is_public( $language ) ) {
				continue;
			}
			$taxonomy = get_taxonomy( $term->taxonomy );
			if ( current_user_can( 'edit_term', $term_id ) || ( false !== $taxonomy && $taxonomy->publicly_queryable ) ) {
				$visible[ $language ] = $term_taxonomy_id;
			}
		}

		return $visible;
	}

	/**
	 * @param array<string, int> $map Language-to-public-term-ID map.
	 * @return array<string, int>
	 */
	public function public_term_ids( array $map, string $taxonomy = '' ): array {
		_prime_term_caches( array_values( $map ), false );
		$visible = array();
		foreach ( $map as $language => $term_id ) {
			$term = '' === $taxonomy ? get_term( $term_id ) : get_term( $term_id, $taxonomy );
			if ( ! $term instanceof WP_Term || ! $this->language_is_public( $language ) ) {
				continue;
			}
			$term_type = get_taxonomy( $term->taxonomy );
			if ( current_user_can( 'edit_term', $term_id ) || ( false !== $term_type && $term_type->publicly_queryable ) ) {
				$visible[ $language ] = $term_id;
			}
		}

		return $visible;
	}

	public function post_is_public_resource( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof WP_Post && 'trash' !== $post->post_status
		&& ( current_user_can( 'edit_post', $post_id ) || is_post_publicly_viewable( $post ) );
	}

	public function post_is_document_public( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( 'attachment' === $post->post_type && 'inherit' === $post->post_status ) {
			return is_post_publicly_viewable( $post );
		}

		return 'publish' === $post->post_status && is_post_publicly_viewable( $post );
	}

	public function term_is_document_public( WP_Term $term ): bool {
		$taxonomy = get_taxonomy( $term->taxonomy );

		return false !== $taxonomy && (bool) $taxonomy->publicly_queryable;
	}

	private function language_is_public( string $language ): bool {
		try {
			return $this->languages->is_publicly_readable( $this->languages->canonical_code( $language ) );
		} catch ( DomainException ) {
			return false;
		}
	}

	private function term_from_taxonomy_id( int $term_taxonomy_id ): ?WP_Term {
		$term_id = $this->term_identities->term_id( $term_taxonomy_id );
		$term    = 0 < $term_id ? get_term( $term_id ) : null;

		return $term instanceof WP_Term ? $term : null;
	}
}
