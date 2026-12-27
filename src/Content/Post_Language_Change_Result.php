<?php
/**
 * Post language-change orchestration result.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Translations\Translation_Map;

/**
 * Reports the durable direct-language outcome and dependent remapping state.
 */
final readonly class Post_Language_Change_Result {

	public function __construct(
		private Translation_Map $map,
		private string $old_language,
		private string $new_language,
		private bool $remapping_complete
	) {}

	public function map(): Translation_Map {
		return $this->map;
	}

	public function old_language(): string {
		return $this->old_language;
	}

	public function new_language(): string {
		return $this->new_language;
	}

	public function remapping_complete(): bool {
		return $this->remapping_complete;
	}
}
