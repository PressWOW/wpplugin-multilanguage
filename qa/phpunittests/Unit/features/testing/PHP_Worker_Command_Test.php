<?php
/**
 * PHP worker command unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;

final class PHP_Worker_Command_Test extends TestCase {

	public function test_cli_command_executes_the_script_directly(): void {
		self::assertSame(
			array( '/usr/bin/php', 'worker.php', 'first', 'second' ),
			\pwmlang_php_worker_command(
				'worker.php',
				array( 'first', 'second' ),
				'/usr/bin/php'
			)
		);
	}

	public function test_worker_prefix_uses_the_requested_cli_binary(): void {
		self::assertSame(
			array( '/opt/php/bin/php' ),
			\pwmlang_php_worker_prefix( '/opt/php/bin/php' )
		);
	}

	public function test_isolated_option_worker_provides_the_wpdb_caller_dependency(): void {
		$worker = file_get_contents( __DIR__ . '/../../../../../tests/helpers/concurrent-option-value-worker.php' );

		self::assertIsString( $worker );
		self::assertStringContainsString( 'function wp_debug_backtrace_summary(): string', $worker );
	}
}
