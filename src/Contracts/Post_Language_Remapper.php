<?php
/**
 * Post-language dependent remapping contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Contracts;

/** Implementations must be idempotent because durable retries can repeat work. */
interface Post_Language_Remapper {

	public function remap_post( int $post_id, string $old_language, string $new_language ): void;
}
