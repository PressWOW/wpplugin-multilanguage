<?php
/**
 * Language-aware attachment slug policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Media\Attachment_Language_Store;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use wpdb;

/** Preserves attachment slugs when language predicates keep routes unique. */
final class Attachment_Slug_Policy implements Hookable {

	private ?string $desired_slug = null;

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Availability $availability,
		private Attachment_Language_Store $languages,
		private wpdb $database
	) {}

	public function register_hooks(): void {
		add_filter( 'pre_wp_unique_post_slug', array( $this, 'preserve' ), 10, 6 );
	}

	/**
	 * Run an attachment insertion with an exact desired slug.
	 *
	 * @template T
	 * @param callable(): T $operation Attachment insertion.
	 * @return T
	 */
	public function with_desired_slug( string $slug, callable $operation ): mixed {
		$previous           = $this->desired_slug;
		$this->desired_slug = $slug;
		try {
			return $operation();
		} finally {
			$this->desired_slug = $previous;
		}
	}

	public function preserve(
		mixed $override,
		mixed $slug = '',
		mixed $post_id = 0,
		mixed $post_status = '',
		mixed $post_type = '',
		mixed $post_parent = 0
	): mixed {
		unset( $post_status, $post_parent );

		if ( ! is_string( $slug ) || ! is_numeric( $post_id ) || 'attachment' !== $post_type ) {
			return $override;
		}
		$post_id = (int) $post_id;
		if ( null !== $this->desired_slug ) {
			return $this->desired_slug;
		}
		if ( ! $this->types->is_linked_post_type( 'attachment' ) ) {
			return $override;
		}

		$language = $this->languages->read( $post_id );
		if ( '' === $language ) {
			return $override;
		}
		$codes        = $this->availability->storage_codes( $language );
		$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		$sql          = "SELECT ID FROM %i
			WHERE post_name = %s
			AND ID <> %d
			AND (language IS NULL OR language IN ({$placeholders}))
			LIMIT 1";
		$arguments    = array_merge(
			array( $this->database->posts, $slug, $post_id ),
			$codes
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains a bounded placeholder list from registered language codes.
		$query = $this->database->prepare( $sql, $arguments );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$conflict = $this->database->get_var( $query );

		return null === $conflict ? $slug : $override;
	}
}
