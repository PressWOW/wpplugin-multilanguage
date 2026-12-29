<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

use LogicException;

final class Scoped_Context {

	/** @var array<int, Language_Context> */
	private array $operation_scopes = array();
	private int $next_scope_id      = 1;

	public function __construct( private Language_Context $request_context ) {}

	public function current(): Language_Context {
		return array() === $this->operation_scopes ? $this->request_context : $this->operation_scopes[ array_key_last( $this->operation_scopes ) ];
	}

	public function replace( Language_Context $context ): void {
		$this->request_context = $context;
	}

	/**
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function with_language( string $code, callable $callback ): mixed {
		return $this->within_context( new Language_Context( $code, false, 'scoped' ), $callback );
	}

	/**
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function with_all_languages( callable $callback ): mixed {
		return $this->within_context( new Language_Context( null, true, 'scoped' ), $callback );
	}

	/**
	 * @template T
	 * @param callable(): T $callback Operation.
	 * @return T
	 */
	public function within_context( Language_Context $context, callable $callback ): mixed {
		$scope_id                            = $this->next_scope_id++;
		$this->operation_scopes[ $scope_id ] = $context;
		try {
			return $callback();
		} finally {
			if ( array_key_last( $this->operation_scopes ) !== $scope_id ) {
				throw new LogicException( 'Language context operation scopes must close in stack order.' );
			}
			unset( $this->operation_scopes[ $scope_id ] );
		}
	}
}
