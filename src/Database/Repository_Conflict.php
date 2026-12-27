<?php
/**
 * Translation membership conflict.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use DomainException;

/**
 * Represents a domain-level uniqueness or membership conflict.
 */
final class Repository_Conflict extends DomainException {

	private bool $occupied_language = false;

	/**
	 * Create an occupied-language conflict without exposing repository detail.
	 */
	public static function occupied_language(): self {
		$conflict                    = new self( 'The requested translation language is occupied.' );
		$conflict->occupied_language = true;

		return $conflict;
	}

	/**
	 * Whether explicit replacement confirmation can resolve the conflict.
	 */
	public function is_occupied_language(): bool {
		return $this->occupied_language;
	}
}
