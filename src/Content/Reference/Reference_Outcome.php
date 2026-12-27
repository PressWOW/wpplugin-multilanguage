<?php
/**
 * Cross-language reference outcomes.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

/** The complete caller-visible resolution outcome. */
enum Reference_Outcome: string {
	case ACCEPTED = 'accepted';
	case MAPPED   = 'mapped';
	case CLEARED  = 'cleared';
	case REJECTED = 'rejected';
}
