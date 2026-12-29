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

final class Comment_Status_Counts implements Hookable {

	public function __construct( private Content_Mode_Registry $types, private Language_Query_Context $context ) {}

	public function register_hooks(): void {
		add_filter( 'wp_count_comments', array( $this, 'filter' ), 10, 2 );
	}

	public function filter( mixed $counts, mixed $post_id = 0 ): mixed {
		if ( ! is_numeric( $post_id ) || 0 !== (int) $post_id || ( ! is_array( $counts ) && ! $counts instanceof stdClass ) || ! empty( (array) $counts ) || ! is_admin() || ! current_user_can( 'moderate_comments' ) || 'edit-comments' !== ( List_Table_Support::screen()->base ?? '' ) || array() === $this->types->linked_post_types() ) {
			return $counts;
		}
		$current = $this->context->scoped()->current();
		if ( $current->all_languages || null === $current->code || ! $this->context->is_active( $current ) ) {
			return $counts;
		}
		$cache_key = 'pwmlang_comments_' . md5( $current->code . '|' . implode( ',', $this->context->storage_codes( $current->code ) ) . '|' . (string) wp_cache_get_last_changed( 'comments' ) );
		$cached    = wp_cache_get( $cache_key, 'counts' );
		if ( $cached instanceof stdClass ) {
			return clone $cached;
		}
		$resolved              = get_comment_count();
		$resolved['moderated'] = $resolved['awaiting_moderation'];
		unset( $resolved['awaiting_moderation'] );
		$result = (object) $resolved;
		wp_cache_set( $cache_key, clone $result, 'counts' );

		return $result;
	}
}
