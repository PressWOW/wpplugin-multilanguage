<?php
/**
 * Explicit language-aware option definition.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use DomainException;
use Throwable;

/**
 * Validates one whole option or one explicitly named nested path.
 */
final class Option_Definition {

	private ?Closure $validator;

	/**
	 * Constructor.
	 *
	 * @param callable|null $validator Optional external-value validator.
	 */
	public function __construct(
		private string $option,
		private string $path = '',
		private string $type = 'mixed',
		?callable $validator = null
	) {
		if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/D', $this->option ) ) {
			throw new DomainException( 'Language-aware options require a valid option name.' );
		}
		if ( str_starts_with( strtolower( $this->option ), 'pwmlang_' ) ) {
			throw new DomainException( 'PressWOW Multi-Language internal options are reserved.' );
		}
		if ( '' !== $this->path && 1 !== preg_match( '/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D', $this->path ) ) {
			throw new DomainException( 'Language-aware options require a valid nested path.' );
		}
		if ( ! in_array( $this->type, array( 'mixed', 'string', 'integer', 'double', 'boolean', 'array', 'object', 'null' ), true ) ) {
			throw new DomainException( 'Language-aware options require a supported value type.' );
		}

		$this->validator = null === $validator ? null : Closure::fromCallable( $validator );
	}

	public function option(): string {
		return $this->option;
	}

	public function path(): string {
		return $this->path;
	}

	public function type(): string {
		return $this->type;
	}

	public function key(): string {
		return '' === $this->path ? $this->option : $this->option . ':' . $this->path;
	}

	/**
	 * Determine whether a submitted value meets this explicit contract.
	 */
	public function accepts( mixed $value ): bool {
		$actual_type = null === $value ? 'null' : gettype( $value );
		if ( 'mixed' !== $this->type && $actual_type !== $this->type ) {
			return false;
		}
		if ( null === $this->validator ) {
			return true;
		}

		try {
			return true === ( $this->validator )( $value );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Read this definition's value from a whole option.
	 *
	 * @return array{bool, mixed}
	 */
	public function extract( mixed $option_value ): array {
		if ( '' === $this->path ) {
			return array( true, $option_value );
		}
		if ( ! is_array( $option_value ) ) {
			return array( false, null );
		}

		$value = $option_value;
		foreach ( explode( '.', $this->path ) as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return array( false, null );
			}
			$value = $value[ $segment ];
		}

		return array( true, $value );
	}

	/**
	 * Replace only this definition's value in a whole option.
	 */
	public function inject( mixed $option_value, mixed $translated_value ): mixed {
		if ( '' === $this->path ) {
			return $translated_value;
		}
		if ( ! is_array( $option_value ) ) {
			return $option_value;
		}

		$segments = explode( '.', $this->path );
		$cursor   = &$option_value;
		foreach ( $segments as $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return $option_value;
			}
			$cursor = &$cursor[ $segment ];
		}
		$cursor = $translated_value;

		return $option_value;
	}

	public function compatible_with( self $other ): bool {
		return $this->option === $other->option
		&& $this->path === $other->path
		&& $this->type === $other->type
		&& $this->validator === $other->validator;
	}

	public function overlaps( self $other ): bool {
		if ( $this->option !== $other->option ) {
			return false;
		}
		if ( $this->path === $other->path ) {
			return true;
		}
		if ( '' === $this->path || '' === $other->path ) {
			return true;
		}

		return str_starts_with( $this->path . '.', $other->path . '.' )
		|| str_starts_with( $other->path . '.', $this->path . '.' );
	}
}
