<?php
/**
 * Plugin entry-point boot and uninstall smoke tests.
 *
 * @package PressWOW\MultiLanguage\Tests\Unit
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Generated\Plugin_Kernel;

final class Plugin_Structure_Test extends TestCase {

	private const REPO_ROOT = __DIR__ . '/../../..';

	public function test_entry_file_defines_constants_delegates_to_kernel_and_defers_helpers(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Isolated CLI subprocess path literal.
		$entry = var_export( self::REPO_ROOT . '/presswow-multilanguage.php', true );
		$probe = \pwmlang_run_php_probe(
			<<<PHP
define( 'ABSPATH', __DIR__ . '/' );
\$actions = array(); \$lifecycle = array();
function plugin_dir_path( string \$f ): string { return dirname( \$f ) . '/'; }
function plugin_dir_url( string \$f ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( \$f ) ) . '/'; }
function plugin_basename( string \$f ): string { return basename( dirname( \$f ) ) . '/' . basename( \$f ); }
function add_action( string \$h, mixed \$cb ): void { global \$actions; \$actions[ \$h ][] = \$cb; }
function register_activation_hook( string \$f, callable \$cb ): void { global \$lifecycle; \$lifecycle['activate'] = \$f; }
function register_deactivation_hook( string \$f, callable \$cb ): void { global \$lifecycle; \$lifecycle['deactivate'] = \$f; }
require_once {$entry};
echo json_encode( array( 'constants' => array( PWMLANG_VERSION, PWMLANG_FILE, PWMLANG_PATH, PWMLANG_URL, PWMLANG_BASENAME ), 'boot' => \$actions['plugins_loaded'][0] ?? null, 'updater' => \$actions['init'][0] ?? null, 'lifecycle' => \$lifecycle, 'helpers_loaded' => function_exists( 'pwmlang_get_languages' ) ), JSON_THROW_ON_ERROR );
PHP
		);
		self::assertSame( 0, $probe['status'], $probe['output'] );
		$data = json_decode( trim( $probe['output'] ), true, 512, JSON_THROW_ON_ERROR );
		foreach ( $data['constants'] as $constant ) {
			self::assertIsString( $constant );
			self::assertNotSame( '', $constant );
		}
		self::assertSame( array( Plugin_Kernel::class, 'boot' ), $data['boot'] );
		self::assertSame( array( Plugin_Kernel::class, 'init_update_checker' ), $data['updater'] );
		self::assertSame( array( $data['constants'][1], $data['constants'][1] ), array( $data['lifecycle']['activate'] ?? null, $data['lifecycle']['deactivate'] ?? null ) );
		self::assertFalse( $data['helpers_loaded'] );
	}

	public function test_uninstall_exits_early_when_called_directly_and_performs_zero_destructive_calls(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Isolated CLI subprocess path literal.
		$uninstall = var_export( self::REPO_ROOT . '/uninstall.php', true );
		$direct    = \pwmlang_run_php_probe( "require {$uninstall}; echo 'SHOULD_NOT_RUN';" );
		self::assertSame( array( 0, '' ), array( $direct['status'], $direct['output'] ) );

		$uninstalled = \pwmlang_run_php_probe(
			<<<PHP
define( 'WP_UNINSTALL_PLUGIN', 'presswow-multilanguage/presswow-multilanguage.php' ); \$calls = array();
function delete_option( string \$n ): bool { global \$calls; \$calls[] = \$n; return true; }
function delete_site_option( string \$n ): bool { global \$calls; \$calls[] = \$n; return true; }
function wp_clear_scheduled_hook( string \$h ): void { global \$calls; \$calls[] = \$h; }
function wp_unschedule_hook( string \$h ): void { global \$calls; \$calls[] = \$h; }
require {$uninstall}; echo json_encode( \$calls, JSON_THROW_ON_ERROR );
PHP
		);
		self::assertSame( 0, $uninstalled['status'], $uninstalled['output'] );
		self::assertSame( array(), json_decode( trim( $uninstalled['output'] ), true, 512, JSON_THROW_ON_ERROR ) );
	}
}
