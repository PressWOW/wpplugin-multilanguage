<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use DomainException;

final class Repository_Conflict extends DomainException {

	private bool $occupied_language = false;

	public static function occupied_language(): self {
		$conflict                    = new self( 'The requested translation language is occupied.' );
		$conflict->occupied_language = true;
		return $conflict;
	}

	public function is_occupied_language(): bool {
		return $this->occupied_language;
	}
}
