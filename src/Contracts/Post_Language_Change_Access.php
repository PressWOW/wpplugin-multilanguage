<?php
/**
 * Post-language mutation authorization contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Contracts;

/** Keeps WordPress capability checks outside the application command. */
interface Post_Language_Change_Access {

	public function assert_change_allowed( int $post_id ): void;

	/** @param array<int, int> $post_ids Authoritative affected member IDs. */
	public function can_edit_members( array $post_ids ): bool;
}
