<?php
/**
 * Release and distribution contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Verifies behavioral release-build safeguards.
 */
final class Release_Contract_Test extends TestCase {

	private const ROOT = __DIR__ . '/../../../../../';

	public function test_release_build_rejects_runtime_symlinks_before_packaging(): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI release-contract fixture.
		$fixture = sys_get_temp_dir() . '/pwmlang-release-symlink-' . bin2hex( random_bytes( 8 ) );
		self::assertTrue( mkdir( $fixture . '/bin', 0700, true ) );
		self::assertTrue( mkdir( $fixture . '/src', 0700, true ) );
		self::assertTrue( mkdir( $fixture . '/build', 0700, true ) );
		self::assertTrue( mkdir( $fixture . '/assets', 0700, true ) );
		self::assertTrue( mkdir( $fixture . '/languages', 0700, true ) );
		self::assertTrue( copy( self::ROOT . 'bin/build.php', $fixture . '/bin/build.php' ) );
		self::assertTrue( copy( self::ROOT . 'bin/build-config.php', $fixture . '/bin/build-config.php' ) );
		self::assertTrue( symlink( '/etc/passwd', $fixture . '/src/escaped.php' ) );
		file_put_contents(
			$fixture . '/presswow-multilanguage.php',
			"<?php\n/**\n * Version: 0.0.0\n */\ndefine( 'PWMLANG_VERSION', '0.0.0' );\n"
		);
		file_put_contents( $fixture . '/uninstall.php', "<?php\n" );
		file_put_contents( $fixture . '/composer.json', '{"name":"presswow/multilanguage"}' );
		file_put_contents( $fixture . '/composer.lock', '{"packages":[],"packages-dev":[]}' );

		try {
			$build = $this->run_process(
				array( ...\pwmlang_php_worker_prefix(), $fixture . '/bin/build.php', '--security', '--dry-run' ),
				$fixture
			);
			self::assertNotSame( 0, $build['status'] );
			self::assertStringContainsString( 'symbolic link', $build['output'] );
		} finally {
			unlink( $fixture . '/src/escaped.php' );
			foreach (
				array(
					'bin/build.php',
					'bin/build-config.php',
					'presswow-multilanguage.php',
					'uninstall.php',
					'composer.json',
					'composer.lock',
				) as $file
			) {
				unlink( $fixture . '/' . $file );
			}
			foreach ( array( 'src', 'build', 'assets', 'languages', 'bin' ) as $directory ) {
				rmdir( $fixture . '/' . $directory );
			}
			rmdir( $fixture );
		}
		// phpcs:enable
	}

	/**
	 * @param array<int, string> $command Command and arguments.
	 * @return array{status:int,output:string}
	 */
	private function run_process( array $command, string $working_directory ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI release-contract fixture.
		$descriptor = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process    = proc_open( $command, $descriptor, $pipes, $working_directory );
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$result = array(
			'status' => proc_close( $process ),
			'output' => $output,
		);
		// phpcs:enable

		return $result;
	}
}
