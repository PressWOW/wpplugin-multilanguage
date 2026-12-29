<?php
/**
 * Shared subprocess coordination helpers for cross-process concurrency tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/**
 * Provides bounded subprocess startup, file/MySQL-lock synchronization, and guaranteed cleanup.
 */
trait Process_Race_Test_Trait {

	/**
	 * Spawn an isolated PHP worker subprocess with non-blocking stdout/stderr pipes.
	 *
	 * @param array<int, scalar> $args Worker CLI arguments.
	 * @return array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string}
	 * @throws RuntimeException When the worker process cannot be spawned.
	 */
	protected function start_worker( string $script, array $args ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI test subprocess.
		$command    = pwmlang_php_worker_command( $script, array_map( 'strval', $args ) );
		$descriptor = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process    = proc_open( $command, $descriptor, $pipes );
		if ( ! is_resource( $process ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test helper exception message.
			throw new RuntimeException( 'Failed to spawn worker process: ' . $script );
		}

		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		return array(
			'process' => $process,
			'pipes'   => $pipes,
			'stdout'  => '',
			'stderr'  => '',
			'script'  => $script,
		);
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Wait for a worker barrier or result file to appear using 5ms polling.
	 *
	 * @throws RuntimeException When the file does not appear before the timeout.
	 */
	protected function wait_for_file( string $path, float $timeout_seconds = 10.0 ): void {
		$deadline = microtime( true ) + $timeout_seconds;
		while ( microtime( true ) < $deadline ) {
			clearstatcache( true, $path );
			if ( file_exists( $path ) ) {
				return;
			}
			usleep( 5000 );
		}

		clearstatcache( true, $path );
		if ( file_exists( $path ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test helper exception message.
		throw new RuntimeException( sprintf( 'Timed out after %.2fs waiting for file: %s', $timeout_seconds, $path ) );
	}

	/**
	 * Wait until another MySQL connection is actively waiting on a named `GET_LOCK()`.
	 *
	 * Replaces flaky fixed sleeps with deterministic `INFORMATION_SCHEMA.PROCESSLIST` polling.
	 *
	 * @throws RuntimeException When no waiter appears before the timeout.
	 */
	protected function wait_for_mysql_lock_waiter( string $lock_name, float $timeout_seconds = 5.0 ): void {
		global $wpdb;

		$deadline     = microtime( true ) + $timeout_seconds;
		$lock_pattern = '%' . $wpdb->esc_like( $lock_name ) . '%';

		while ( microtime( true ) < $deadline ) {
			$query = $wpdb->prepare(
				"SELECT ID FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = 'Query' AND INFO IS NOT NULL AND INFO LIKE %s AND INFO LIKE %s LIMIT 1",
				'%GET_LOCK%',
				$lock_pattern
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Polling MySQL processlist for lock waiter.
			$waiter = $wpdb->get_var( $query );
			if ( null !== $waiter ) {
				return;
			}

			usleep( 5000 );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test helper exception message.
		throw new RuntimeException( sprintf( 'Timed out after %.2fs waiting for MySQL lock waiter on: %s', $timeout_seconds, $lock_name ) );
	}

	/**
	 * Wait for a spawned worker to exit, drain its pipes, and return exit code and output.
	 *
	 * @param array{process: resource, pipes: array<int, resource>, stdout: string, stderr: string, script: string} $worker Worker handle from start_worker().
	 * @return array{exit_code: int, stdout: string, stderr: string}
	 * @throws RuntimeException When the worker exceeds the timeout.
	 */
	protected function finish_worker( array $worker, float $timeout_seconds = 15.0 ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI test subprocess.
		$process  = $worker['process'];
		$pipes    = $worker['pipes'];
		$stdout   = $worker['stdout'];
		$stderr   = $worker['stderr'];
		$deadline = microtime( true ) + $timeout_seconds;
		$status   = proc_get_status( $process );

		while ( $status['running'] && microtime( true ) < $deadline ) {
			$chunk_out = stream_get_contents( $pipes[1] );
			$chunk_err = stream_get_contents( $pipes[2] );
			if ( is_string( $chunk_out ) ) {
				$stdout .= $chunk_out;
			}
			if ( is_string( $chunk_err ) ) {
				$stderr .= $chunk_err;
			}
			usleep( 5000 );
			$status = proc_get_status( $process );
		}

		if ( $status['running'] ) {
			$chunk_out = stream_get_contents( $pipes[1] );
			$chunk_err = stream_get_contents( $pipes[2] );
			if ( is_string( $chunk_out ) ) {
				$stdout .= $chunk_out;
			}
			if ( is_string( $chunk_err ) ) {
				$stderr .= $chunk_err;
			}
			$this->terminate_worker( $worker );

			$message = sprintf(
				'Worker timed out after %.2fs (%s). stdout=%s stderr=%s',
				$timeout_seconds,
				$worker['script'],
				$stdout,
				$stderr
			);

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test helper exception message.
			throw new RuntimeException( $message );
		}

		$rest_out = stream_get_contents( $pipes[1] );
		$rest_err = stream_get_contents( $pipes[2] );
		if ( is_string( $rest_out ) ) {
			$stdout .= $rest_out;
		}
		if ( is_string( $rest_err ) ) {
			$stderr .= $rest_err;
		}
		if ( is_resource( $pipes[1] ) ) {
			fclose( $pipes[1] );
		}
		if ( is_resource( $pipes[2] ) ) {
			fclose( $pipes[2] );
		}

		$close_code = proc_close( $process );
		$exit_code  = 0 <= $status['exitcode'] ? (int) $status['exitcode'] : $close_code;

		return array(
			'exit_code' => $exit_code,
			'stdout'    => $stdout,
			'stderr'    => $stderr,
		);
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Safely terminate a running worker subprocess and close its pipes.
	 *
	 * @param array{process?: mixed, pipes?: array<int, mixed>} $worker Worker handle from start_worker().
	 */
	protected function terminate_worker( array $worker ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI test subprocess cleanup.
		$process = $worker['process'] ?? null;
		if ( is_resource( $process ) ) {
			$status = proc_get_status( $process );
			if ( $status['running'] ) {
				proc_terminate( $process );
				$deadline = microtime( true ) + 0.5;
				while ( microtime( true ) < $deadline ) {
					$status = proc_get_status( $process );
					if ( ! $status['running'] ) {
						break;
					}
					usleep( 5000 );
				}
				if ( $status['running'] ) {
					proc_terminate( $process, 9 );
				}
			}
		}

		foreach ( $worker['pipes'] ?? array() as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}

		if ( is_resource( $process ) ) {
			proc_close( $process );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Allocate unique temporary IPC file paths, execute a callback, and remove every file in `finally`.
	 *
	 * Passes the paths as unpacked positional string arguments (`fn( string $a, string $b )`),
	 * or as a single `array` argument if the callback declares exactly one `array`-typed parameter.
	 *
	 * @template T
	 * @param int      $count    Number of temporary file paths to allocate.
	 * @param callable $callback Operation receiving the temporary file paths.
	 * @return T
	 */
	protected function with_temp_files( int $count, callable $callback ): mixed {
		$paths = array();
		$dir   = sys_get_temp_dir();
		$pid   = (int) getmypid();

		for ( $index = 0; $index < $count; ++$index ) {
			$paths[] = $dir . '/pwmlang-test-' . $pid . '-' . bin2hex( random_bytes( 8 ) ) . '-' . $index;
		}

		try {
			$reflection = new ReflectionFunction( Closure::fromCallable( $callback ) );
			$parameters = $reflection->getParameters();
			if ( 1 === count( $parameters ) ) {
				$type = $parameters[0]->getType();
				if ( $type instanceof ReflectionNamedType && 'array' === $type->getName() ) {
					return $callback( $paths );
				}
			}

			return $callback( ...$paths );
		} finally {
			foreach ( $paths as $path ) {
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
	}
}
