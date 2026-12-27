<?php
/**
 * Request language context value.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

/**
 * Carries resolved context and its origin.
 */
final readonly class Language_Context {

	/**
	 * Constructor.
	 *
	 * @param array<string, scalar|null> $metadata Source-specific metadata.
	 */
	public function __construct(
		public ?string $code,
		public bool $all_languages,
		public string $source,
		public array $metadata = array()
	) {}

	/**
	 * Compact representation for diagnostics and tests.
	 *
	 * @return array{string|null, bool, string}
	 */
	public function to_array(): array {
		return array( $this->code, $this->all_languages, $this->source );
	}
}
