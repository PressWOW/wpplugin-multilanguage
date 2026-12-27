<?php
/**
 * Ordinary language commands, settings normalization, and snapshot checks.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Owns ordinary language changes, settings shape normalization, and complete settings commits. */
final class Language_Commands {

	private ?Closure $default_transition;

	public function __construct(
		private Language_Validator $validator,
		private Settings_Repository $settings,
		private Multilingual_Settings_Validator $settings_validator,
		?callable $default_transition = null
	) {
		$this->default_transition = null === $default_transition ? null : Closure::fromCallable( $default_transition );
	}

	/**
	 * Normalize language settings without inventing languages or a default.
	 *
	 * @return array<string, mixed>
	 */
	public static function normalize_settings( mixed $value ): array {
		$settings                           = is_array( $value ) ? $value : array();
		$settings['languages']              = isset( $settings['languages'] ) && is_array( $settings['languages'] ) ? $settings['languages'] : array();
		$settings['default_language']       = isset( $settings['default_language'] ) ? (string) $settings['default_language'] : '';
		$settings['language_mutations']     = isset( $settings['language_mutations'] ) && is_array( $settings['language_mutations'] ) ? $settings['language_mutations'] : array();
		$settings['retired_language_codes'] = isset( $settings['retired_language_codes'] ) && is_array( $settings['retired_language_codes'] )
		? $settings['retired_language_codes']
		: array();

		return $settings;
	}

	/** @param array<string, mixed> $settings Stored plugin settings. */
	public static function snapshot_token( array $settings ): string {
		$settings = self::normalize_settings( $settings );
		$owned    = array(
			'languages'              => $settings['languages'],
			'default_language'       => $settings['default_language'],
			'language_mutations'     => $settings['language_mutations'],
			'retired_language_codes' => $settings['retired_language_codes'],
		);

		return hash( 'sha256', maybe_serialize( $owned ) );
	}

