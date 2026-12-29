<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

/**
 * @phpstan-type MembershipRecord array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string}
 * @phpstan-type LanguageChangeRecord array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}
 */
final readonly class Repository_Mutation {

	/**
	 * @param MembershipRecord|null        $current
	 * @param MembershipRecord|null        $linked
	 * @param array<int, MembershipRecord> $unlinked
	 * @param LanguageChangeRecord|null    $language_change
	 */
	public function __construct(
		public ?array $current = null,
		public ?array $linked = null,
		public array $unlinked = array(),
		public ?array $language_change = null
	) {}

	public static function none(): self {
		return new self();
	}
}
