<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use DomainException;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Term;

final class Translation_Visibility_Policy {

	public function __construct( private Content_Mode_Registry $types, private Language_Availability $languages, private Object_Language_Reader $post_languages, private Object_Language_Reader $term_languages, private Term_Identity_Reader $term_identities ) {}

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
		return $this->types->is_linked_post_type( (string) get_post_type( $post_id ) );
	}

	public function term_is_linked( int $term_taxonomy_id ): bool {
		return $this->types->is_linked_taxonomy( $this->term_from_taxonomy_id( $term_taxonomy_id )->taxonomy ?? '' );
	}

	public function post_is_integrated( int $post_id ): bool {
		return $this->types->is_integrated_post_type( (string) get_post_type( $post_id ) );
	}

	public function term_is_integrated( int $term_taxonomy_id ): bool {
		return $this->types->is_integrated_taxonomy( $this->term_from_taxonomy_id( $term_taxonomy_id )->taxonomy ?? '' );
	}

	public function post_is_visible( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post && null !== $this->types->post_mode( $post->post_type ) && ( ! $this->types->is_linked_post_type( $post->post_type ) || $this->languages->is_publicly_readable( $this->post_language( $post_id ) ) ) && $this->post_is_public_resource( $post_id );
	}

	public function term_is_visible( int $term_taxonomy_id ): bool {
		$term = $this->term_from_taxonomy_id( $term_taxonomy_id );
		return $term instanceof WP_Term && null !== $this->types->taxonomy_mode( $term->taxonomy ) && ( ! $this->types->is_linked_taxonomy( $term->taxonomy ) || $this->languages->is_publicly_readable( $this->term_language( $term->term_id ) ) ) && $this->term_is_readable( $term );
	}

	public function post_is_editor_accessible( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post && 'trash' !== $post->post_status && $this->types->is_linked_post_type( $post->post_type ) && current_user_can( 'edit_post', $post_id );
	}

	/** @param array<string, int> $map */
	public function can_edit_post_group( int $post_id, array $map ): bool {
		return $this->post_is_linked( $post_id ) && current_user_can( 'edit_post', $post_id ) && array_all( $map, static fn( int $id ): bool => current_user_can( 'edit_post', $id ) );
	}

	/** @param array<string, int> $map */
	public function can_edit_term_group( int $term_taxonomy_id, array $map ): bool {
		$term_ids = $this->term_is_linked( $term_taxonomy_id ) ? $this->term_identities->term_ids( array( $term_taxonomy_id, ...array_values( $map ) ) ) : array();
		return isset( $term_ids[ $term_taxonomy_id ] ) && array_all( $term_ids, static fn( int $id ): bool => current_user_can( 'edit_term', $id ) );
	}

	/** @param array<string, int> $map
	 * @return array<string, int> */
	public function public_post_ids( array $map ): array {
		_prime_post_caches( array_values( $map ), false, false );
		return $this->filter_public( $map, $this->post_is_public_resource( ... ) );
	}

	/** @param array<string, int> $map
	 * @return array<string, int> */
	public function public_term_taxonomy_ids( array $map ): array {
		$term_ids = $this->term_identities->term_ids( array_values( $map ) );
		return $this->filter_public( $map, fn( int $tt_id ): bool => isset( $term_ids[ $tt_id ] ) && $this->term_is_readable( $term_ids[ $tt_id ] ) );
	}

	/** @param array<string, int> $map
	 * @return array<string, int> */
	public function public_term_ids( array $map, string $taxonomy = '' ): array {
		_prime_term_caches( array_values( $map ), false );
		return $this->filter_public( $map, fn( int $id ): bool => $this->term_is_readable( $id, $taxonomy ) );
	}

	public function post_is_public_resource( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post && 'trash' !== $post->post_status && ( current_user_can( 'edit_post', $post_id ) || is_post_publicly_viewable( $post ) );
	}

	public function post_is_document_public( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof WP_Post && ( 'publish' === $post->post_status || ( 'attachment' === $post->post_type && 'inherit' === $post->post_status ) ) && is_post_publicly_viewable( $post );
	}

	public function term_is_document_public( WP_Term $term ): bool {
		$taxonomy = get_taxonomy( $term->taxonomy );
		return false !== $taxonomy && (bool) $taxonomy->publicly_queryable;
	}

	/** @param array<string, int>  $map
	 * @param callable(int): bool $predicate
	 * @return array<string, int> */
	private function filter_public( array $map, callable $predicate ): array {
		return array_filter( $map, fn( int $id, string $lang ): bool => $this->languages->is_publicly_readable( $this->canonical_language( $lang ) ) && $predicate( $id ), ARRAY_FILTER_USE_BOTH );
	}

	private function term_is_readable( WP_Term|int $term, string $taxonomy = '' ): bool {
		$term = is_int( $term ) ? ( 0 < $term ? ( '' === $taxonomy ? get_term( $term ) : get_term( $term, $taxonomy ) ) : null ) : $term;
		return $term instanceof WP_Term && ( current_user_can( 'edit_term', $term->term_id ) || $this->term_is_document_public( $term ) );
	}

	private function term_from_taxonomy_id( int $term_taxonomy_id ): ?WP_Term {
		$term_id = $this->term_identities->term_id( $term_taxonomy_id );
		$term    = 0 < $term_id ? get_term( $term_id ) : null;
		return $term instanceof WP_Term ? $term : null;
	}
}
