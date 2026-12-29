<?php
/**
 * Shared leak-free hook recording and filter scoping helpers for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

/**
 * Records WordPress lifecycle actions and scopes temporary filters with guaranteed `finally` cleanup.
 */
trait After_Commit_Assertion_Trait {

	/**
	 * Record every invocation of one or more WordPress actions during a callback.
	 *
	 * All listeners are removed in `finally` even if the callback throws.
	 *
	 * @param array<int, string> $hooks    Action hook names to record.
	 * @param callable(): mixed  $callback Operation under test.
	 * @return array<int, array{hook: string, args: array<int, mixed>}>
	 */
	protected function record_actions( array $hooks, callable $callback ): array {
		$events    = array();
		$listeners = array();

		foreach ( $hooks as $hook ) {
			$listener             = static function ( mixed ...$args ) use ( $hook, &$events ): void {
				$events[] = array(
					'hook' => $hook,
					'args' => $args,
				);
			};
			$listeners[ $hook ][] = $listener;
			add_action( $hook, $listener, 10, 20 );
		}

		try {
			$callback();
		} finally {
			foreach ( $listeners as $hook => $hook_listeners ) {
				foreach ( $hook_listeners as $listener ) {
					remove_action( $hook, $listener, 10 );
				}
			}
		}

		return $events;
	}

	/**
	 * Apply a temporary WordPress filter for the duration of a callback and always remove it in `finally`.
	 *
	 * @template T
	 * @param string        $hook          Filter hook name.
	 * @param callable      $filter        Filter callback.
	 * @param callable(): T $callback      Operation under test.
	 * @param int           $priority      Filter priority.
	 * @param int           $accepted_args Number of accepted arguments.
	 * @return T
	 */
	protected function with_filter(
		string $hook,
		callable $filter,
		callable $callback,
		int $priority = 10,
		int $accepted_args = 1
	): mixed {
		add_filter( $hook, $filter, $priority, $accepted_args );
		try {
			return $callback();
		} finally {
			remove_filter( $hook, $filter, $priority );
		}
	}
}