	/** @param array<string, mixed> $settings Current stored plugin settings. */
	public static function assert_snapshot_current( array $settings, string $submitted_token ): void {
		if ( '' === $submitted_token || ! hash_equals( self::snapshot_token( $settings ), $submitted_token ) ) {
			throw new DomainException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The administrator boundary escapes the message.
				__(
					'These language settings changed after you opened this page. Reload the page, review the latest values, and apply your changes again.',
					'presswow-multilanguage'
				)
			);
		}
	}

	/** @param array<string, mixed> $data Language data. */
	public function add( array $data, ?callable $companion = null ): Language {
		$language  = $this->validator->validate( $data );
		$operation = function ( array $settings ) use ( $language ): array {
			$view = new Language_Mutation_View( $settings );
			if ( isset( $settings['languages'][ $language->code ] ) || $view->target_is_reserved( $language->code ) ) {
				throw new DomainException( 'That language code is already registered or reserved.' );
			}
			Language_Mutation_Commands::assert_active_code_allowed( $language->code, $language->active );
			$settings['languages'][ $language->code ] = $language->to_array();
			$settings['retired_language_codes']       = array_values( array_diff( $settings['retired_language_codes'], array( $language->code ) ) );

			return array(
				'settings' => $settings,
				'result'   => $language,
			);
		};
		if ( null === $companion ) {
			return $this->mutate( $operation );
		}

		return $this->mutate_with_companion(
			$operation,
			static function () use ( $companion, $language ): callable {
				$companion( $language );

				return static function (): void {};
			}
		);
	}

	/** @param array<string, mixed> $changes Language changes. */
	public function update( string $code, array $changes ): Language {
		$code = $this->validator->validate_code( $code );

		return $this->mutate(
			function ( array $settings ) use ( $code, $changes ): array {
				$this->assert_language_exists( $settings, $code );
				( new Language_Mutation_View( $settings ) )->assert_not_frozen( $code );
				if ( array_key_exists( 'active', $changes ) ) {
					throw new DomainException( 'Language activation changes must use the activation operation.' );
				}
				if ( isset( $changes['code'] ) && $code !== $changes['code'] ) {
					throw new DomainException( 'Language code changes must use the staged mutation operation.' );
				}
				$language                       = $this->validator->validate( array_merge( $settings['languages'][ $code ], $changes, array( 'code' => $code ) ) );
				$settings['languages'][ $code ] = $language->to_array();

				return array(
					'settings' => $settings,
					'result'   => $language,
				);
			}
		);
	}

	/** @param array<int, string> $codes Ordered language codes. */
	public function reorder( array $codes ): void {
		$this->mutate(
			function ( array $settings ) use ( $codes ): array {
				$existing = array_keys( $settings['languages'] );
				if ( count( $codes ) !== count( array_unique( $codes ) ) || array() !== array_diff( $existing, $codes ) || array() !== array_diff( $codes, $existing ) ) {
					throw new DomainException( 'The language order must contain every registered language exactly once.' );
				}
				$state = new Language_Mutation_View( $settings );
				foreach ( $codes as $position => $code ) {
					$state->assert_not_frozen( $code );
					$settings['languages'][ $code ]['position'] = $position;
				}

				return array(
					'settings' => $settings,
					'result'   => null,
				);
			}
		);
	}

	public function activate( string $code, bool $active, ?callable $companion = null ): void {
		$code      = $this->validator->validate_code( $code );
		$operation = function ( array $settings ) use ( $code, $active ): array {
			$this->assert_language_exists( $settings, $code );
			$state = new Language_Mutation_View( $settings );
			$state->assert_not_frozen( $code );
			Language_Mutation_Commands::assert_active_code_allowed( $code, $active );
			if ( ! $active && $code === $settings['default_language'] ) {
				throw new DomainException( 'Select another active default before disabling this language.' );
			}
			if ( ! $active && $state->replacement_is_reserved( $code ) ) {
				throw new DomainException( 'A language reserved as a deletion replacement cannot be disabled.' );
			}
			$settings['languages'][ $code ]['active'] = $active;

			return array(
				'settings' => $settings,
				'result'   => null,
			);
		};
		if ( null === $companion ) {
			$this->mutate( $operation );
			return;
		}
		$this->mutate_with_companion(
			$operation,
			static function () use ( $companion ): callable {
				$companion();

				return static function (): void {};
			}
		);
	}

	public function set_default( string $code ): void {
		$code      = $this->validator->validate_code( $code );
		$operation = function ( array $settings ) use ( $code ): array {
			$this->assert_language_exists( $settings, $code );
			$state = new Language_Mutation_View( $settings );
			$state->assert_not_frozen( $code );
			if ( empty( $settings['languages'][ $code ]['active'] ) || $state->is_deleting( $code ) ) {
				throw new DomainException( 'The default language must be active and available for writes.' );
			}
			$settings['default_language'] = $code;

			return array(
				'settings' => $settings,
				'result'   => null,
			);
		};
		if ( null === $this->default_transition ) {
			$this->mutate( $operation );
			return;
		}
		$this->mutate_with_companion( $operation, $this->default_transition );
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $build_candidate Candidate builder.
	 * @param array<string, array{target_code: string, job_id: string}> $code_changes Plans.
	 */
	public function commit_language_settings(
		callable $build_candidate,
		array $code_changes,
		string $submitted_snapshot,
		?callable $persist_jobs = null
	): void {
		$operation = function ( array $settings ) use ( $build_candidate, $code_changes, $submitted_snapshot ): array {
			self::assert_snapshot_current( $settings, $submitted_snapshot );
			$candidate = $build_candidate( $settings );
			$existing  = array_keys( $settings['languages'] );
			$desired   = $candidate['languages'];
			$state     = new Language_Mutation_View( $settings );
			foreach ( $existing as $code ) {
				$is_active = ! empty( $desired[ $code ]['active'] );
				if ( $desired[ $code ] !== $settings['languages'][ $code ] || isset( $code_changes[ $code ] ) ) {
					$state->assert_not_frozen( $code );
				}
				if ( $is_active && empty( $settings['languages'][ $code ]['active'] ) ) {
					Language_Mutation_Commands::assert_active_code_allowed( $code, true );
				}
				if ( ! $is_active && $state->replacement_is_reserved( $code ) ) {
					throw new DomainException( 'A language reserved as a deletion replacement cannot be disabled.' );
				}
			}
			$default_code = (string) $candidate['default_language'];
			if ( $state->is_deleting( $default_code ) ) {
				throw new DomainException( 'The default language must be active and available for writes.' );
			}
			if ( $default_code !== (string) $settings['default_language'] ) {
				$state->assert_not_frozen( $default_code );
			}
			foreach ( $code_changes as $code => $plan ) {
				$target = (string) $plan['target_code'];
				if ( $state->target_is_reserved( $target ) ) {
					throw new DomainException( 'The target language code is already in use or invalid.' );
				}
				if ( $state->replacement_is_reserved( $code ) ) {
					throw new DomainException( 'A language reserved as a deletion replacement cannot change code.' );
				}
			}

			return array(
				'settings' => Language_Mutation_Commands::stage_code_changes( $this->validator, $candidate, $code_changes ),
				'result'   => null,
			);
		};

		if ( null === $persist_jobs && null === $this->default_transition ) {
			$this->mutate( $operation );
			return;
		}
		$this->mutate_with_companion(
			$operation,
			function ( string $old_default, string $new_default ) use ( $persist_jobs ): callable {
				$after_default = null === $this->default_transition
					? static function (): void {}
					: ( $this->default_transition )( $old_default, $new_default );
				if ( null !== $persist_jobs ) {
					$persist_jobs();
				}

				return static function () use ( $after_default ): void {
					$after_default();
				};
			}
		);
	}

	/** @param array<string, mixed> $settings Normalized settings. */
	private function assert_language_exists( array $settings, string $code ): void {
		if ( ! isset( $settings['languages'][ $code ] ) || ! is_array( $settings['languages'][ $code ] ) ) {
			throw new DomainException( 'The language is not registered.' );
		}
	}

	/** @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: mixed} $operation */
	private function mutate( callable $operation ): mixed {
		return $this->settings->mutate(
			static function ( array $settings ) use ( $operation ): array {
				$mutation             = $operation( self::normalize_settings( $settings ) );
				$mutation['settings'] = self::normalize_settings( $mutation['settings'] );

				return $mutation;
			},
			array( $this->settings_validator, 'validate' )
		);
	}

	/**
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: mixed} $operation
	 * @param callable(string, string): (callable(): void) $companion
	 */
	private function mutate_with_companion( callable $operation, callable $companion ): mixed {
		return $this->settings->mutate_with_companion(
			static function ( array $settings ) use ( $operation ): array {
				$mutation             = $operation( self::normalize_settings( $settings ) );
				$mutation['settings'] = self::normalize_settings( $mutation['settings'] );

				return $mutation;
			},
			array( $this->settings_validator, 'validate' ),
			static fn( array $previous, array $next ): callable => $companion(
				(string) ( $previous['default_language'] ?? '' ),
				(string) ( $next['default_language'] ?? '' )
			)
		);
	}
}
