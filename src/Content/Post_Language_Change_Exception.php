<?php
/**
 * Post-language command failure.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use RuntimeException;
use Throwable;

/** Carries an application reason without choosing a WordPress transport. */
final class Post_Language_Change_Exception extends RuntimeException {

	public const INVALID_POST = 'invalid_post';

	public const POST_TYPE_DISABLED = 'post_type_disabled';

	public const FORBIDDEN = 'forbidden';

	public const INVALID_LANGUAGE = 'invalid_language';

	public const REMAPPING_PENDING = 'remapping_pending';

	public const NO_PENDING_REMAPPING = 'no_pending_remapping';

	public const CONFLICT = 'conflict';

	public const FAILED = 'failed';

	public function __construct(
		private string $reason,
		private ?Post_Language_Change_Result $result = null,
		?Throwable $previous = null
	) {
		parent::__construct( $reason, 0, $previous );
	}

	public function reason(): string {
		return $this->reason;
	}

	public function result(): ?Post_Language_Change_Result {
		return $this->result;
	}
}
