<?php
/**
 * Existing-post candidates for the Gutenberg translation sidebar.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Post;
use WP_Query;

/** Finds bounded, editable posts that can join one translation group. */
final readonly class Post_Link_Candidate_Search {

	private const PAGE_SIZE = 50;

	private const MAX_SCANNED = 200;

	private const MAX_RESULTS = 20;

	public function __construct(
		private Scoped_Context $context,
		private Language_Availability $languages,
		private Language_Catalog $catalog,
		private Flag_Registry $flags,
		private Post_Translations $translations
	) {}

	/**
	 * @return array<int,array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}>
	 */
	public function search( int $source_id, string $search ): array {
		$source = get_post( $source_id );
		$search = trim( $search );
		if ( ! $source instanceof WP_Post || '' === $search || 100 < strlen( $search ) ) {
			return array();
		}

		$source_map = $this->translations->get_map( $source_id );
		$excluded   = array_values( array_unique( array_merge( array( $source_id ), array_values( $source_map->translations() ) ) ) );

		return $this->context->with_all_languages(
			fn(): array => ctype_digit( $search )
				? $this->numeric_candidate( $source, (int) $search, $excluded, $source_map->group_id() )
				: $this->title_candidates( $source, $search, $excluded, $source_map->group_id() )
		);
	}

	/**
	 * @param array<int,int> $excluded
	 * @return array<int,array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}>
	 */
	private function numeric_candidate( WP_Post $source, int $post_id, array $excluded, ?string $source_group_id ): array {
		if ( 1 > $post_id || in_array( $post_id, $excluded, true ) ) {
			return array();
		}
		$query     = new WP_Query(
			array(
				'p'                   => $post_id,
				'post_type'           => $source->post_type,
				'post_status'         => $this->searchable_statuses(),
				'posts_per_page'      => 1,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		$candidate = $query->posts[0] ?? null;
		if ( ! $candidate instanceof WP_Post ) {
			return array();
		}
		$resource = $this->project( $candidate, $source_group_id );

		return null === $resource ? array() : array( $resource );
	}

	/**
	 * @param array<int,int> $excluded
	 * @return array<int,array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}>
	 */
	private function title_candidates( WP_Post $source, string $search, array $excluded, ?string $source_group_id ): array {
		$results = array();
		$pages   = (int) ceil( self::MAX_SCANNED / self::PAGE_SIZE );
		for ( $page = 1; $page <= $pages; ++$page ) {
			$query = new WP_Query(
				array(
					's'                   => $search,
					'post_type'           => $source->post_type,
					'post_status'         => $this->searchable_statuses(),
					'post__not_in'        => $excluded,
					'posts_per_page'      => self::PAGE_SIZE,
					'paged'               => $page,
					'orderby'             => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
				)
			);
			foreach ( $query->posts as $candidate ) {
				if ( ! $candidate instanceof WP_Post ) {
					continue;
				}
				$resource = $this->project( $candidate, $source_group_id );
				if ( null !== $resource ) {
					$results[] = $resource;
				}
				if ( count( $results ) >= self::MAX_RESULTS ) {
					break;
				}
			}
			if ( count( $query->posts ) < self::PAGE_SIZE ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * @return array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}|null
	 */
	private function project( WP_Post $post, ?string $source_group_id ): ?array {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		$map = $this->translations->get_map( $post->ID );
		foreach ( $map->translations() as $member_id ) {
			if ( ! get_post( $member_id ) instanceof WP_Post || ! current_user_can( 'edit_post', $member_id ) ) {
				return null;
			}
		}

		$stored   = pwmlang_get_post_language( $post->ID );
		$code     = '';
		$language = null;
		if ( '' !== $stored && $this->languages->is_registered_storage_readable( $stored ) ) {
			$code     = $this->languages->canonical_code( $stored );
			$language = $this->catalog->get( $code );
		}

		return array(
			'id'             => $post->ID,
			'title'          => '' === trim( $post->post_title ) ? '(' . __( 'no title', 'presswow-multilanguage' ) . ')' : $post->post_title,
			'language'       => null === $language ? '' : $code,
			'language_name'  => null === $language ? '' : $language->native_name,
			'flag_url'       => null === $language ? '' : $this->flags->path( $language->flag ),
			'in_other_group' => null !== $map->group_id() && $map->group_id() !== $source_group_id,
		);
	}

	/** @return array<int,string> */
	private function searchable_statuses(): array {
		return array_values( array_diff( get_post_stati(), array( 'trash', 'auto-draft', 'inherit' ) ) );
	}
}
