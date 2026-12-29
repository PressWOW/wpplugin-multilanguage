<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use DomainException;
use Throwable;

final class Option_Registry {

	private ?Closure $filter;
	/** @var array<string, Option_Definition>|null */
	private ?array $definitions = null;
	/** @var array<int, array{code: string, message: string}> */
	private array $errors = array();

	public function __construct( ?callable $filter = null ) {
		$this->filter = null === $filter ? null : $filter( ... );
	}

	/** @return array<string, Option_Definition> */
	public function all(): array {
		if ( null !== $this->definitions ) {
			return $this->definitions;
		}
		$core = array_map( static fn( string $name ): Option_Definition => new Option_Definition( $name, '', 'string' ), array( 'blogname', 'blogdescription', 'date_format', 'time_format' ) );
		try {
			$filtered = null !== $this->filter ? ( $this->filter )( $core ) : ( function_exists( 'apply_filters' ) ? apply_filters( 'pwmlang_option_paths', $core ) : $core );
			if ( ! is_array( $filtered ) ) {
				throw new DomainException( 'The pwmlang_option_paths filter must return an array.' );
			}
		} catch ( Throwable $error ) {
			$this->record_error( 'filter_failure', $error->getMessage() );
			$filtered = array();
		}
		$definitions = array();
		foreach ( array_merge( $core, $filtered ) as $registration ) {
			try {
				$definition = $this->normalize( $registration );
			} catch ( Throwable $error ) {
				$this->record_error( 'invalid_registration', $error->getMessage() );
				continue;
			}
			foreach ( $definitions as $existing ) {
				if ( $definition->overlaps( $existing ) ) {
					if ( ! $definition->compatible_with( $existing ) ) {
						$this->record_error( 'incompatible_registration', 'Language-aware option registrations cannot overlap incompatibly.' );
					}
					continue 2;
				}
			}
			$definitions[ $definition->key() ] = $definition;
		}
		$this->definitions = $definitions;
		return $definitions;
	}

	public function refresh(): void {
		$this->definitions = null;
		$this->errors      = array();
	}

	/** @return array<int, array{code: string, message: string}> */
	public function errors(): array {
		$this->all();
		return $this->errors;
	}

	private function normalize( mixed $registration ): Option_Definition {
		if ( $registration instanceof Option_Definition ) {
			return $registration;
		}
		if ( ! is_array( $registration ) || ! is_string( $registration['option'] ?? null ) ) {
			throw new DomainException( 'Language-aware option registrations require an option name.' );
		}
		if ( isset( $registration['path'] ) && ! is_string( $registration['path'] ) ) {
			throw new DomainException( 'Language-aware option paths must be strings.' );
		}
		if ( isset( $registration['type'] ) && ! is_string( $registration['type'] ) ) {
			throw new DomainException( 'Language-aware option types must be strings.' );
		}
		if ( isset( $registration['validator'] ) && ! is_callable( $registration['validator'] ) ) {
			throw new DomainException( 'Language-aware option validators must be callable.' );
		}
		return new Option_Definition( $registration['option'], $registration['path'] ?? '', $registration['type'] ?? 'mixed', $registration['validator'] ?? null );
	}

	private function record_error( string $code, string $message ): void {
		$this->errors[] = array(
			'code'    => $code,
			'message' => $message,
		);
	}
}
