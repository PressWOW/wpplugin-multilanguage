<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Options\{Multilingual_Settings_Validator, Settings_Repository};

final class Language_Commands {

	private ?Closure $default_transition;

	public function __construct( private Language_Validator $validator, private Settings_Repository $settings, private Multilingual_Settings_Validator $settings_validator, ?callable $default_transition = null ) {
		$this->default_transition = null === $default_transition ? null : Closure::fromCallable( $default_transition );
	}
	/** @return array<string, mixed> */
	public static function normalize_settings( mixed $value ): array {
		$settings                           = is_array( $value ) ? $value : array();
		$settings['languages']              = is_array( $settings['languages'] ?? null ) ? $settings['languages'] : array();
		$settings['default_language']       = isset( $settings['default_language'] ) ? (string) $settings['default_language'] : '';
		$settings['language_mutations']     = is_array( $settings['language_mutations'] ?? null ) ? $settings['language_mutations'] : array();
		$settings['retired_language_codes'] = is_array( $settings['retired_language_codes'] ?? null ) ? $settings['retired_language_codes'] : array();
		return $settings;
	}
	/** @param array<string, mixed> $settings */
	public static function assert_language_exists( array $settings, string $code ): void {
		if ( ! is_array( $settings['languages'][ $code ] ?? null ) ) {
			throw new DomainException( 'The language is not registered.' );
		}
	}
	public static function assert_active_code_allowed( string $code, bool $active ): void {
		/** Filters whether a language code may become active. */
		if ( $active && ! apply_filters( 'pwmlang_allow_language_activation', true, $code ) ) {
			throw new DomainException( 'That language code conflicts with an existing first URL path segment.' );
		}
	}
	/**
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation
	 * @param callable(string, string): (callable(): void)|null                                $companion
	 * @return T
	 */
	public static function mutate_settings( Settings_Repository $settings, Multilingual_Settings_Validator $validator, callable $operation, ?callable $companion = null ): mixed {
		$wrapped = static function ( array $raw ) use ( $operation ): array {
			$mutation             = $operation( self::normalize_settings( $raw ) );
			$mutation['settings'] = self::normalize_settings( $mutation['settings'] );
			return $mutation;
		};
		return null === $companion
		? $settings->mutate( $wrapped, array( $validator, 'validate' ) )
		: $settings->mutate_with_companion( $wrapped, array( $validator, 'validate' ), static fn( array $prev, array $next ): callable => $companion( (string) ( $prev['default_language'] ?? '' ), (string) ( $next['default_language'] ?? '' ) ) );
	}
	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $transform
	 * @param callable(string, string): (callable(): void)|null    $companion
	 */
	public static function commit_settings( Settings_Repository $settings, Multilingual_Settings_Validator $validator, callable $transform, ?callable $companion = null ): void {
		$op = static fn( array $state ): array => array(
			'settings' => $transform( $state ),
			'result'   => null,
		);
		self::mutate_settings( $settings, $validator, $op, $companion );
	}
	/**
	 * @param callable(): void|null $companion
	 * @return (callable(string, string): (callable(): void))|null
	 */
	public static function wrap_void_companion( ?callable $companion ): ?callable {
		return null === $companion ? null : static function () use ( $companion ): callable {
			$companion();
			return static function (): void {};
		};
	}
	/** @param array<string, mixed> $data */
	public function add( array $data, ?callable $companion = null ): Language {
		$language = $this->validator->validate( $data );
		$op       = static function ( array $settings, Language_Mutation_View $view ) use ( $language ): array {
			if ( isset( $settings['languages'][ $language->code ] ) || $view->target_is_reserved( $language->code ) ) {
				throw new DomainException( 'That language code is already registered or reserved.' );
			}
			self::assert_active_code_allowed( $language->code, $language->active );
			$settings['languages'][ $language->code ] = $language->to_array();
			$settings['retired_language_codes']       = array_values( array_diff( $settings['retired_language_codes'], array( $language->code ) ) );
			return $settings;
		};
		$this->commit( $op, null === $companion ? null : self::wrap_void_companion( static fn() => $companion( $language ) ) );
		return $language;
	}
	/** @param array<string, mixed> $changes */
	public function update( string $code, array $changes ): Language {
		$result = null;
		$op     = function ( array $settings, Language_Mutation_View $view, string $code ) use ( $changes, &$result ): array {
			if ( array_key_exists( 'active', $changes ) ) {
				throw new DomainException( 'Language activation changes must use the activation operation.' );
			}
			if ( isset( $changes['code'] ) && $code !== $changes['code'] ) {
				throw new DomainException( 'Language code changes must use the staged mutation operation.' );
			}
			$result                         = $this->validator->validate( array_merge( $settings['languages'][ $code ], $changes, array( 'code' => $code ) ) );
			$settings['languages'][ $code ] = $result->to_array();
			return $settings;
		};
		$this->commit_mutable( $code, $op );
		/** @var Language $result */
		return $result;
	}
	/** @param array<int, string> $codes */
	public function reorder( array $codes ): void {
		$op = static function ( array $settings, Language_Mutation_View $view ) use ( $codes ): array {
			$existing = array_keys( $settings['languages'] );
			if ( count( $codes ) !== count( array_unique( $codes ) ) || array() !== array_diff( $existing, $codes ) || array() !== array_diff( $codes, $existing ) ) {
				throw new DomainException( 'The language order must contain every registered language exactly once.' );
			}
			foreach ( $codes as $position => $code ) {
				$view->assert_not_frozen( $code );
				$settings['languages'][ $code ]['position'] = $position;
			}
			return $settings;
		};
		$this->commit( $op );
	}
	public function activate( string $code, bool $active, ?callable $companion = null ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code ) use ( $active ): array {
			self::assert_active_code_allowed( $code, $active );
			if ( ! $active && $code === $settings['default_language'] ) {
				throw new DomainException( 'Select another active default before disabling this language.' );
			}
			if ( ! $active && $view->replacement_is_reserved( $code ) ) {
				throw new DomainException( 'A language reserved as a deletion replacement cannot be disabled.' );
			}
			$settings['languages'][ $code ]['active'] = $active;
			return $settings;
		};
		$this->commit_mutable( $code, $op, self::wrap_void_companion( $companion ) );
	}
	public function set_default( string $code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code ): array {
			if ( empty( $settings['languages'][ $code ]['active'] ) || $view->is_deleting( $code ) ) {
				throw new DomainException( 'The default language must be active and available for writes.' );
			}
			$settings['default_language'] = $code;
			return $settings;
		};
		$this->commit_mutable( $code, $op, $this->default_transition );
	}
	/**
	 * @param callable(array<string, mixed>, Language_Mutation_View, string): array<string, mixed> $transform
	 * @param callable(string, string): (callable(): void)|null                                    $companion
	 */
	private function commit_mutable( string $code, callable $transform, ?callable $companion = null ): void {
		$code = $this->validator->validate_code( $code );
		$op   = static function ( array $settings, Language_Mutation_View $view ) use ( $code, $transform ): array {
			self::assert_language_exists( $settings, $code );
			$view->assert_not_frozen( $code );
			return $transform( $settings, $view, $code );
		};
		$this->commit( $op, $companion );
	}
	/**
	 * @param callable(array<string, mixed>, Language_Mutation_View): array<string, mixed> $transform
	 * @param callable(string, string): (callable(): void)|null                            $companion
	 */
	private function commit( callable $transform, ?callable $companion = null ): void {
		self::commit_settings( $this->settings, $this->settings_validator, static fn( array $s ): array => $transform( $s, new Language_Mutation_View( $s ) ), $companion );
	}
}
