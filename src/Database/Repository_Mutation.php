<?php
/**
 * Authoritative repository mutation outcome.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

/**
 * Returns lifecycle facts captured under repository locks.
 *
 * @phpstan-type MembershipRecord array{group_id: string, object_id: int, language: string, public_id: int, taxonomy: string}
 * @phpstan-type LanguageChangeRecord array{object_id: int, old_language: ?string, new_language: string, public_id: int, taxonomy: string}
 */
final readonly class Repository_Mutation {

	/**
	 * Constructor.
	 *
	 * @param MembershipRecord|null        $current         Current membership after mutation.
	 * @param MembershipRecord|null        $linked          Newly linked membership.
	 * @param array<int, MembershipRecord> $unlinked        Removed memberships in publication order.
	 * @param LanguageChangeRecord|null    $language_change Direct language transition observed under lock.
	 */
	public function __construct(
		public ?array $current = null,
		public ?array $linked = null,
		public array $unlinked = array(),
		public ?array $language_change = null
	) {}

	/**
	 * Return a no-op outcome.
	 */
	public static function none(): self {
		return new self();
	}
}
