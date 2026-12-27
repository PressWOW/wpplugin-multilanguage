<?php
/**
 * Staged language mutation commands and state transitions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Owns persisted code-change and deletion state transitions and snapshot planning. */
final class Language_Mutation_Commands {

	public function __construct(
		private Language_Validator $validator,
		private Settings_Repository $settings,
		private Multilingual_Settings_Validator $settings_validator
	) {}

	public static function assert_active_code_allowed( string $code, bool $active ): void {
		/**
		 * Filters whether a language code may become active.
		 *
		 * @param bool   $allowed Whether activation is allowed.
		 * @param string $code    Two-character language code.
		 */
		if ( $active && ! apply_filters( 'pwmlang_allow_language_activation', true, $code ) ) {
			throw new DomainException( 'That language code conflicts with an existing first URL path segment.' );
		}
	}

	/**
	 * Apply complete-form code-change plans to the current candidate snapshot.
	 *
	 * @param array<string, mixed>                                     $settings     Settings candidate.
	 * @param array<string, array{target_code: string, job_id: string}> $code_changes Plans.
	 * @return array<string, mixed>
	 */
	public static function stage_code_changes( Language_Validator $validator, array $settings, array $code_changes ): array {
		$settings = self::validate_mutations( $settings );
		foreach ( $code_changes as $code => $plan ) {
			$settings = self::apply_plan_code_change(
				$settings,
				$validator->validate_code( (string) $code ),
				$validator->validate_code( (string) $plan['target_code'] ),
				(string) $plan['job_id'],
				array( self::class, 'assert_active_code_allowed' )
			);
		}

		return $settings;
	}

	/**
	 * Freeze a code while an idempotent code migration is prepared.
	 *
	 * @param array<string, mixed>               $settings            Normalized settings snapshot.
	 * @param callable(string, bool): void|null  $active_code_allowed Activation policy assertion.
	 * @return array<string, mixed>
	 */
	public static function apply_plan_code_change(
		array $settings,
		string $code,
		string $target_code,
		string $job_id = '',
		?callable $active_code_allowed = null
	): array {
		$settings = self::validate_mutations( $settings );
		self::assert_language_exists( $settings, $code );
		$view = new Language_Mutation_View( $settings );
		$view->assert_not_frozen( $code );

		if ( $view->replacement_is_reserved( $code ) ) {
			throw new DomainException( 'A language reserved as a deletion replacement cannot change code.' );
		}
		if ( $code === $target_code || isset( $settings['languages'][ $target_code ] ) || $view->target_is_reserved( $target_code ) ) {
			throw new DomainException( 'The target language code is already in use.' );
		}
		if ( null !== $active_code_allowed ) {
			$active_code_allowed( $target_code, ! empty( $settings['languages'][ $code ]['active'] ) );
		}

		$settings['language_mutations'][ $code ] = Language_Mutation::code_change( $target_code, $job_id )->to_array();

		return $settings;
	}

	/**
	 * Mark a non-default language as unavailable while reassignment runs.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	public static function apply_plan_delete(
		array $settings,
		string $code,
		string $replacement_code,
		string $job_id = ''
	): array {
		$settings = self::validate_mutations( $settings );
		self::assert_language_exists( $settings, $code );
		self::assert_language_exists( $settings, $replacement_code );
		$view = new Language_Mutation_View( $settings );
		$view->assert_not_frozen( $code );
		$view->assert_not_frozen( $replacement_code );

		if ( $view->replacement_is_reserved( $code ) ) {
			throw new DomainException( 'A language reserved as a deletion replacement cannot be deleted.' );
		}
		if ( $code === $settings['default_language'] ) {
			throw new DomainException( 'Select another active default before deleting this language.' );
		}
		if (
			$code === $replacement_code
			|| empty( $settings['languages'][ $replacement_code ]['active'] )
			|| $view->is_deleting( $replacement_code )
		) {
			throw new DomainException( 'Deletion requires a different active replacement language.' );
		}

		$prior_active                             = (bool) $settings['languages'][ $code ]['active'];
		$settings['languages'][ $code ]['active'] = false;
		$settings['language_mutations'][ $code ]  = Language_Mutation::deletion(
			$replacement_code,
			$prior_active,
			$job_id
		)->to_array();

		return $settings;
	}

	/**
	 * Stage inverse batches without releasing the mutation reservation.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	public static function apply_cancel( array $settings, string $code ): array {
		$settings = self::validate_mutations( $settings );
		self::assert_language_exists( $settings, $code );
		$mutation = self::mutation_value( $settings, $code );
		if ( null === $mutation || 'cancelling' === $mutation->state() ) {
			return $settings;
		}

		$settings['language_mutations'][ $code ] = $mutation->cancel()->to_array();

		return $settings;
	}

	/**
	 * Roll back an untouched reservation whose initial job was not persisted.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array{settings: array<string, mixed>, rolled_back: bool}
	 */
	public static function apply_rollback_planned( array $settings, string $code, string $job_id ): array {
		$settings = self::validate_mutations( $settings );
		$mutation = self::mutation_value( $settings, $code );
		if (
			null === $mutation
			|| $mutation->job_id() !== $job_id
			|| ! in_array( $mutation->state(), array( 'changing', 'deleting' ), true )
		) {
			return array(
				'settings'    => $settings,
				'rolled_back' => false,
			);
		}

		if ( $mutation->is_deletion() ) {
			$settings['languages'][ $code ]['active'] = $mutation->prior_active();
		}
		unset( $settings['language_mutations'][ $code ] );

		return array(
			'settings'    => $settings,
			'rolled_back' => true,
		);
	}

