<?php
/**
 * Shared cross-language reference resolution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

use Closure;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use Throwable;

/** Resolves every protected object reference through one language/state policy. */
final class Reference_Resolution_Policy {

	/** @var Closure(string): string|null */
	private ?Closure $canonicalize;

	/** @var Closure(string): bool|null */
	private ?Closure $is_registered;

	/**
	 * @param callable(string): string|null $canonicalize  Test or composition override.
	 * @param callable(string): bool|null   $is_registered Registered storage-code predicate.
	 */
	public function __construct( ?callable $canonicalize = null, ?callable $is_registered = null ) {
		$this->canonicalize  = null === $canonicalize ? null : Closure::fromCallable( $canonicalize );
		$this->is_registered = null === $is_registered ? null : Closure::fromCallable( $is_registered );
	}

	public function resolve(
		Reference_Kind $kind,
		string $target_language,
		Reference_Candidate $requested,
		?Reference_Candidate $mapped,
		Reference_Failure_Mode $failure_mode
	): Reference_Resolution {
		$target = $this->canonical_code( $target_language );
		if ( '' === $target ) {
			return $this->failure( $kind, $failure_mode, Reference_Resolution::REASON_UNKNOWN_TARGET_LANGUAGE );
		}
		if ( ! $requested->available || 1 > $requested->object_id ) {
			return $this->failure( $kind, $failure_mode, Reference_Resolution::REASON_UNAVAILABLE );
		}
		if ( $target === $this->canonical_code( $requested->storage_language ) ) {
			return new Reference_Resolution( $kind, Reference_Outcome::ACCEPTED, $requested->object_id, Reference_Resolution::REASON_NONE );
		}
		if ( null === $mapped ) {
			return $this->failure( $kind, $failure_mode, Reference_Resolution::REASON_UNAVAILABLE );
		}
		if ( ! $mapped->available || 1 > $mapped->object_id ) {
			return $this->failure( $kind, $failure_mode, Reference_Resolution::REASON_UNAVAILABLE );
		}
		if ( $target !== $this->canonical_code( $mapped->storage_language ) ) {
			return $this->failure( $kind, $failure_mode, Reference_Resolution::REASON_LANGUAGE_MISMATCH );
		}

		return new Reference_Resolution( $kind, Reference_Outcome::MAPPED, $mapped->object_id, Reference_Resolution::REASON_NONE );
	}

	private function failure(
		Reference_Kind $kind,
		Reference_Failure_Mode $failure_mode,
		string $reason
	): Reference_Resolution {
		$outcome = Reference_Failure_Mode::CLEAR === $failure_mode
		? Reference_Outcome::CLEARED
		: Reference_Outcome::REJECTED;

		return new Reference_Resolution( $kind, $outcome, 0, $reason );
	}

	private function canonical_code( string $code ): string {
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return '';
		}
		if ( null !== $this->canonicalize ) {
			if ( null === $this->is_registered || ! ( $this->is_registered )( $code ) ) {
				return '';
			}
			$canonical = ( $this->canonicalize )( $code );

			return 1 === preg_match( '/^[a-z]{2}$/D', $canonical )
			&& ( $this->is_registered )( $canonical )
			? $canonical
			: '';
		}

		$settings = get_option( Settings_Repository::OPTION, array() );
		if ( ! is_array( $settings ) ) {
			return '';
		}
		$settings['languages']          = is_array( $settings['languages'] ?? null ) ? $settings['languages'] : array();
		$settings['language_mutations'] = is_array( $settings['language_mutations'] ?? null ) ? $settings['language_mutations'] : array();
		try {
			$registered = ( new Language_Mutation_View( $settings ) )->registered_source_code( $code );
		} catch ( Throwable ) {
			return '';
		}

		return is_string( $registered ) ? $registered : '';
	}
}
