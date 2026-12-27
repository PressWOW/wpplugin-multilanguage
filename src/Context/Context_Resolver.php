<?php
/**
 * Request language context resolution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

use Closure;
use DomainException;

/**
 * Resolves the first valid source in the frozen priority order.
 */
final class Context_Resolver {

	private Closure $language_exists;

	private Closure $default_language;

	private Query_Guard $query_guard;

	/**
	 * Constructor.
	 *
	 * @param callable(string): bool $language_exists  Registry lookup.
	 * @param callable(): string     $default_language Default lookup.
	 */
	public function __construct(
		callable $language_exists,
		callable $default_language,
		Query_Guard $query_guard
	) {
		$this->language_exists  = Closure::fromCallable( $language_exists );
		$this->default_language = Closure::fromCallable( $default_language );
		$this->query_guard      = $query_guard;
	}

	/**
	 * Resolve explicit, folder, admin, object, then default context.
	 *
	 * @param array<string, mixed> $source_metadata Source-specific untrusted metadata.
	 */
	public function resolve(
		?string $explicit = null,
		?string $folder = null,
		?string $admin = null,
		?string $object_language = null,
		array $source_metadata = array(),
		bool $internal = false,
		bool $admin_request = false,
		bool $authenticated_rest = false,
		bool $can_edit = false
	): Language_Context {
		if ( null !== $explicit ) {
			if ( in_array( $explicit, array( '', 'all' ), true ) ) {
				if ( ! $this->query_guard->allows_all_languages( $internal, $admin_request, $authenticated_rest, $can_edit ) ) {
					throw new DomainException( 'The explicit all-language context requires an authorized editing boundary.' );
				}

				return new Language_Context( null, true, 'explicit', $this->metadata_for( 'explicit', $source_metadata ) );
			}

			if ( ! $this->is_registered( $explicit ) ) {
				throw new DomainException( 'The explicit language is not registered.' );
			}

			return new Language_Context( $explicit, false, 'explicit', $this->metadata_for( 'explicit', $source_metadata ) );
		}

		if ( null !== $folder && $this->is_registered( $folder ) ) {
			return new Language_Context( $folder, false, 'folder', $this->metadata_for( 'folder', $source_metadata ) );
		}

		if ( 'all' === $admin ) {
			if ( ! $this->query_guard->allows_all_languages( $internal, $admin_request, $authenticated_rest, $can_edit ) ) {
				throw new DomainException( 'The all-language admin context requires an authorized editing boundary.' );
			}

			return new Language_Context( null, true, 'admin', $this->metadata_for( 'admin', $source_metadata ) );
		}

		foreach (
			array(
				'admin'  => $admin,
				'object' => $object_language,
			) as $source => $code
		) {
			if ( null !== $code && $this->is_registered( $code ) ) {
				return new Language_Context( $code, false, $source, $this->metadata_for( $source, $source_metadata ) );
			}
		}

		$default = ( $this->default_language )();

		return new Language_Context(
			$this->is_registered( $default ) ? $default : null,
			false,
			'default',
			$this->metadata_for( 'default', $source_metadata )
		);
	}

	/**
	 * Require canonical shape before consulting the registry.
	 */
	private function is_registered( string $code ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $code ) && ( $this->language_exists )( $code );
	}

	/**
	 * Return one source's scalar metadata.
	 *
	 * @param array<string, mixed> $source_metadata Source metadata map.
	 * @return array<string, scalar|null>
	 */
	private function metadata_for( string $source, array $source_metadata ): array {
		$metadata = $source_metadata[ $source ] ?? array();

		if ( ! is_array( $metadata ) ) {
			throw new DomainException( 'Language context metadata must be grouped by source.' );
		}

		foreach ( $metadata as $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				throw new DomainException( 'Language context metadata values must be scalar or null.' );
			}
		}

		return $metadata;
	}
}
