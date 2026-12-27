<?php
/**
 * Language query bypass guard.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

/**
 * Limits broad queries and scopes internal bypasses.
 */
final class Query_Guard {

	private int $bypass_depth = 0;

	/**
	 * Execute without filtering and restore the previous nesting depth.
	 *
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function without_filtering( callable $callback ): mixed {
		++$this->bypass_depth;

		try {
			return $callback();
		} finally {
			--$this->bypass_depth;
		}
	}

	/**
	 * Whether a scoped internal operation disabled filtering.
	 */
	public function is_filtering_disabled(): bool {
		return 0 < $this->bypass_depth;
	}

	/**
	 * Authorize the `all` query value only at trusted boundaries.
	 */
	public function allows_all_languages(
		bool $internal,
		bool $admin_request,
		bool $authenticated_rest,
		bool $can_edit
	): bool {
		return $internal || ( $can_edit && ( $admin_request || $authenticated_rest ) );
	}
}
