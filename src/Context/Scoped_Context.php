<?php
/**
 * Scoped language context.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

/**
 * Provides nested, exception-safe temporary contexts.
 */
final class Scoped_Context {
	private Language_Context $request_context;

	/** @var array<int, array{id: int, context: Language_Context}> */
	private array $operation_scopes = array();

	private int $next_scope_id = 1;

	/**
	 * Constructor.
	 */
	public function __construct( Language_Context $current ) {
		$this->request_context = $current;
	}

	/**
	 * Return the current request-local value.
	 */
	public function current(): Language_Context {
		$scope = end( $this->operation_scopes );

		return false === $scope ? $this->request_context : $scope['context'];
	}

	/**
	 * Adopt the canonical context resolved for the current request.
	 */
	public function replace( Language_Context $context ): void {
		$this->request_context = $context;
	}

	/**
	 * Execute in one exact language and restore the prior context.
	 *
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function with_language( string $code, callable $callback ): mixed {
		return $this->within_context( new Language_Context( $code, false, 'scoped' ), $callback );
	}

	/**
	 * Execute without language filtering and restore the prior context.
	 *
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function with_all_languages( callable $callback ): mixed {
		return $this->within_context( new Language_Context( null, true, 'scoped' ), $callback );
	}

	/**
	 * Execute inside one exact operation context and restore the prior scope.
	 *
	 * @template T
	 * @param Language_Context $context  Operation context.
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function within_context( Language_Context $context, callable $callback ): mixed {
		$scope_id                 = $this->next_scope_id++;
		$this->operation_scopes[] = array(
			'id'      => $scope_id,
			'context' => $context,
		);

		try {
			return $callback();
		} finally {
			$scope = array_pop( $this->operation_scopes );
			if ( $scope_id !== $scope['id'] ) {
				throw new \LogicException( 'Language context operation scopes must close in stack order.' );
			}
		}
	}
}
