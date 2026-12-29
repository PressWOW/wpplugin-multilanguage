<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use WP_Post;
use wpdb;

final class Post_Reference_Remapper implements Post_Language_Remapper {

	private Reference_Resolution_Policy $references;
	private Post_Language_Reader $post_languages;

	public function __construct( private Post_Translations $translations, private wpdb $wpdb, private Content_Mode_Registry $modes, ?Reference_Resolution_Policy $references = null, ?Post_Language_Reader $post_languages = null ) {
		$availability         = $translations->availability();
		$this->references     = $references ?? new Reference_Resolution_Policy( array( $availability, 'canonical_code' ), array( $availability, 'is_registered_storage_readable' ) );
		$this->post_languages = $post_languages ?? new Post_Language_Reader( $wpdb );
	}

	public function remap_post( int $post_id, string $_old_language, string $new_language ): void {
		unset( $_old_language );
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			throw new RuntimeException( 'The post reference owner is unavailable.' );
		}
		$is_linked    = $this->modes->is_linked_post_type( $post->post_type );
		$remap_parent = $is_linked && 0 < $post->post_parent && ( 'attachment' === $post->post_type || is_post_type_hierarchical( $post->post_type ) );
		$thumbnail_id = $is_linked && $this->modes->is_linked_post_type( 'attachment' ) ? (int) get_post_meta( $post_id, '_thumbnail_id', true ) : 0;
		if ( ! $remap_parent && 1 > $thumbnail_id ) {
			return;
		}
		$mapped_parent    = $remap_parent ? $this->translations->get_translation( $post->post_parent, $new_language ) : null;
		$mapped_thumbnail = 0 < $thumbnail_id ? $this->translations->get_translation( $thumbnail_id, $new_language ) : null;
		$candidate_ids    = array_values( array_unique( array_filter( array( $remap_parent ? $post->post_parent : 0, $mapped_parent ?? 0, $thumbnail_id, $mapped_thumbnail ?? 0 ) ) ) );
		_prime_post_caches( $candidate_ids, false, false );
		$languages = $this->post_languages->languages( $candidate_ids );

		if ( $remap_parent ) {
			$is_attachment = 'attachment' === $post->post_type;
			$resolved      = $this->resolve_id( $is_attachment ? Reference_Kind::ATTACHMENT_PARENT : Reference_Kind::POST_PARENT, $post->post_parent, $mapped_parent, $new_language, $is_attachment ? (string) get_post_type( $post->post_parent ) : $post->post_type, $languages );
			if ( $resolved !== $post->post_parent ) {
				if ( false === $this->wpdb->update( $this->wpdb->posts, array( 'post_parent' => $resolved ), array( 'ID' => $post_id ), '%d', '%d' ) ) {
					throw new RuntimeException( 'The post parent could not be remapped.' );
				}
				clean_post_cache( $post_id );
			}
		}
		if ( 0 < $thumbnail_id ) {
			$resolved = $this->resolve_id( Reference_Kind::FEATURED_IMAGE, $thumbnail_id, $mapped_thumbnail, $new_language, 'attachment', $languages );
			if ( 0 === $resolved ) {
				if ( ! delete_post_meta( $post_id, '_thumbnail_id' ) && metadata_exists( 'post', $post_id, '_thumbnail_id' ) ) {
					throw new RuntimeException( 'The featured image could not be cleared.' );
				}
			} elseif ( $resolved !== $thumbnail_id && false === update_post_meta( $post_id, '_thumbnail_id', $resolved ) ) {
				throw new RuntimeException( 'The featured image could not be remapped.' );
			}
		}
	}

	/** @param array<int, string> $languages */
	private function resolve_id( Reference_Kind $kind, int $requested_id, ?int $mapped_id, string $target_language, string $required_type, array $languages ): int {
		return $this->references->resolve( $kind, $target_language, $this->candidate( $requested_id, $required_type, $languages[ $requested_id ] ?? '' ), null === $mapped_id ? null : $this->candidate( $mapped_id, $required_type, $languages[ $mapped_id ] ?? '' ), Reference_Failure_Mode::CLEAR )->object_id;
	}

	private function candidate( int $post_id, string $required_type, string $language ): Reference_Candidate {
		$post = get_post( $post_id );
		return $post instanceof WP_Post
		? new Reference_Candidate( $post_id, $language, 'trash' !== $post->post_status && $required_type === $post->post_type )
		: new Reference_Candidate( $post_id, '', false );
	}
}
