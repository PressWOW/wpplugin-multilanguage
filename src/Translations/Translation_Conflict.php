<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;

final class Translation_Conflict extends DomainException {

	public function __construct( string $message, private bool $requires_confirmation = false ) {
		parent::__construct( $message );
	}

	public function requires_confirmation(): bool {
		return $this->requires_confirmation;
	}
}
