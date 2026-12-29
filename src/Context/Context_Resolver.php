<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Context;

use Closure;
use DomainException;

final class Context_Resolver {

	private Closure $language_exists;
	private Closure $default_language;

	/**
	 * @param callable(string): bool $language_exists  Registry lookup.
	 * @param callable(): string     $default_language Default lookup.
	 */
	public function __construct( callable $language_exists, callable $default_language, private Query_Guard $query_guard ) {
		$this->language_exists  = $language_exists( ... );
		$this->default_language = $default_language( ... );
	}

	/** @param array<string, mixed> $source_metadata Source-specific untrusted metadata. */
	public function resolve( ?string $explicit = null, ?string $folder = null, ?string $admin = null, ?string $object_language = null, array $source_metadata = array(), bool $internal = false, bool $admin_request = false, bool $authenticated_rest = false, bool $can_edit = false ): Language_Context {
		$can_all = $this->query_guard->allows_all_languages( $internal, $admin_request, $authenticated_rest, $can_edit );

		if ( null !== $explicit ) {
			if ( '' === $explicit || 'all' === $explicit ) {
				if ( ! $can_all ) {
					throw new DomainException( 'The explicit all-language context requires an authorized editing boundary.' );
				}
				return $this->context( null, true, 'explicit', $source_metadata );
			}
			if ( ! $this->is_registered( $explicit ) ) {
				throw new DomainException( 'The explicit language is not registered.' );
			}
			return $this->context( $explicit, false, 'explicit', $source_metadata );
		}

		$candidates = array(
			'folder' => $folder,
			'admin'  => $admin,
			'object' => $object_language,
		);
		foreach ( $candidates as $source => $code ) {
			if ( 'admin' === $source && 'all' === $code ) {
				if ( ! $can_all ) {
					throw new DomainException( 'The all-language admin context requires an authorized editing boundary.' );
				}
				return $this->context( null, true, 'admin', $source_metadata );
			}
			if ( null !== $code && $this->is_registered( $code ) ) {
				return $this->context( $code, false, $source, $source_metadata );
			}
		}

		$default = ( $this->default_language )();

		return $this->context( $this->is_registered( $default ) ? $default : null, false, 'default', $source_metadata );
	}

	private function is_registered( string $code ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $code ) && ( $this->language_exists )( $code );
	}

	/** @param array<string, mixed> $source_metadata Source metadata map. */
	private function context( ?string $code, bool $all, string $source, array $source_metadata ): Language_Context {
		$metadata = $source_metadata[ $source ] ?? array();
		if ( ! is_array( $metadata ) ) {
			throw new DomainException( 'Language context metadata must be grouped by source.' );
		}
		foreach ( $metadata as $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				throw new DomainException( 'Language context metadata values must be scalar or null.' );
			}
		}

		return new Language_Context( $code, $all, $source, $metadata );
	}
}
