<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

enum Reference_Outcome: string {
	case ACCEPTED = 'accepted';
	case MAPPED   = 'mapped';
	case CLEARED  = 'cleared';
	case REJECTED = 'rejected';
}
