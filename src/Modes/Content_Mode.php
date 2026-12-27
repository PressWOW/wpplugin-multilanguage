<?php
/**
 * Content mode value.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes;

enum Content_Mode: string {
	case LINKED     = 'linked';
	case INTEGRATED = 'integrated';
}
