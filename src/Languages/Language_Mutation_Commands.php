<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;
use PressWOW\MultiLanguage\Options\{Multilingual_Settings_Validator, Settings_Repository};

final class Language_Mutation_Commands {

	public function __construct( private Language_Validator $validator, private Settings_Repository $settings, private Multilingual_Settings_Validator $settings_validator ) {}

	public function plan_code_change( string $code, string $target_code, string $job_id = '', ?callable $companion = null ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code, string $target ) use ( $job_id ): array {
			Language_Commands::assert_language_exists( $settings, $code );
			$view->assert_not_frozen( $code );
			if ( $view->replacement_is_reserved( $code ) ) {
				throw new DomainException( 'A language reserved as a deletion replacement cannot change code.' );
			}
			if ( $code === $target || isset( $settings['languages'][ $target ] ) || $view->target_is_reserved( $target ) ) {
				throw new DomainException( 'The target language code is already in use.' );
			}
			Language_Commands::assert_active_code_allowed( $target, ! empty( $settings['languages'][ $code ]['active'] ) );
			$settings['language_mutations'][ $code ] = Language_Mutation::code_change( $target, $job_id )->to_array();
			return $settings;
		};
		$this->commit_for( $code, $target_code, $op, $companion );
	}
	public function plan_delete( string $code, string $replacement_code, string $job_id = '', ?callable $companion = null ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code, string $replacement ) use ( $job_id ): array {
			Language_Commands::assert_language_exists( $settings, $code );
			Language_Commands::assert_language_exists( $settings, $replacement );
			$view->assert_not_frozen( $code );
			$view->assert_not_frozen( $replacement );
			if ( $view->replacement_is_reserved( $code ) ) {
				throw new DomainException( 'A language reserved as a deletion replacement cannot be deleted.' );
			}
			if ( $code === $settings['default_language'] ) {
				throw new DomainException( 'Select another active default before deleting this language.' );
			}
			if ( $code === $replacement || empty( $settings['languages'][ $replacement ]['active'] ) || $view->is_deleting( $replacement ) ) {
				throw new DomainException( 'Deletion requires a different active replacement language.' );
			}
			$prior_active                             = (bool) $settings['languages'][ $code ]['active'];
			$settings['languages'][ $code ]['active'] = false;
			$settings['language_mutations'][ $code ]  = Language_Mutation::deletion( $replacement, $prior_active, $job_id )->to_array();
			return $settings;
		};
		$this->commit_for( $code, $replacement_code, $op, $companion );
	}
	public function cancel( string $code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code ): array {
			Language_Commands::assert_language_exists( $settings, $code );
			$mutation = $view->mutation_object( $code );
			if ( null !== $mutation && 'cancelling' !== $mutation->state() ) {
				$settings['language_mutations'][ $code ] = $mutation->cancel()->to_array();
			}
			return $settings;
		};
		$this->commit_for( $code, null, $op );
	}
	public function finalize_cancellation( string $code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code ): array {
			Language_Commands::assert_language_exists( $settings, $code );
			$mutation = $view->mutation_object( $code );
			if ( null === $mutation || 'cancelling' !== $mutation->state() ) {
				throw new DomainException( 'The language has no verified cancellation to finalize.' );
			}
			if ( $mutation->is_deletion() ) {
				$prior_active = $mutation->prior_active();
				Language_Commands::assert_active_code_allowed( $code, $prior_active );
				$settings['languages'][ $code ]['active'] = $prior_active;
			}
			unset( $settings['language_mutations'][ $code ] );
			return $settings;
		};
		$this->commit_for( $code, null, $op );
	}
	public function prepare_code_finalization( string $code, string $target_code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code, string $target ): array {
			$mutation = $view->mutation_object( $code );
			if ( null === $mutation || ! in_array( $mutation->state(), array( 'changing', 'finalizing' ), true ) || $mutation->target_code() !== $target ) {
				throw new DomainException( 'The language code change is not ready for final verification.' );
			}
			$settings['language_mutations'][ $code ] = $mutation->prepare_code_finalization()->to_array();
			return $settings;
		};
		$this->commit_for( $code, $target_code, $op );
	}
	public function finalize_code_change( string $code, string $target_code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code, string $target ): array {
			$mutation = $view->mutation_object( $code );
			if ( null === $mutation || 'finalizing' !== $mutation->state() || $mutation->target_code() !== $target ) {
				return isset( $settings['languages'][ $target ] ) && ! isset( $settings['languages'][ $code ] ) ? $settings : throw new DomainException( 'The language has no verified code change to finalize.' );
			}
			$record         = $settings['languages'][ $code ];
			$record['code'] = $target;
			unset( $settings['languages'][ $code ], $settings['language_mutations'][ $code ] );
			$settings['languages'][ $target ]   = $record;
			$settings['retired_language_codes'] = array_values( array_unique( array_merge( array_diff( $settings['retired_language_codes'], array( $target ) ), array( $code ) ) ) );
			if ( $settings['default_language'] === $code ) {
				$settings['default_language'] = $target;
			}
			return $settings;
		};
		$this->commit_for( $code, $target_code, $op );
	}
	public function finalize_deletion( string $code, string $replacement_code ): void {
		$op = static function ( array $settings, Language_Mutation_View $view, string $code, string $replacement ): array {
			$mutation = $view->mutation_object( $code );
			if ( null === $mutation ) {
				return ! isset( $settings['languages'][ $code ] ) ? $settings : throw new DomainException( 'The language has no verified deletion to finalize.' );
			}
			if ( 'deleting' !== $mutation->state() || $mutation->replacement_code() !== $replacement ) {
				throw new DomainException( 'The language deletion state changed before finalization.' );
			}
			unset( $settings['languages'][ $code ], $settings['language_mutations'][ $code ] );
			return $settings;
		};
		$this->commit_for( $code, $replacement_code, $op );
	}
	/** @return array<string, mixed>|null */
	public function mutation( string $code ): ?array {
		return ( new Language_Mutation_View( Language_Commands::normalize_settings( $this->settings->read() ) ) )->mutation( $this->validator->validate_code( $code ) );
	}
	/** @return array<string, array<string, mixed>> */
	public function mutations(): array {
		return ( new Language_Mutation_View( Language_Commands::normalize_settings( $this->settings->read() ) ) )->mutations();
	}
	/** @param callable(array<string, mixed>, Language_Mutation_View, string, string): array<string, mixed> $transform */
	private function commit_for( string $code, ?string $other, callable $transform, ?callable $companion = null ): void {
		$code  = $this->validator->validate_code( $code );
		$other = null === $other ? '' : $this->validator->validate_code( $other );
		Language_Commands::commit_settings( $this->settings, $this->settings_validator, static fn( array $s ): array => $transform( $s, new Language_Mutation_View( $s ), $code, $other ), Language_Commands::wrap_void_companion( $companion ) );
	}
}
