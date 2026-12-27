<?php
/**
 * Authoritative translation language-change result.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

/**
 * Carries the values observed under the repository lock with the resulting map.
 */
final readonly class Translation_Language_Change {

	public function __construct(
		public Translation_Map $map,
		public string $old_language,
		public string $new_language,
		public bool $changed
	) {}
}
