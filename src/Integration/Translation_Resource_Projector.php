<?php
/**
 * Translation resource projection from already-loaded maps.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use WP_Post;
use WP_Term;

/** Converts loaded translation maps to public or editor REST resources without loading memberships. */
final class Translation_Resource_Projector {

	public function __construct(
		private Translation_Visibility_Policy $visibility,
		private Link_Resolver $links,
		private Term_Identity_Reader $term_identities
	) {}

	/**
	 * @param array<string, int> $map Language-to-post-ID map.
	 * @return array<int, array{language: string, id: int, url: string}>
	 */
	public function public_posts( array $map ): array {
		$resources = array();
		foreach ( $this->visibility->public_post_ids( $map ) as $language => $post_id ) {
			$url = $this->links->exact_post_url( $post_id, $language );
			if ( '' !== $url ) {
				$resources[] = array(
					'language' => $language,
					'id'       => $post_id,
					'url'      => $url,
				);
			}
		}

		return $resources;
	}

	/**
	 * @param array<string, int> $map Language-to-post-ID map.
	 * @param array<int, array<string, mixed>>|null $members Preprojected editor members.
	 * @return array<int, array{language: string, id: int, url: string}>
	 */
	public function editor_posts( int $post_id, array $map, ?array $members = null ): array {
		$resources = array();
		foreach ( $members ?? $this->editor_post_members( $post_id, $map ) as $member ) {
			if ( ! Translation_Member_State::discloses_object( $member['state'] ) ) {
				continue;
			}
			$resources[] = array(
				'language' => $member['language'],
				'id'       => $member['id'],
				'url'      => $member['url'],
			);
		}

		return $resources;
	}

	/**
	 * @param array<string, int> $map Language-to-post-ID map.
	 * @return array<int, array<string, mixed>>
	 */
	public function editor_post_members( int $post_id, array $map ): array {
		if ( ! $this->visibility->post_is_editor_accessible( $post_id ) ) {
			return array();
		}
		$current = $this->visibility->post_language( $post_id );
		if ( '' !== $current && ! isset( $map[ $current ] ) ) {
			$map = array( $current => $post_id ) + $map;
		}
		_prime_post_caches( array_values( $map ), false, false );
		$public  = $this->visibility->public_post_ids( $map );
		$members = array();
		foreach ( $map as $language => $member_id ) {
			$post     = get_post( $member_id );
			$exists   = $post instanceof WP_Post;
			$editable = $exists && current_user_can( 'edit_post', $member_id );
			$state    = Translation_Member_State::project(
				$exists,
				$exists && 'trash' === $post->post_status,
				$editable,
				isset( $public[ $language ] )
			);
			$member   = array(
				'language' => $language,
				'state'    => $state,
			);
			if ( Translation_Member_State::discloses_object( $state ) ) {
				$url      = $this->links->exact_post_url( $member_id, $language );
				$edit_url = $editable ? get_edit_post_link( $member_id, 'raw' ) : false;
				$member  += array(
					'id'       => $member_id,
					'url'      => $url,
					'editable' => $editable && is_string( $edit_url ) && '' !== $edit_url,
					'edit_url' => is_string( $edit_url ) && '' !== $edit_url ? $edit_url : null,
				);
			}
			$members[] = $member;
		}

		return $members;
	}

	public function post_member_state( int $post_id ): string {
		$post = get_post( $post_id );

		return Translation_Member_State::project(
			$post instanceof WP_Post,
			$post instanceof WP_Post && 'trash' === $post->post_status,
			$post instanceof WP_Post && current_user_can( 'edit_post', $post_id ),
			$post instanceof WP_Post && $this->visibility->post_is_public_resource( $post_id )
		);
	}

	/**
	 * @param array<string, int> $map Language-to-public-term-ID map.
	 * @return array<int, array{language: string, id: int, url: string}>
	 */
	public function public_terms( array $map, string $taxonomy = '' ): array {
		$resources = array();
		foreach ( $this->visibility->public_term_ids( $map, $taxonomy ) as $language => $term_id ) {
			$term = '' === $taxonomy ? get_term( $term_id ) : get_term( $term_id, $taxonomy );
			if ( ! $term instanceof WP_Term ) {
				continue;
			}
			$url = $this->links->exact_term_url( $term, '', $language );
			if ( '' !== $url ) {
				$resources[] = array(
					'language' => $language,
					'id'       => $term_id,
					'url'      => $url,
				);
			}
		}

		return $resources;
	}

	/**
	 * @param array<string, int> $map Language-to-term-taxonomy-ID map.
	 * @return array<string, int>
	 */
	public function public_term_ids_from_taxonomy_map( array $map ): array {
		$map      = $this->visibility->public_term_taxonomy_ids( $map );
		$term_ids = $this->term_identities->term_ids( array_values( $map ) );
		$result   = array();
		foreach ( $map as $language => $term_taxonomy_id ) {
			if ( isset( $term_ids[ $term_taxonomy_id ] ) ) {
				$result[ $language ] = $term_ids[ $term_taxonomy_id ];
			}
		}

		return $result;
	}

	/**
	 * @param array<string, int> $map Language-to-term-taxonomy-ID map.
	 * @return array<int, array{language: string, id: int, url: string}>
	 */
	public function public_terms_from_taxonomy_map( array $map, string $taxonomy = '' ): array {
		return $this->public_terms( $this->public_term_ids_from_taxonomy_map( $map ), $taxonomy );
	}
}
