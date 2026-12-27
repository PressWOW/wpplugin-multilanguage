<?php
/**
 * Attachment translation hook coordination, source selection, and member creation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Routing\Attachment_Slug_Policy;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Translation_Conflict;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

/** Coordinates attachment upload hooks, source selection, and missing-language fan-out. */
final class Attachment_Translator implements Hookable {

	private static int $guard = 0;

	private Reference_Resolution_Policy $reference_policy;

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Post_Translations $translations,
		private Post_Language_Lifecycle $lifecycle,
		private Attachment_Language_Store $language_store,
		private Attachment_Metadata_Synchronizer $metadata,
		private Attachment_Reference_Index $references,
		private Attachment_Deletion_Protector $deletion_protector,
		private Attachment_Slug_Policy $slugs,
		private wpdb $wpdb,
		?Reference_Resolution_Policy $reference_policy = null
	) {
		$this->reference_policy = $reference_policy ?? new Reference_Resolution_Policy(
			array( $this->availability, 'canonical_code' ),
			array( $this->availability, 'is_registered_storage_readable' )
		);
	}

	public function register_hooks(): void {
		add_action( 'add_attachment', array( $this, 'attachment_added' ), 20 );
		$this->slugs->register_hooks();
	}

	public function attachment_added( mixed $attachment_id ): void {
		if ( ! is_numeric( $attachment_id ) ) {
			return;
		}
		$attachment_id = (int) $attachment_id;
		if ( 0 < self::$guard || '' === (string) get_attached_file( $attachment_id, true ) ) {
			return;
		}
		$this->ensure_translations( $attachment_id );
	}

	/**
	 * Ensure all requested active members exist and return their IDs.
	 *
	 * @param array<int, string>|null $only_languages Restricted backfill target.
	 * @return array<string, int>
	 */
	public function ensure_translations(
		int $attachment_id,
		?array $only_languages = null,
		bool $translation_filter_checked = false
	): array {
		$source = get_post( $attachment_id );
		if (
			! $source instanceof WP_Post
			|| 'attachment' !== $source->post_type
			|| ! $this->types->is_linked_post_type( 'attachment' )
			|| ( ! $translation_filter_checked && ! $this->should_translate( $attachment_id ) )
		) {
			return array();
		}

		$languages = $this->languages->all( true );
		if ( null !== $only_languages ) {
			$languages = array_intersect_key( $languages, array_fill_keys( $only_languages, true ) );
		}
		if ( array() === $languages ) {
			return array();
		}

		$map             = $this->translations->get_map( $attachment_id );
		$source_language = $this->language_store->read( $attachment_id );
		if ( '' !== $source_language ) {
			$source_language = $this->availability->canonical_code( $source_language );
		}
		if ( $map->is_empty() && ! isset( $this->languages->all( true )[ $source_language ] ) ) {
			$default = $this->languages->default();
			if ( null === $default ) {
				return array();
			}
			$source_language = $default->code;
			$this->language_store->write( $attachment_id, $source_language );
		}

		try {
			if ( $map->is_empty() ) {
				$this->translations->attach( $attachment_id, $source_language );
			}
		} catch ( Translation_Conflict $error ) {
			// Another upload/backfill owner established the membership.
			unset( $error );
		}

		$source = $this->select_source( $source );
		foreach ( $languages as $language ) {
			if ( null !== $this->translations->get_translation( $attachment_id, $language->code ) ) {
				continue;
			}
			$this->create_translation( $source, $language->code );
		}

		return $this->translations->get_map( $attachment_id )->translations();
	}

	/** Apply the frozen attachment opt-out contract. */
	public function should_translate( int $attachment_id ): bool {
		$post_data = get_post( $attachment_id, ARRAY_A );
		if ( ! is_array( $post_data ) ) {
			return false;
		}

		/**
		 * Filters whether an attachment receives translated records.
		 *
		 * @param bool                $translate     Whether to translate the attachment.
		 * @param int                 $attachment_id Attachment post ID.
		 * @param array<string,mixed> $post_data     Complete canonical attachment post data.
		 */
		return (bool) apply_filters(
			'pwmlang_should_translate_attachment',
			true,
			$attachment_id,
			$post_data
		);
	}

	private function select_source( WP_Post $fallback ): WP_Post {
		$active            = $this->languages->all( true );
		$fallback_language = $this->canonical_language( $fallback->ID );
		$latest            = isset( $active[ $fallback_language ] ) ? $fallback : null;
		foreach ( $this->translations->get_map( $fallback->ID )->translations() as $member_id ) {
			$member = get_post( $member_id );
			if (
				! $member instanceof WP_Post
				|| 'attachment' !== $member->post_type
				|| ! isset( $active[ $this->canonical_language( $member->ID ) ] )
			) {
				continue;
			}
			if ( null === $latest || $this->stamp( $member ) > $this->stamp( $latest ) ) {
				$latest = $member;
			}
		}

		return $latest ?? $fallback;
	}

	private function canonical_language( int $attachment_id ): string {
		$language = $this->language_store->read( $attachment_id );

		return '' === $language ? '' : $this->availability->canonical_code( $language );
	}

	private function stamp( WP_Post $attachment ): string {
		return str_pad( (string) $this->metadata->revision( $attachment->ID ), 20, '0', STR_PAD_LEFT )
		. '|' . $attachment->post_modified_gmt
		. '|' . str_pad( (string) $attachment->ID, 20, '0', STR_PAD_LEFT );
	}

	private function create_translation( WP_Post $source, string $language ): ?int {
		$existing = $this->translations->get_translation( $source->ID, $language );
		if ( null !== $existing ) {
			return $existing;
		}

		$file = (string) get_attached_file( $source->ID, true );
		$path = $this->references->normalize( $file );
		if ( null === $path ) {
			return $this->create_locked( $source, $language );
		}
		if ( ! $this->deletion_protector->retain_path( $path ) ) {
			$this->publish_failure( $source->ID, $language, new RuntimeException( 'The attachment file is busy.' ) );
			return null;
		}
		try {
			$current = get_post( $source->ID );
			if (
				! $current instanceof WP_Post
				|| (string) get_attached_file( $source->ID, true ) !== $file
				|| ( ! is_file( $path ) && ! is_link( $path ) )
			) {
				return null;
			}

			return $this->create_locked( $current, $language );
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
					fn(): int|WP_Error => wp_insert_attachment(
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
				$this->publish_failure(
					$source->ID,
					$language,
					new RuntimeException( 'WordPress could not create the attachment translation.' )
				);
				return null;
			}
			$target_id = $result;
			$this->translations->attach( $target_id, $language, $source->ID );
			$this->metadata->initialize( $source->ID, $target_id, $language );
			$this->metadata->publish_event( 'pwmlang_attachment_translation_created', $source->ID, $target_id, $language );

			return $target_id;
		} catch ( Translation_Conflict $error ) {
			$existing = $this->translations->get_translation( $source->ID, $language );
			if ( 0 < $target_id ) {
				wp_delete_attachment( $target_id, true );
			}
			if ( null === $existing ) {
				$this->publish_failure( $source->ID, $language, $error );
			}

			return $existing;
		} catch ( Throwable $error ) {
			if ( 0 < $target_id ) {
				wp_delete_attachment( $target_id, true );
			}
			$this->publish_failure( $source->ID, $language, $error );

			return null;
		} finally {
			--self::$guard;
		}
	}

	private function mapped_parent( int $parent_id, string $language ): int {
		if ( 1 > $parent_id ) {
			return 0;
		}
		$parent     = get_post( $parent_id );
		$mapped_id  = $this->translations->get_translation( $parent_id, $language );
		$mapped     = null === $mapped_id ? null : get_post( $mapped_id );
		$resolution = $this->reference_policy->resolve(
			Reference_Kind::ATTACHMENT_PARENT,
			$language,
			new Reference_Candidate(
				$parent_id,
				$parent instanceof WP_Post ? $this->post_language( $parent_id ) : '',
				$parent instanceof WP_Post && 'trash' !== $parent->post_status
			),
			$mapped instanceof WP_Post
			? new Reference_Candidate( $mapped_id, $this->post_language( $mapped_id ), 'trash' !== $mapped->post_status )
			: null,
			Reference_Failure_Mode::CLEAR
		);

		return in_array( $resolution->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true )
		? $resolution->object_id()
		: 0;
	}

	private function post_language( int $post_id ): string {
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->wpdb->get_var( $query );

		return is_string( $value ) ? $value : '';
	}

	private function publish_failure( int $source, string $language, Throwable $error ): void {
		$this->metadata->publish_event( 'pwmlang_attachment_creation_failed', $source, $language, $error );
	}
}
