<?php
/**
 * Cross-language reference failure modes.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

/** Preserves the intentional difference between clearing and rejecting writes. */
enum Reference_Failure_Mode: string {
	case CLEAR  = 'clear';
	case REJECT = 'reject';
}
