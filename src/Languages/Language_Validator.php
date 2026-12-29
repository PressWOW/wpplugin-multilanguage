<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use Closure;
use DomainException;

final class Language_Validator {

	private Closure $text_sanitizer;
	private Closure $locale_sanitizer;

	/**
	 * @param callable(string): string|null $text_sanitizer
	 * @param callable(string): string|null $locale_sanitizer
	 */
	public function __construct( private Flag_Registry $flags, ?callable $text_sanitizer = null, ?callable $locale_sanitizer = null ) {
		$this->text_sanitizer   = Closure::fromCallable( $text_sanitizer ?? 'sanitize_text_field' );
		$this->locale_sanitizer = Closure::fromCallable( $locale_sanitizer ?? 'sanitize_locale_name' );
	}

	public static function is_valid_code( string $code ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $code );
	}

	/** @param array<string, mixed> $data */
	public function hydrate_stored( string $code, array $data ): Language {
		$locale      = $data['locale'] ?? null;
		$name        = $data['name'] ?? null;
		$native_name = $data['native_name'] ?? null;
		$direction   = $data['direction'] ?? null;
		$position    = $data['position'] ?? null;
		$active      = $data['active'] ?? null;
		$flag        = $data['flag'] ?? '';
		if ( self::is_valid_code( $code ) && is_string( $locale ) && '' !== $locale && 1 === preg_match( '/^[A-Za-z0-9_-]+$/D', $locale ) && self::is_clean_text( $name ) && self::is_clean_text( $native_name ) && ( 'ltr' === $direction || 'rtl' === $direction ) && is_int( $position ) && 0 <= $position && is_bool( $active ) && is_string( $flag ) ) {
			return new Language( $code, $locale, $name, $native_name, $direction, $position, $active, $this->flags->supports( $flag ) ? $flag : '' );
		}
		return $this->validate( array_merge( $data, array( 'code' => $code ) ) );
	}

	/** @param array<string, mixed> $data */
	public function validate( array $data ): Language {
		$code        = $this->validate_code( $data['code'] ?? '' );
		$locale      = ( $this->locale_sanitizer )( (string) ( $data['locale'] ?? '' ) );
		$name        = ( $this->text_sanitizer )( (string) ( $data['name'] ?? '' ) );
		$native_name = ( $this->text_sanitizer )( (string) ( $data['native_name'] ?? '' ) );
		$direction   = (string) ( $data['direction'] ?? '' );
		$position    = filter_var( $data['position'] ?? null, FILTER_VALIDATE_INT );
		$active      = match ( $data['active'] ?? null ) {
			true, 1, '1'  => true,
			false, 0, '0' => false,
			default       => throw new DomainException( 'The language active state must be boolean.' ),
		};
		$flag = strtolower( ( $this->text_sanitizer )( (string) ( $data['flag'] ?? '' ) ) );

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
		return new Language( $code, $locale, $name, $native_name, $direction, $position, $active, $this->flags->supports( $flag ) ? $flag : '' );
	}

	public function validate_code( mixed $code ): string {
		$code = (string) $code;
		return self::is_valid_code( $code ) ? $code : throw new DomainException( 'Language codes must contain exactly two lowercase letters.' );
	}

	private static function is_clean_text( mixed $value ): bool {
		return is_string( $value ) && '' !== $value && trim( $value ) === $value && ! str_contains( $value, '  ' ) && 1 !== preg_match( '/[\x00-\x1F\x7F<>]/', $value );
	}
}
