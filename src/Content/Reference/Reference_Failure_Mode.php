<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

enum Reference_Failure_Mode: string {
	case CLEAR  = 'clear';
	case REJECT = 'reject';
}
