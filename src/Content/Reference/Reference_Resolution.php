<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

final readonly class Reference_Resolution {

	public const REASON_NONE                    = 'none';
	public const REASON_LANGUAGE_MISMATCH       = 'language_mismatch';
	public const REASON_UNAVAILABLE             = 'unavailable';
	public const REASON_UNKNOWN_TARGET_LANGUAGE = 'unknown_target_language';

	public function __construct( public Reference_Kind $kind, public Reference_Outcome $outcome, public int $object_id, public string $reason ) {}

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
