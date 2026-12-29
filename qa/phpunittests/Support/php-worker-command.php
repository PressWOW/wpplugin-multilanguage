<?php
/**
 * PHP worker command construction for test subprocesses.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/** @return array<int, string> */
function pwmlang_php_worker_command( string $script, array $arguments = array(), ?string $binary = null ): array {
	return array_merge( pwmlang_php_worker_prefix( $binary ), array( $script ), $arguments );
}

/** @return array<int, string> */
function pwmlang_php_worker_prefix( ?string $binary = null ): array {
	return array( $binary ?? PHP_BINARY );
}

/** @return array{status: int, output: string} */
function pwmlang_run_php_probe( string $code ): array {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI test subprocess.
	$descriptor = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$process    = proc_open( pwmlang_php_worker_prefix(), $descriptor, $pipes );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Failed to spawn PHP probe process.' );
	}
	fwrite( $pipes[0], "<?php\ndeclare( strict_types=1 );\n" . $code );
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array(
		'status' => proc_close( $process ),
		'output' => $output,
	);
	// phpcs:enable
}
