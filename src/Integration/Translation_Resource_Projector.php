<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use WP_Post;
use WP_Term;

final class Translation_Resource_Projector {

	public function __construct( private Translation_Visibility_Policy $visibility, private Link_Resolver $links, private Term_Identity_Reader $term_identities ) {}

	/** @param array<string, int> $map
	 * @return array<int, array<string, mixed>> */
	public function public_posts( array $map, bool $include_edit = false ): array {
		$out = array();
		foreach ( $this->visibility->public_post_ids( $map ) as $language => $id ) {
			$url = $this->links->exact_post_url( $id, $language );
			if ( '' !== $url ) {
				$editable = $include_edit && current_user_can( 'edit_post', $id );
				$out[]    = compact( 'language', 'id', 'url' ) + ( $include_edit ? $this->edit_fields( $editable, $editable ? get_edit_post_link( $id, 'raw' ) : false ) : array() );
			}
		}
		return $out;
	}

	/** @param array<string, int> $map
	 * @param array<int, array<string, mixed>>|null $members
	 * @return array<int, array<string, mixed>> */
	public function editor_posts( int $post_id, array $map, ?array $members = null, bool $include_edit = false ): array {
		return array_values(
			array_map(
				static function ( array $m ) use ( $include_edit ): array {
					$item = array(
						'language' => $m['language'],
						'id'       => $m['id'],
						'url'      => $m['url'],
					);
					if ( $include_edit ) {
						$item['editable'] = (bool) ( $m['editable'] ?? false );
						$item['edit_url'] = $m['edit_url'] ?? null;
					}
					return $item;
				},
				array_filter( $members ?? $this->editor_post_members( $post_id, $map ), static fn( array $m ): bool => Translation_Member_State::discloses_object( (string) $m['state'] ) )
			)
		);
	}

	/** @param array<string, int> $map
	 * @return array<int, array<string, mixed>> */
	public function editor_post_members( int $post_id, array $map ): array {
		if ( ! $this->visibility->post_is_editor_accessible( $post_id ) ) {
			return array();
		}
		$current = $this->visibility->post_language( $post_id );
		$map     = '' !== $current && ! isset( $map[ $current ] ) ? array( $current => $post_id ) + $map : $map;
		_prime_post_caches( array_values( $map ), false, false );
		$public  = $this->visibility->public_post_ids( $map );
		$members = array();
		foreach ( $map as $language => $id ) {
			$post      = get_post( $id );
			$editable  = $post instanceof WP_Post && current_user_can( 'edit_post', $id );
			$state     = Translation_Member_State::project( $post instanceof WP_Post, $post instanceof WP_Post && 'trash' === $post->post_status, $editable, isset( $public[ $language ] ) );
			$members[] = Translation_Member_State::discloses_object( $state )
			? array_merge(
				array(
					'language' => $language,
					'state'    => $state,
					'id'       => $id,
					'url'      => $this->links->exact_post_url( $id, $language ),
				),
				$this->edit_fields( $editable, $editable ? get_edit_post_link( $id, 'raw' ) : false )
			)
			: array(
				'language' => $language,
				'state'    => $state,
			);
		}
		return $members;
	}

	public function post_member_state( int $post_id ): string {
		$post = get_post( $post_id );
		return Translation_Member_State::project( $post instanceof WP_Post, $post instanceof WP_Post && 'trash' === $post->post_status, $post instanceof WP_Post && current_user_can( 'edit_post', $post_id ), $post instanceof WP_Post && $this->visibility->post_is_public_resource( $post_id ) );
	}

	/** @param array<string, int> $map
	 * @return array<int, array<string, mixed>> */
	public function public_terms( array $map, string $taxonomy = '', bool $include_edit = false ): array {
		$out = array();
		foreach ( $this->visibility->public_term_ids( $map, $taxonomy ) as $language => $id ) {
			$term = '' === $taxonomy ? get_term( $id ) : get_term( $id, $taxonomy );
			$url  = $term instanceof WP_Term ? $this->links->exact_term_url( $term, '', $language ) : '';
			if ( $term instanceof WP_Term && '' !== $url ) {
				$editable = $include_edit && current_user_can( 'edit_term', $id );
				$out[]    = compact( 'language', 'id', 'url' ) + ( $include_edit ? $this->edit_fields( $editable, $editable ? get_edit_term_link( $id, '' === $taxonomy ? $term->taxonomy : $taxonomy ) : false ) : array() );
			}
		}
		return $out;
	}

	/** @param array<string, int> $map
	 * @return array<string, int> */
	public function public_term_ids_from_taxonomy_map( array $map ): array {
		$map      = $this->visibility->public_term_taxonomy_ids( $map );
		$term_ids = $this->term_identities->term_ids( array_values( $map ) );
		return array_filter( array_map( static fn( int $tt_id ): int => $term_ids[ $tt_id ] ?? 0, $map ) );
	}

	/** @param array<string, int> $map
	 * @return array<int, array<string, mixed>> */
	public function public_terms_from_taxonomy_map( array $map, string $taxonomy = '', bool $include_edit = false ): array {
		return $this->public_terms( $this->public_term_ids_from_taxonomy_map( $map ), $taxonomy, $include_edit );
	}

	/** @return array{editable: bool, edit_url: ?string} */
	private function edit_fields( bool $editable, mixed $url ): array {
		$edit_url = $editable && is_string( $url ) && '' !== $url ? $url : null;
		$editable = null !== $edit_url;
		return compact( 'editable', 'edit_url' );
	}
}
