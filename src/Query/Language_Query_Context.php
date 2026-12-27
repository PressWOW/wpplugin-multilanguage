<?php
/**
 * Query language resolution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use DomainException;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

/**
 * Resolves untrusted query values without granting an all-language bypass.
 */
final class Language_Query_Context {

	public function __construct(
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Context_Resolver $resolver,
		private Scoped_Context $scoped
	) {}

	/**
	 * Resolve a query value and boundary to an immutable context.
	 */
	public function resolve( bool $has_value, mixed $value, bool $rest, bool $can_edit ): Language_Context {
		$admin = is_admin() && ! $rest;
		if ( $has_value ) {
			$code = is_string( $value ) ? strtolower( trim( $value ) ) : '';
			if (
				! in_array( $code, array( '', 'all' ), true )
				&& 1 !== preg_match( '/^[a-z]{2}$/D', $code )
			) {
				return new Language_Context( null, false, 'invalid' );
			}
			if ( ! in_array( $code, array( '', 'all' ), true ) ) {
				$code = $this->availability->canonical_code( $code );
				if ( null === $this->languages->get( $code ) ) {
					return new Language_Context( null, false, 'invalid' );
				}
			}
			try {
				return $this->resolver->resolve(
					$code,
					null,
					null,
					null,
					array(),
					false,
					$admin,
					$rest && is_user_logged_in(),
					$can_edit
				);
			} catch ( DomainException $error ) {
				unset( $error );
				$current = $this->current();

				return $current->all_languages ? $this->resolver->resolve() : $current;
			}
		}

		$current = $this->current();
		if ( $admin && 'default' === $current->source ) {
			try {
				return $this->resolver->resolve( null, null, 'all', null, array(), false, true, false, $can_edit );
			} catch ( DomainException $error ) {
				unset( $error );
			}
		}

		return $current;
	}

	/**
	 * Whether the selected registered language is active.
	 */
	public function is_active( Language_Context $context ): bool {
		if ( null === $context->code ) {
			return true;
		}

		$language = $this->languages->get( $context->code );

		return null !== $language && $language->active;
	}

	public function scoped(): Scoped_Context {
		return $this->scoped;
	}

	/**
	 * Return active language codes in catalog order.
	 *
	 * @return array<int, string>
	 */
	public function active_codes(): array {
		return array_keys( $this->languages->all( true ) );
	}

	/**
	 * Return every storage code valid for all active languages.
	 *
	 * @return array<int, string>
	 */
	public function active_storage_codes(): array {
		$codes = array();
		foreach ( $this->active_codes() as $code ) {
			foreach ( $this->storage_codes( $code ) as $storage_code ) {
				$codes[ $storage_code ] = $storage_code;
			}
		}

		return array_values( $codes );
	}

	/**
	 * Return storage values valid for one canonical request code.
	 *
	 * @return array<int, string>
	 */
	public function storage_codes( string $code ): array {
		return $this->availability->storage_codes( $code );
	}

	public function default_code(): string {
		return $this->languages->default()->code ?? '';
	}

	/**
	 * Refresh the default lazily while preserving folder/admin/scoped state.
	 */
	private function current(): Language_Context {
		$current = $this->scoped->current();

		return 'default' === $current->source ? $this->resolver->resolve() : $current;
	}
}
