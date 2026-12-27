<?php
/**
 * Cross-language reference candidate.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

/** One requested or translated object considered by the resolver. */
final readonly class Reference_Candidate {

	public function __construct(
		public int $object_id,
		public string $storage_language,
		public bool $available
	) {}
}
