<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use DomainException;
use Throwable;

final class Option_Definition {

	private ?Closure $validator;
	/** @var array<int, string> */
	private array $segments;

	public function __construct( private string $option, private string $path = '', private string $type = 'mixed', ?callable $validator = null ) {
		$error = match ( true ) {
			1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/D', $this->option ) => 'Language-aware options require a valid option name.',
			str_starts_with( strtolower( $this->option ), 'pwmlang_' ) => 'PressWOW Multi-Language internal options are reserved.',
			'' !== $this->path && 1 !== preg_match( '/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D', $this->path ) => 'Language-aware options require a valid nested path.',
			! in_array( $this->type, array( 'mixed', 'string', 'integer', 'double', 'boolean', 'array', 'object', 'null' ), true ) => 'Language-aware options require a supported value type.',
			default => null,
		};
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static validation message.
			throw new DomainException( $error );
		}
		$this->validator = null === $validator ? null : Closure::fromCallable( $validator );
		$this->segments  = '' === $this->path ? array() : explode( '.', $this->path );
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

	public function accepts( mixed $value ): bool {
		if ( 'mixed' !== $this->type && ( null === $value ? 'null' : gettype( $value ) ) !== $this->type ) {
			return false;
		}
		try {
			return null === $this->validator || true === ( $this->validator )( $value );
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @return array{bool, mixed} */
	public function extract( mixed $option_value ): array {
		$value = $option_value;
		foreach ( $this->segments as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return array( false, null );
			}
			$value = $value[ $segment ];
		}
		return array( true, $value );
	}

	public function inject( mixed $option_value, mixed $translated_value ): mixed {
		$cursor = &$option_value;
		foreach ( $this->segments as $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return $option_value;
			}
			$cursor = &$cursor[ $segment ];
		}
		$cursor = $translated_value;
		return $option_value;
	}

	public function compatible_with( self $other ): bool {
		return $this->option === $other->option && $this->path === $other->path && $this->type === $other->type && $this->validator === $other->validator;
	}

	public function overlaps( self $other ): bool {
		return $this->option === $other->option && ( $this->path === $other->path || '' === $this->path || '' === $other->path || str_starts_with( $this->path . '.', $other->path . '.' ) || str_starts_with( $other->path . '.', $this->path . '.' ) );
	}
}
