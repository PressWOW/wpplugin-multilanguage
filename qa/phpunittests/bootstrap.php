<?php
/**
 * PHPUnit bootstrap for pure PHP unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! is_readable( $autoload ) ) {
	throw new RuntimeException( 'Composer autoload file not found. Run composer install before PHPUnit.' );
}

require_once $autoload;
require_once __DIR__ . '/Support/php-worker-command.php';
require_once __DIR__ . '/Support/field-registry-factory.php';
