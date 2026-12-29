<?php
/**
 * Attachment translation hook coordination, source selection, and member creation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Reference\{Reference_Candidate, Reference_Failure_Mode, Reference_Kind, Reference_Outcome, Reference_Resolution_Policy};
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\{Language, Language_Availability, Language_Catalog, Language_Mutation_Barrier};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Routing\Attachment_Slug_Policy;
use PressWOW\MultiLanguage\Translations\{Post_Translations, Translation_Conflict};
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

final class Attachment_Translator implements Hookable {

	private static int $guard = 0;
	private Post_Language_Reader $post_languages;
	private Reference_Resolution_Policy $reference_policy;

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private Post_Translations $translations, private Post_Language_Lifecycle $lifecycle, private Language_Mutation_Barrier $barrier, private Attachment_Metadata_Synchronizer $metadata, private Attachment_Reference_Index $references, private Attachment_Deletion_Protector $deletion_protector, private Attachment_Slug_Policy $slugs, private wpdb $wpdb, ?Reference_Resolution_Policy $reference_policy = null, ?Post_Language_Reader $post_languages = null ) {
		$this->post_languages   = $post_languages ?? new Post_Language_Reader( $wpdb );
		$this->reference_policy = $reference_policy ?? new Reference_Resolution_Policy( array( $this->availability, 'canonical_code' ), array( $this->availability, 'is_registered_storage_readable' ) );
	}

	public function register_hooks(): void {
		add_action( 'add_attachment', array( $this, 'attachment_added' ), 20 );
		$this->slugs->register_hooks();
	}

	public function attachment_added( mixed $attachment_id ): void {
		if ( is_numeric( $attachment_id ) && 0 === self::$guard && $this->types->is_linked_post_type( 'attachment' ) && '' !== (string) get_attached_file( (int) $attachment_id, true ) ) {
			$this->ensure_translations( (int) $attachment_id );
		}
	}

	/**
	 * @param array<int, string>|null $only_languages
	 * @return array<string, int>
	 */
	public function ensure_translations( int $attachment_id, ?array $only_languages = null, bool $translation_filter_checked = false ): array {
		$source = $this->types->is_linked_post_type( 'attachment' ) ? get_post( $attachment_id ) : null;
		if ( ! $source instanceof WP_Post || 'attachment' !== $source->post_type || ( ! $translation_filter_checked && ! $this->should_translate( $attachment_id ) ) ) {
			return array();
		}
		$active = $this->languages->all( true );
		$target = null === $only_languages ? $active : array_intersect_key( $active, array_fill_keys( $only_languages, true ) );
		if ( array() === $target ) {
			return array();
		}
		$map             = $this->translations->get_map( $attachment_id );
		$source_language = $this->post_languages->language( $attachment_id );
		$source_language = '' === $source_language ? '' : $this->availability->canonical_code( $source_language );
		if ( $map->is_empty() && ! isset( $active[ $source_language ] ) ) {
			$default = $this->languages->default();
			if ( null === $default ) {
				return array();
			}
			$source_language = $default->code;
			$this->write_language( $attachment_id, $source_language );
		}
		try {
			$map = $map->is_empty() ? $this->translations->attach( $attachment_id, $source_language ) : $map;
		} catch ( Translation_Conflict ) {
			$map = $this->translations->get_map( $attachment_id );
		}
		$source = $this->select_source( $source, $map->translations(), $active );
		foreach ( $target as $language ) {
			if ( null === $map->get( $language->code ) ) {
				$this->create_translation( $source, $language->code );
			}
		}
		return $this->translations->get_map( $attachment_id )->translations();
	}

	public function should_translate( int $attachment_id ): bool {
		$post_data = get_post( $attachment_id, ARRAY_A );
		return is_array( $post_data ) && (bool) apply_filters( 'pwmlang_should_translate_attachment', true, $attachment_id, $post_data );
	}

	/**
	 * @param array<string, int>      $member_ids
	 * @param array<string, Language> $active
	 */
	private function select_source( WP_Post $fallback, array $member_ids, array $active ): WP_Post {
		$stored = $this->post_languages->languages( array_values( array_unique( array_merge( array( $fallback->ID ), array_values( $member_ids ) ) ) ) );
		$code   = fn( int $id ): string => '' === ( $stored[ $id ] ?? '' ) ? '' : $this->availability->canonical_code( $stored[ $id ] );
		$stamp  = fn( WP_Post $post ): string => sprintf( '%020d|%s|%020d', $this->metadata->revision( $post->ID ), $post->post_modified_gmt, $post->ID );
		$latest = isset( $active[ $code( $fallback->ID ) ] ) ? $fallback : null;
		foreach ( $member_ids as $member_id ) {
			$member = get_post( $member_id );
			if ( $member instanceof WP_Post && 'attachment' === $member->post_type && isset( $active[ $code( $member->ID ) ] ) && ( null === $latest || $stamp( $member ) > $stamp( $latest ) ) ) {
				$latest = $member;
			}
		}
		return $latest ?? $fallback;
	}

	private function write_language( int $attachment_id, string $language ): void {
		$this->barrier->run(
			function () use ( $attachment_id, $language ): void {
				if ( $this->availability->canonical_code( $language ) !== $language || ! $this->availability->accepts_content_writes( $language ) ) {
					throw new RuntimeException( 'The attachment language became unavailable.' );
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
				if ( false === $this->wpdb->query( $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $this->wpdb->posts, $language, $attachment_id ) ) ) {
					throw new RuntimeException( 'The attachment language could not be persisted.' );
				}
			}
		);
		clean_post_cache( $attachment_id );
	}

	private function create_translation( WP_Post $source, string $language ): ?int {
		$file = (string) get_attached_file( $source->ID, true );
		$path = $this->references->normalize( $file );
		if ( null === $path ) {
			return $this->create_locked( $source, $language );
		}
		if ( ! $this->deletion_protector->retain_path( $path ) ) {
			$this->metadata->publish_event( 'pwmlang_attachment_creation_failed', $source->ID, $language, new RuntimeException( 'The attachment file is busy.' ) );
			return null;
		}
		try {
			$current = get_post( $source->ID );
			return $current instanceof WP_Post && (string) get_attached_file( $source->ID, true ) === $file && ( is_file( $path ) || is_link( $path ) )
			? $this->create_locked( $current, $language )
			: null;
		} finally {
			$this->deletion_protector->release_path( $path );
		}
	}

	private function create_locked( WP_Post $source, string $language ): ?int {
		$target_id = 0;
		++self::$guard;
		try {
			$parent = $this->mapped_parent( $source->post_parent, $language );
			$result = $this->slugs->with_desired_slug(
				$source->post_name,
				fn(): int|WP_Error => $this->lifecycle->with_language(
					$language,
					static fn(): int|WP_Error => wp_insert_attachment(
						wp_slash(
							array(
								'post_status'    => $source->post_status,
								'post_title'     => $source->post_title,
								'post_content'   => $source->post_content,
								'post_excerpt'   => $source->post_excerpt,
								'post_name'      => $source->post_name,
								'post_mime_type' => $source->post_mime_type,
								'post_parent'    => $parent,
								'menu_order'     => $source->menu_order,
							)
						),
						false,
						$parent,
						true
					)
				)
			);
			if ( $result instanceof WP_Error ) {
				$this->metadata->publish_event( 'pwmlang_attachment_creation_failed', $source->ID, $language, new RuntimeException( 'WordPress could not create the attachment translation.' ) );
				return null;
			}
			$target_id = $result;
			$this->translations->attach( $target_id, $language, $source->ID );
			$this->metadata->initialize( $source->ID, $target_id, $language );
			$this->metadata->publish_event( 'pwmlang_attachment_translation_created', $source->ID, $target_id, $language );
			return $target_id;
		} catch ( Throwable $error ) {
			$existing = $error instanceof Translation_Conflict ? $this->translations->get_translation( $source->ID, $language ) : null;
			if ( 0 < $target_id ) {
				wp_delete_attachment( $target_id, true );
			}
			if ( null === $existing ) {
				$this->metadata->publish_event( 'pwmlang_attachment_creation_failed', $source->ID, $language, $error );
			}
			return $existing;
		} finally {
			--self::$guard;
		}
	}

	private function mapped_parent( int $parent_id, string $language ): int {
		if ( 1 > $parent_id ) {
			return 0;
		}
		$parent    = get_post( $parent_id );
		$mapped_id = $this->translations->get_translation( $parent_id, $language );
		$mapped    = null === $mapped_id ? null : get_post( $mapped_id );
		$stored    = $this->post_languages->languages( array_values( array_filter( array( $parent instanceof WP_Post ? $parent_id : 0, $mapped instanceof WP_Post && null !== $mapped_id ? $mapped_id : 0 ) ) ) );
		$res       = $this->reference_policy->resolve( Reference_Kind::ATTACHMENT_PARENT, $language, new Reference_Candidate( $parent_id, $stored[ $parent_id ] ?? '', $parent instanceof WP_Post && 'trash' !== $parent->post_status ), $mapped instanceof WP_Post && null !== $mapped_id ? new Reference_Candidate( $mapped_id, $stored[ $mapped_id ] ?? '', 'trash' !== $mapped->post_status ) : null, Reference_Failure_Mode::CLEAR );
		return in_array( $res->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true ) ? $res->object_id() : 0;
	}
}
