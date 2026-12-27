<?php
/**
 * PressWOW Multi-Language uninstall contract.
 *
 * Multilingual content, settings, and relationships are intentionally preserved
 * so deactivation or removal never destroys editorial data.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Intentionally no-op. Plugin data is preserved for safe reinstallation.
