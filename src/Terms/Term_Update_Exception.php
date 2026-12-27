<?php
/**
 * Stable core term-update error transport.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use RuntimeException;
use WP_Error;

/**
 * Carries a WordPress error across core's non-error-aware pre-update hooks.
 */
final class Term_Update_Exception extends RuntimeException {

	public function __construct( private WP_Error $error ) {
		parent::__construct( $error->get_error_message() );
	}

	public function error(): WP_Error {
		return $this->error;
	}
}
