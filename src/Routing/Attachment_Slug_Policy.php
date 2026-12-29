<?php
/**
 * Language-aware attachment slug policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Post_Slug_Filter;
use wpdb;

/** Preserves attachment slugs when language predicates keep routes unique. */
final class Attachment_Slug_Policy implements Hookable {

	private ?string $desired_slug = null;

	public function __construct( private Content_Mode_Registry $types, private Language_Availability $availability, private Post_Language_Reader $languages, private wpdb $database ) {}

	public function register_hooks(): void {
		add_filter( 'pre_wp_unique_post_slug', array( $this, 'preserve' ), 10, 6 );
	}

	/**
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

	public function preserve( mixed $override, mixed $slug = '', mixed $post_id = 0, mixed $post_status = '', mixed $post_type = '', mixed $post_parent = 0 ): mixed {
		unset( $post_status, $post_parent );
		if ( ! is_string( $slug ) || ! is_numeric( $post_id ) || 'attachment' !== $post_type ) {
			return $override;
		}
		if ( null !== $this->desired_slug ) {
			return $this->desired_slug;
		}
		$post_id  = (int) $post_id;
		$language = $this->types->is_linked_post_type( 'attachment' ) ? $this->languages->language( $post_id ) : '';
		return ( '' === $language || Post_Slug_Filter::has_conflict( $this->database, $slug, $post_id, $this->availability->storage_codes( $language ) ) ) ? $override : $slug;
	}
}