	/**
	 * Clear a cancellation after inverse batches have been verified.
	 *
	 * @param array<string, mixed>              $settings            Normalized settings snapshot.
	 * @param callable(string, bool): void|null $active_code_allowed Activation policy assertion.
	 * @return array<string, mixed>
	 */
	public static function apply_finalize_cancellation(
		array $settings,
		string $code,
		?callable $active_code_allowed = null
	): array {
		$settings = self::validate_mutations( $settings );
		self::assert_language_exists( $settings, $code );
		$mutation = self::mutation_value( $settings, $code );
		if ( null === $mutation || 'cancelling' !== $mutation->state() ) {
			throw new DomainException( 'The language has no verified cancellation to finalize.' );
		}

		if ( $mutation->is_deletion() ) {
			$prior_active = $mutation->prior_active();
			if ( null !== $active_code_allowed ) {
				$active_code_allowed( $code, $prior_active );
			}
			$settings['languages'][ $code ]['active'] = $prior_active;
		}
		unset( $settings['language_mutations'][ $code ] );

		return $settings;
	}

	/**
	 * Block new canonical writes before final verification.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	public static function apply_prepare_code_finalization( array $settings, string $code, string $target_code ): array {
		$settings = self::validate_mutations( $settings );
		$mutation = self::mutation_value( $settings, $code );
		if (
			null === $mutation
			|| ! in_array( $mutation->state(), array( 'changing', 'finalizing' ), true )
			|| $mutation->target_code() !== $target_code
		) {
			throw new DomainException( 'The language code change is not ready for final verification.' );
		}
		$settings['language_mutations'][ $code ] = $mutation->prepare_code_finalization()->to_array();

		return $settings;
	}

	/**
	 * Publish a verified code migration and remove its alias.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	public static function apply_finalize_code_change( array $settings, string $code, string $target_code ): array {
		$settings = self::validate_mutations( $settings );
		$mutation = self::mutation_value( $settings, $code );
		if (
			null === $mutation
			|| 'finalizing' !== $mutation->state()
			|| $mutation->target_code() !== $target_code
		) {
			if ( isset( $settings['languages'][ $target_code ] ) && ! isset( $settings['languages'][ $code ] ) ) {
				return $settings;
			}
			throw new DomainException( 'The language has no verified code change to finalize.' );
		}

		$record         = $settings['languages'][ $code ];
		$record['code'] = $target_code;
		unset( $settings['languages'][ $code ], $settings['language_mutations'][ $code ] );
		$settings['languages'][ $target_code ] = $record;
		$retired                               = array_values(
			array_diff( $settings['retired_language_codes'], array( $target_code ) )
		);
		$retired[]                             = $code;
		$settings['retired_language_codes']    = array_values( array_unique( $retired ) );
		if ( $settings['default_language'] === $code ) {
			$settings['default_language'] = $target_code;
		}

		return $settings;
	}

	/**
	 * Remove a verified deleting language while retaining its content.
	 *
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	public static function apply_finalize_deletion( array $settings, string $code, string $replacement_code ): array {
		$settings = self::validate_mutations( $settings );
		$mutation = self::mutation_value( $settings, $code );
		if ( null === $mutation ) {
			if ( ! isset( $settings['languages'][ $code ] ) ) {
				return $settings;
			}
			throw new DomainException( 'The language has no verified deletion to finalize.' );
		}
		if (
			'deleting' !== $mutation->state()
			|| $mutation->replacement_code() !== $replacement_code
		) {
			throw new DomainException( 'The language deletion state changed before finalization.' );
		}

		unset( $settings['languages'][ $code ], $settings['language_mutations'][ $code ] );

		return $settings;
	}

	public function plan_code_change( string $code, string $target_code, string $job_id = '', ?callable $companion = null ): void {
		$code        = $this->validator->validate_code( $code );
		$target_code = $this->validator->validate_code( $target_code );
		$operation   = static fn( array $settings ): array => array(
			'settings' => self::apply_plan_code_change(
				$settings,
				$code,
				$target_code,
				$job_id,
				array( self::class, 'assert_active_code_allowed' )
			),
			'result'   => null,
		);
		$this->commit( $operation, $companion );
	}

	public function plan_delete( string $code, string $replacement_code, string $job_id = '', ?callable $companion = null ): void {
		$code             = $this->validator->validate_code( $code );
		$replacement_code = $this->validator->validate_code( $replacement_code );
		$operation        = static fn( array $settings ): array => array(
			'settings' => self::apply_plan_delete( $settings, $code, $replacement_code, $job_id ),
			'result'   => null,
		);
		$this->commit( $operation, $companion );
	}

	public function cancel( string $code ): void {
		$code = $this->validator->validate_code( $code );
		$this->mutate(
			static fn( array $settings ): array => array(
				'settings' => self::apply_cancel( $settings, $code ),
				'result'   => null,
			)
		);
	}

	public function rollback_planned( string $code, string $job_id ): bool {
		$code = $this->validator->validate_code( $code );

		return (bool) $this->mutate(
			static function ( array $settings ) use ( $code, $job_id ): array {
				$outcome = self::apply_rollback_planned( $settings, $code, $job_id );

				return array(
					'settings' => $outcome['settings'],
					'result'   => $outcome['rolled_back'],
				);
			}
		);
	}

	public function finalize_cancellation( string $code ): void {
		$code = $this->validator->validate_code( $code );
		$this->mutate(
			static fn( array $settings ): array => array(
				'settings' => self::apply_finalize_cancellation(
					$settings,
					$code,
					array( self::class, 'assert_active_code_allowed' )
				),
				'result'   => null,
			)
		);
	}

	public function prepare_code_finalization( string $code, string $target_code ): void {
		$code        = $this->validator->validate_code( $code );
		$target_code = $this->validator->validate_code( $target_code );
		$this->mutate(
			static fn( array $settings ): array => array(
				'settings' => self::apply_prepare_code_finalization( $settings, $code, $target_code ),
				'result'   => null,
			)
		);
	}

	public function finalize_code_change( string $code, string $target_code ): void {
		$code        = $this->validator->validate_code( $code );
		$target_code = $this->validator->validate_code( $target_code );
		$this->mutate(
			static fn( array $settings ): array => array(
				'settings' => self::apply_finalize_code_change( $settings, $code, $target_code ),
				'result'   => null,
			)
		);
	}

	public function finalize_deletion( string $code, string $replacement_code ): void {
		$code             = $this->validator->validate_code( $code );
		$replacement_code = $this->validator->validate_code( $replacement_code );
		$this->mutate(
			static fn( array $settings ): array => array(
				'settings' => self::apply_finalize_deletion( $settings, $code, $replacement_code ),
				'result'   => null,
			)
		);
	}

	/** @return array<string, mixed>|null */
	public function mutation( string $code ): ?array {
		$code = $this->validator->validate_code( $code );

		return ( new Language_Mutation_View( $this->snapshot() ) )->mutation( $code );
	}

