<?php
/**
 * PHP worker command construction for test subprocesses.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/**
 * Build a command that executes one PHP worker script with the current CLI.
 *
 * @param array<int, string> $arguments Worker arguments.
 * @return array<int, string>
 */
function pwmlang_php_worker_command(
	string $script,
	array $arguments = array(),
	?string $binary = null
): array {
	$command = pwmlang_php_worker_prefix( $binary );
	$command[] = $script;

	return array_merge( $command, $arguments );
}

/**
 * Build the executable prefix for a PHP worker subprocess.
 *
 * @return array<int, string>
 */
function pwmlang_php_worker_prefix( ?string $binary = null ): array {
	return array( $binary ?? PHP_BINARY );
}
