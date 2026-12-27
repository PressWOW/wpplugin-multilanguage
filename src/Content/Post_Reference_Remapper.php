<?php
/**
 * Durable references affected by a post-language change.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use wpdb;

/** Remaps or clears post parents and featured images after a language change. */
final class Post_Reference_Remapper implements Post_Language_Remapper {

	private Reference_Resolution_Policy $references;

	public function __construct(
		private Post_Translations $translations,
		private wpdb $wpdb,
		private Content_Mode_Registry $modes,
		?Reference_Resolution_Policy $references = null
	) {
		$this->references = $references ?? new Reference_Resolution_Policy();
	}

	public function remap_post( int $post_id, string $_old_language, string $new_language ): void {
		unset( $_old_language );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'The post reference owner is unavailable.' );
		}
		if (
			0 < $post->post_parent
			&& $this->modes->is_linked_post_type( $post->post_type )
			&& ( 'attachment' === $post->post_type || is_post_type_hierarchical( $post->post_type ) )
		) {
			$kind     = 'attachment' === $post->post_type ? Reference_Kind::ATTACHMENT_PARENT : Reference_Kind::POST_PARENT;
			$parent   = $this->resolve_post_reference( $kind, $post->post_parent, $new_language, 'attachment' === $post->post_type ? null : $post->post_type );
			$resolved = in_array( $parent->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true )
			? $parent->object_id()
			: 0;
			if ( $resolved !== $post->post_parent ) {
				$updated = $this->wpdb->update( $this->wpdb->posts, array( 'post_parent' => $resolved ), array( 'ID' => $post_id ), '%d', '%d' );
				if ( false === $updated ) {
					throw new RuntimeException( 'The post parent could not be remapped.' );
				}
				clean_post_cache( $post_id );
			}
		}

		$thumbnail_id = $this->modes->is_linked_post_type( $post->post_type )
		&& $this->modes->is_linked_post_type( 'attachment' )
		? (int) get_post_meta( $post_id, '_thumbnail_id', true )
		: 0;
		if ( 0 < $thumbnail_id ) {
			$thumbnail = $this->resolve_post_reference( Reference_Kind::FEATURED_IMAGE, $thumbnail_id, $new_language, 'attachment' );
			$resolved  = in_array( $thumbnail->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true )
			? $thumbnail->object_id()
			: 0;
			if ( 0 === $resolved ) {
				if ( ! delete_post_meta( $post_id, '_thumbnail_id' ) && metadata_exists( 'post', $post_id, '_thumbnail_id' ) ) {
					throw new RuntimeException( 'The featured image could not be cleared.' );
				}
			} elseif ( $resolved !== $thumbnail_id && false === update_post_meta( $post_id, '_thumbnail_id', $resolved ) ) {
				throw new RuntimeException( 'The featured image could not be remapped.' );
			}
		}
	}

	private function resolve_post_reference(
		Reference_Kind $kind,
		int $requested_id,
		string $target_language,
		?string $required_post_type
	): \PressWOW\MultiLanguage\Content\Reference\Reference_Resolution {
		if ( Reference_Kind::ATTACHMENT_PARENT === $kind && null === $required_post_type ) {
			$post_type          = get_post_type( $requested_id );
			$required_post_type = is_string( $post_type ) ? $post_type : '';
		}
		$requested = $this->candidate( $requested_id, $required_post_type );
		$mapped_id = $this->translations->get_translation( $requested_id, $target_language );

		return $this->references->resolve(
			$kind,
			$target_language,
			$requested,
			null === $mapped_id ? null : $this->candidate( $mapped_id, $required_post_type ),
			Reference_Failure_Mode::CLEAR
		);
	}

	private function candidate( int $post_id, ?string $required_post_type ): Reference_Candidate {
		$query = $this->wpdb->prepare( 'SELECT post_type, post_status, language FROM %i WHERE ID = %d', $this->wpdb->posts, $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $row ) ) {
			return new Reference_Candidate( $post_id, '', false );
		}
		$available = 'trash' !== (string) $row['post_status']
		&& ( null === $required_post_type || $required_post_type === (string) $row['post_type'] );

		return new Reference_Candidate( $post_id, (string) $row['language'], $available );
	}
}
