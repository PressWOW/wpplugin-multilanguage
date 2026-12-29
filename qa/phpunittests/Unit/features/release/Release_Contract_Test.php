<?php
/**
 * Release and distribution contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Release_Contract_Test extends TestCase {

	private const ROOT = __DIR__ . '/../../../../../';

	public function test_release_build_rejects_runtime_symlinks_before_packaging(): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI release-contract fixture.
		$fixture = sys_get_temp_dir() . '/pwmlang-release-symlink-' . bin2hex( random_bytes( 8 ) );
		$dirs    = array( 'bin', 'src', 'build', 'assets', 'languages' );
		foreach ( $dirs as $dir ) {
			self::assertTrue( mkdir( $fixture . '/' . $dir, 0700, true ) );
		}
		self::assertTrue( copy( self::ROOT . 'bin/build.php', $fixture . '/bin/build.php' ) );
		self::assertTrue( copy( self::ROOT . 'bin/build-config.php', $fixture . '/bin/build-config.php' ) );
		self::assertTrue( symlink( '/etc/passwd', $fixture . '/src/escaped.php' ) );
		$files = array(
			'presswow-multilanguage.php' => "<?php\n/**\n * Version: 0.0.0\n */\ndefine( 'PWMLANG_VERSION', '0.0.0' );\n",
			'uninstall.php'              => "<?php\n",
			'composer.json'              => '{"name":"presswow/multilanguage"}',
			'composer.lock'              => '{"packages":[],"packages-dev":[]}',
		);
		foreach ( $files as $name => $content ) {
			file_put_contents( $fixture . '/' . $name, $content );
		}

		try {
			$descriptor = array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			);
			$process    = proc_open( array( ...\pwmlang_php_worker_prefix(), $fixture . '/bin/build.php', '--security', '--dry-run' ), $descriptor, $pipes, $fixture );
			self::assertIsResource( $process );
			$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			self::assertNotSame( 0, proc_close( $process ) );
			self::assertStringContainsString( 'symbolic link', $output );
		} finally {
			foreach ( array_merge( array( 'src/escaped.php', 'bin/build.php', 'bin/build-config.php' ), array_keys( $files ) ) as $file ) {
				unlink( $fixture . '/' . $file );
			}
			foreach ( $dirs as $dir ) {
				rmdir( $fixture . '/' . $dir );
			}
			rmdir( $fixture );
		}
		// phpcs:enable
	}
}
