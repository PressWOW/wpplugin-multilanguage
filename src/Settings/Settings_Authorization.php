<?php
/**
 * Settings command authorization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Settings;

use Closure;
use DomainException;

/** Enforces settings capability independently from HTTP or admin transports. */
final class Settings_Authorization {

	private ?Closure $checker;

	public function __construct( ?callable $checker = null ) {
		$this->checker = null === $checker ? null : Closure::fromCallable( $checker );
	}

	public function assert_allowed(): void {
		$allowed = null === $this->checker
		? current_user_can( 'manage_options' )
		: (bool) ( $this->checker )();
		if ( ! $allowed ) {
			throw new DomainException( 'You are not allowed to manage multilingual settings.' );
		}
	}
}
