<?php
/**
 * Language input validation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use Closure;
use DomainException;

/**
 * Converts untrusted settings input to immutable language values.
 */
final class Language_Validator {

	private Closure $text_sanitizer;

	private Closure $locale_sanitizer;

	/**
	 * Constructor.
	 *
	 * @param callable(string): string|null $text_sanitizer Unit-test seam.
	 * @param callable(string): string|null $locale_sanitizer WordPress locale sanitizer seam.
	 */
	public function __construct(
		private Flag_Registry $flags,
		?callable $text_sanitizer = null,
		?callable $locale_sanitizer = null
	) {
		$this->text_sanitizer   = Closure::fromCallable( $text_sanitizer ?? 'sanitize_text_field' );
		$this->locale_sanitizer = Closure::fromCallable( $locale_sanitizer ?? 'sanitize_locale_name' );
	}

	/**
	 * Validate and sanitize one complete language record.
	 *
	 * @param array<string, mixed> $data Untrusted language data.
	 */
	public function validate( array $data ): Language {
		$code        = $this->validate_code( $data['code'] ?? '' );
		$locale      = ( $this->locale_sanitizer )( (string) ( $data['locale'] ?? '' ) );
		$name        = ( $this->text_sanitizer )( (string) ( $data['name'] ?? '' ) );
		$native_name = ( $this->text_sanitizer )( (string) ( $data['native_name'] ?? '' ) );
		$direction   = (string) ( $data['direction'] ?? '' );
		$position    = filter_var( $data['position'] ?? null, FILTER_VALIDATE_INT );
		$active      = $this->validate_boolean( $data['active'] ?? null );
		$flag        = strtolower( ( $this->text_sanitizer )( (string) ( $data['flag'] ?? '' ) ) );

		if ( '' === $locale ) {
			throw new DomainException( 'The language locale cannot be empty after sanitization.' );
		}

		if ( '' === $name || '' === $native_name ) {
			throw new DomainException( 'Language names cannot be empty.' );
		}

		if ( ! in_array( $direction, array( 'ltr', 'rtl' ), true ) ) {
			throw new DomainException( 'The language direction is invalid.' );
		}

		if ( false === $position || 0 > $position ) {
			throw new DomainException( 'The language position must be a non-negative integer.' );
		}

		return new Language(
			$code,
			$locale,
			$name,
			$native_name,
			$direction,
			$position,
			$active,
			$this->flags->supports( $flag ) ? $flag : ''
		);
	}

	/**
	 * Validate the canonical two-character code.
	 */
	public function validate_code( mixed $code ): string {
		$code = (string) $code;

		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			throw new DomainException( 'Language codes must contain exactly two lowercase letters.' );
		}

		return $code;
	}

	/**
	 * Validate explicit boolean representations without PHP truthiness.
	 */
	private function validate_boolean( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( in_array( $value, array( 0, '0' ), true ) ) {
			return false;
		}

		if ( in_array( $value, array( 1, '1' ), true ) ) {
			return true;
		}

		throw new DomainException( 'The language active state must be boolean.' );
	}
}
