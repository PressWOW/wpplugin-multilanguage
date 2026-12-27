<?php
/**
 * Translation-domain conflict.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;

/**
 * Exposes stable, quiet conflicts without leaking database errors.
 */
final class Translation_Conflict extends DomainException {

	/**
	 * Constructor.
	 */
	public function __construct(
		string $message,
		private bool $requires_confirmation = false
	) {
		parent::__construct( $message );
	}

	/**
	 * Mark conflicts that a caller may explicitly confirm.
	 */
	public function requires_confirmation(): bool {
		return $this->requires_confirmation;
	}
}
