<?php
/**
 * Cross-language reference kinds.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

/** Identifies the protected relationship without deciding caller behavior. */
enum Reference_Kind: string {
	case POST_PARENT           = 'post_parent';
	case TERM_PARENT           = 'term_parent';
	case ATTACHMENT_PARENT     = 'attachment_parent';
	case FEATURED_IMAGE        = 'featured_image';
	case TAXONOMY_RELATIONSHIP = 'taxonomy_relationship';
}
