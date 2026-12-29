<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Post;
use WP_Query;
use wpdb;

/** Finds bounded, editable posts that can join one translation group. */
final readonly class Post_Link_Candidate_Search {

	private const PAGE_SIZE   = 50;
	private const MAX_SCANNED = 200;
	private const MAX_RESULTS = 20;

	public function __construct( private Scoped_Context $context, private Language_Availability $languages, private Language_Catalog $catalog, private Flag_Registry $flags, private Post_Translations $translations, private ?Translation_Group_Read_Model $read_model = null, private ?Post_Language_Reader $post_languages = null ) {}

	/** @return array<int,array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}> */
	public function search( int $source_id, string $search ): array {
		$source = get_post( $source_id );
		$search = trim( $search );
		if ( ! $source instanceof WP_Post || '' === $search || 100 < strlen( $search ) ) {
			return array();
		}
		$excluded = array_values( array_unique( array_merge( array( $source_id ), array_values( $this->translations->get_map( $source_id )->translations() ) ) ) );
		$is_id    = ctype_digit( $search );
		if ( $is_id && ( 1 > (int) $search || in_array( (int) $search, $excluded, true ) ) ) {
			return array();
		}
		$limit = $is_id ? 1 : self::MAX_RESULTS;
		$pages = $is_id ? 1 : (int) ceil( self::MAX_SCANNED / self::PAGE_SIZE );
		$args  = array(
			'post_type'           => $source->post_type,
			'post_status'         => array_values( array_diff( get_post_stati(), array( 'trash', 'auto-draft', 'inherit' ) ) ),
			'posts_per_page'      => $is_id ? 1 : self::PAGE_SIZE,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		) + ( $is_id ? array( 'p' => (int) $search ) : array(
			's'            => $search,
			'post__not_in' => $excluded,
			'orderby'      => 'title ID',
			'order'        => 'ASC',
		) );

		return $this->context->with_all_languages(
			function () use ( $args, $limit, $pages ): array {
				$results = array();
				for ( $page = 1; $page <= $pages; ++$page ) {
					if ( 1 < $page ) {
						$args['paged'] = $page;
					}
					$posts   = ( new WP_Query( $args ) )->posts;
					$results = array_merge( $results, $this->project_batch( $posts, $limit - count( $results ) ) );
					if ( count( $results ) >= $limit || count( $posts ) < $args['posts_per_page'] ) {
						break;
					}
				}
				return $results;
			}
		);
	}

	/**
	 * @param array<int, mixed> $posts
	 * @return array<int,array{id:int,title:string,language:string,language_name:string,flag_url:string,in_other_group:bool}>
	 */
	private function project_batch( array $posts, int $limit ): array {
		$editable = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
				$editable[ $post->ID ] = $post;
			}
		}
		if ( array() === $editable ) {
			return array();
		}
		/** @var wpdb $wpdb */
		global $wpdb;
		$ids            = array_keys( $editable );
		$maps           = ( $this->read_model ?? new Translation_Group_Read_Model( $wpdb, $this->languages ) )->post_translation_maps( $ids );
		$extra          = array_unique( array_diff( array_merge( array(), ...array_values( array_map( 'array_values', $maps ) ) ), $ids ) );
		$editable_extra = array();
		if ( array() !== $extra ) {
			_prime_post_caches( array_values( $extra ), false, false );
			$editable_extra = array_flip( array_filter( $extra, static fn( int $id ): bool => get_post( $id ) instanceof WP_Post && current_user_can( 'edit_post', $id ) ) );
		}
		$stored_languages = ( $this->post_languages ?? new Post_Language_Reader( $wpdb ) )->languages( $ids );
		$results          = array();
		foreach ( $editable as $post_id => $post ) {
			$member_map = $maps[ $post_id ] ?? array();
			foreach ( $member_map as $member_id ) {
				if ( ! isset( $editable[ $member_id ] ) && ! isset( $editable_extra[ $member_id ] ) ) {
					continue 2;
				}
			}
			$stored    = $stored_languages[ $post_id ] ?? '';
			$code      = '' !== $stored && $this->languages->is_registered_storage_readable( $stored ) ? $this->languages->canonical_code( $stored ) : '';
			$language  = '' !== $code ? $this->catalog->get( $code ) : null;
			$results[] = array(
				'id'             => $post_id,
				'title'          => '' === trim( $post->post_title ) ? '(' . __( 'no title', 'presswow-multilanguage' ) . ')' : $post->post_title,
				'language'       => null === $language ? '' : $code,
				'language_name'  => null === $language ? '' : $language->native_name,
				'flag_url'       => null === $language ? '' : $this->flags->path( $language->flag ),
				'in_other_group' => array() !== $member_map,
			);
			if ( count( $results ) >= $limit ) {
				break;
			}
		}
		return $results;
	}
}
