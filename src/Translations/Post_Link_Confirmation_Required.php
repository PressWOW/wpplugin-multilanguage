<?php
/**
 * Required confirmation for destructive post-link effects.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use RuntimeException;

/** Carries safe effect names and their locked-state fingerprint to REST. */
final class Post_Link_Confirmation_Required extends RuntimeException {

	/** @param array<int,string> $effects */
	public function __construct(
		public readonly array $effects,
		public readonly string $fingerprint
	) {
		parent::__construct( 'The post-link effects require confirmation.' );
	}
}