	/** @return array<string, array<string, mixed>> */
	public function mutations(): array {
		return ( new Language_Mutation_View( $this->snapshot() ) )->mutations();
	}

	/**
	 * @param array<string, mixed> $settings Normalized settings snapshot.
	 * @return array<string, mixed>
	 */
	private static function validate_mutations( array $settings ): array {
		$mutations = $settings['language_mutations'] ?? array();
		if ( ! is_array( $mutations ) ) {
			throw new DomainException( 'The stored language mutations are invalid.' );
		}
		foreach ( $mutations as $code => $mutation ) {
			if ( ! is_array( $mutation ) ) {
				throw new DomainException( 'The stored language mutation is invalid.' );
			}
			$settings['language_mutations'][ $code ] = Language_Mutation::from_array( $mutation )->to_array();
		}

		return $settings;
	}

	/** @param array<string, mixed> $settings Normalized settings snapshot. */
	private static function assert_language_exists( array $settings, string $code ): void {
		if ( ! isset( $settings['languages'][ $code ] ) || ! is_array( $settings['languages'][ $code ] ) ) {
			throw new DomainException( 'The language is not registered.' );
		}
	}

	/** @param array<string, mixed> $settings Normalized settings snapshot. */
	private static function mutation_value( array $settings, string $code ): ?Language_Mutation {
		$mutation = $settings['language_mutations'][ $code ] ?? null;

		return is_array( $mutation ) ? Language_Mutation::from_array( $mutation ) : null;
	}

	/** @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: mixed} $operation */
	private function commit( callable $operation, ?callable $companion ): void {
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

	/** @return array<string, mixed> */
	private function snapshot(): array {
		return Language_Commands::normalize_settings( $this->settings->read() );
	}

	/** @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: mixed} $operation */
	private function mutate( callable $operation ): mixed {
		return $this->settings->mutate(
			static function ( array $settings ) use ( $operation ): array {
				$mutation             = $operation( Language_Commands::normalize_settings( $settings ) );
				$mutation['settings'] = Language_Commands::normalize_settings( $mutation['settings'] );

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
				$mutation             = $operation( Language_Commands::normalize_settings( $settings ) );
				$mutation['settings'] = Language_Commands::normalize_settings( $mutation['settings'] );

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
