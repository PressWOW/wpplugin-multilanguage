<?php
/**
 * Language-aware comment status counts for the administration list.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use stdClass;

/** Keeps comment status links aligned with the selected administration language. */
final class Comment_Status_Counts implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Query_Context $context
	) {}

	public function register_hooks(): void {
		add_filter( 'wp_count_comments', array( $this, 'filter' ), 10, 2 );
	}

	public function filter( mixed $counts, mixed $post_id = 0 ): mixed {
		if ( ! is_numeric( $post_id ) || ( ! is_array( $counts ) && ! $counts instanceof stdClass ) ) {
			return $counts;
		}
		if ( ! empty( (array) $counts ) || ! $this->should_filter( (int) $post_id ) ) {
			return $counts;
		}

		$counts              = get_comment_count();
		$counts['moderated'] = $counts['awaiting_moderation'];
		unset( $counts['awaiting_moderation'] );

		return (object) $counts;
	}

	private function should_filter( int $post_id ): bool {
		if (
			0 !== $post_id
			|| ! is_admin()
			|| ! current_user_can( 'moderate_comments' )
			|| array() === $this->types->linked_post_types()
		) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'edit-comments' !== $screen->base ) {
			return false;
		}
		$current = $this->context->scoped()->current();

		return ! $current->all_languages
		&& null !== $current->code
		&& $this->context->is_active( $current );
	}
}
