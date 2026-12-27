<?php
/**
 * Explicit language-aware option registry.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use DomainException;
use Throwable;

/**
 * Owns built-ins and accepts only validated explicit registrations.
 */
final class Option_Registry {

	private ?Closure $filter;

	/** @var array<string, Option_Definition>|null */
	private ?array $definitions = null;

	/**
	 * Rejected integration registrations.
	 *
	 * @var array<int, array{code: string, message: string}>
	 */
	private array $errors = array();

	public function __construct( ?callable $filter = null ) {
		$this->filter = null === $filter ? null : Closure::fromCallable( $filter );
	}

	/**
	 * Return all definitions in stable registration order.
	 *
	 * @return array<string, Option_Definition>
	 */
	public function all(): array {
		if ( null !== $this->definitions ) {
			return $this->definitions;
		}

		$core = array(
			new Option_Definition( 'blogname', '', 'string' ),
			new Option_Definition( 'blogdescription', '', 'string' ),
			new Option_Definition( 'date_format', '', 'string' ),
			new Option_Definition( 'time_format', '', 'string' ),
		);
		try {
			$filtered = $this->apply_filter( $core );
		} catch ( Throwable $error ) {
			$this->record_error( 'filter_failure', $error->getMessage() );
			$filtered = array();
		}
		$registrations = array_merge( $core, $filtered );
		$definitions   = array();

		foreach ( $registrations as $registration ) {
			try {
				$definition = $this->normalize( $registration );
			} catch ( Throwable $error ) {
				$this->record_error( 'invalid_registration', $error->getMessage() );
				continue;
			}
			foreach ( $definitions as $existing ) {
				if ( ! $definition->overlaps( $existing ) ) {
					continue;
				}
				if ( $definition->compatible_with( $existing ) ) {
					continue 2;
				}
				$this->record_error(
					'incompatible_registration',
					'Language-aware option registrations cannot overlap incompatibly.'
				);
				continue 2;
			}
			$definitions[ $definition->key() ] = $definition;
		}

		$this->definitions = $definitions;

		return $definitions;
	}

	/**
	 * Return definitions for one explicitly registered option.
	 *
	 * @return array<int, Option_Definition>
	 */
	public function for_option( string $option ): array {
		return array_values(
			array_filter(
				$this->all(),
				static fn( Option_Definition $definition ): bool => $option === $definition->option()
			)
		);
	}

	/**
	 * Clear the request-local registration cache.
	 */
	public function refresh(): void {
		$this->definitions = null;
		$this->errors      = array();
	}

	/**
	 * Return deterministic integration errors without interrupting the plugin.
	 *
	 * @return array<int, array{code: string, message: string}>
	 */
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

		return new Option_Definition(
			$registration['option'],
			$registration['path'] ?? '',
			$registration['type'] ?? 'mixed',
			$registration['validator'] ?? null
		);
	}

	/**
	 * @param array<int, mixed> $registrations Registrations.
	 * @return array<int, mixed>
	 */
	private function apply_filter( array $registrations ): array {
		if ( null !== $this->filter ) {
			$filtered = ( $this->filter )( $registrations );
		} elseif ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters explicitly registered language-aware option paths.
			 *
			 * @param array<int, mixed> $registrations Option-path registrations.
			 */
			$filtered = apply_filters( 'pwmlang_option_paths', $registrations );
		} else {
			$filtered = $registrations;
		}

		if ( ! is_array( $filtered ) ) {
			throw new DomainException( 'The pwmlang_option_paths filter must return an array.' );
		}

		return $filtered;
	}

	private function record_error( string $code, string $message ): void {
		$this->errors[] = array(
			'code'    => $code,
			'message' => $message,
		);
	}
}
