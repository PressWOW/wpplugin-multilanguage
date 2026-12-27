<?php
/**
 * Cross-language reference result.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

/** Immutable typed result shared by every protected reference caller. */
final readonly class Reference_Resolution {

	public const REASON_NONE                    = 'none';
	public const REASON_LANGUAGE_MISMATCH       = 'language_mismatch';
	public const REASON_UNAVAILABLE             = 'unavailable';
	public const REASON_UNKNOWN_TARGET_LANGUAGE = 'unknown_target_language';

	public function __construct(
		private Reference_Kind $kind,
		private Reference_Outcome $outcome,
		private int $object_id,
		private string $reason
	) {}

	public function kind(): Reference_Kind {
		return $this->kind;
	}

	public function outcome(): Reference_Outcome {
		return $this->outcome;
	}

	public function object_id(): int {
		return $this->object_id;
	}

	public function reason(): string {
		return $this->reason;
	}

	public function unavailable(): bool {
		return self::REASON_UNAVAILABLE === $this->reason;
	}
}
