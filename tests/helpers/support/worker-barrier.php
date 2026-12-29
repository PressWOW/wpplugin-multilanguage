<?php
/**
 * Shared CLI argument, IPC file, barrier, and outcome helpers for integration workers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

function pwmlang_worker_argv( array $allowed_counts, bool $report_stderr = false ): array {
	/** @var list<string> $raw_argv */
	$raw_argv = is_array( $_SERVER['argv'] ?? null ) ? array_values( array_map( 'strval', $_SERVER['argv'] ) ) : array();
	$count    = count( $raw_argv );
	if ( ! in_array( $count, $allowed_counts, true ) ) {
		if ( $report_stderr ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI worker diagnostic output.
			fwrite( STDERR, 'Unexpected argument count: ' . $count . PHP_EOL );
		}
		exit( 2 );
	}

	return $raw_argv;
}

function pwmlang_worker_wait_for_file( string $path, float $timeout_seconds = 10.0 ): bool {
	$deadline = microtime( true ) + $timeout_seconds;
	while ( ! file_exists( $path ) && microtime( true ) < $deadline ) {
		clearstatcache( true, $path );
		usleep( 5000 );
	}
	clearstatcache( true, $path );

	return file_exists( $path );
}

function pwmlang_worker_write_file( string $path, string $contents, int $flags = 0 ): void {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated worker IPC file.
	file_put_contents( $path, $contents, $flags );
}

function pwmlang_worker_write_json( string $path, array $payload ): void {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Worker may run without WordPress loaded.
	pwmlang_worker_write_file( $path, json_encode( $payload, JSON_THROW_ON_ERROR ) );
}

function pwmlang_worker_barrier(
	string $ready_file,
	string $release_file,
	string $phase = 'ready',
	float $timeout_seconds = 5.0,
	string $timeout_msg = 'The worker barrier timed out.',
	int $write_flags = 0
): void {
	pwmlang_worker_write_file( $ready_file, $phase, $write_flags );
	if ( ! pwmlang_worker_wait_for_file( $release_file, $timeout_seconds ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test worker exception message.
		throw new RuntimeException( $timeout_msg );
	}
}

function pwmlang_worker_error( Throwable $error ): string {
	return get_class( $error ) . ': ' . $error->getMessage();
}

function pwmlang_worker_mysql_conn_id( wpdb $db ): int {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reports worker MySQL connection ID.
	return (int) $db->get_var( 'SELECT CONNECTION_ID()' );
}

function pwmlang_worker_run_json(
	string $result_file,
	callable $task,
	array $initial = array(),
	string $error_key = 'error',
	bool $strip_shutdown = false
): void {
	$outcome = $initial;
	try {
		$outcome = $task( $outcome );
	} catch ( Throwable $error ) {
		$outcome[ $error_key ] = pwmlang_worker_error( $error );
	}
	if ( $strip_shutdown && function_exists( 'remove_all_actions' ) ) {
		remove_all_actions( 'shutdown' );
	}
	pwmlang_worker_write_json( $result_file, $outcome );
}
