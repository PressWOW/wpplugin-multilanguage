<?php
/**
 * Shared hook-registration contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Contracts;

/**
 * Implemented by services that register WordPress hooks.
 */
interface Hookable {

	/**
	 * Register the service's WordPress hooks.
	 */
	public function register_hooks(): void;
}
