<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

use Closure;

final class Reference_Resolution_Policy {

	/** @var Closure(string): string|null */
	private ?Closure $canonicalize;
	/** @var Closure(string): bool|null */
	private ?Closure $is_registered;

	/**
	 * @param callable(string): string|null $canonicalize  Storage-to-canonical language mapper.
	 * @param callable(string): bool|null   $is_registered Registered storage-code predicate.
	 */
	public function __construct( ?callable $canonicalize = null, ?callable $is_registered = null ) {
		$this->canonicalize  = null === $canonicalize ? null : $canonicalize( ... );
		$this->is_registered = null === $is_registered ? null : $is_registered( ... );
	}

	public function resolve( Reference_Kind $kind, string $target_language, Reference_Candidate $requested, ?Reference_Candidate $mapped, Reference_Failure_Mode $failure_mode ): Reference_Resolution {
		$fail   = Reference_Failure_Mode::CLEAR === $failure_mode ? Reference_Outcome::CLEARED : Reference_Outcome::REJECTED;
		$target = $this->canonical_code( $target_language );
		return match ( true ) {
			'' === $target                                                        => new Reference_Resolution( $kind, $fail, 0, Reference_Resolution::REASON_UNKNOWN_TARGET_LANGUAGE ),
			! $requested->available || 1 > $requested->object_id                  => new Reference_Resolution( $kind, $fail, 0, Reference_Resolution::REASON_UNAVAILABLE ),
			$target === $this->canonical_code( $requested->storage_language )     => new Reference_Resolution( $kind, Reference_Outcome::ACCEPTED, $requested->object_id, Reference_Resolution::REASON_NONE ),
			null === $mapped || ! $mapped->available || 1 > $mapped->object_id    => new Reference_Resolution( $kind, $fail, 0, Reference_Resolution::REASON_UNAVAILABLE ),
			$target !== $this->canonical_code( $mapped->storage_language )        => new Reference_Resolution( $kind, $fail, 0, Reference_Resolution::REASON_LANGUAGE_MISMATCH ),
			default                                                               => new Reference_Resolution( $kind, Reference_Outcome::MAPPED, $mapped->object_id, Reference_Resolution::REASON_NONE ),
		};
	}

	private function canonical_code( string $code ): string {
		if ( null === $this->canonicalize || null === $this->is_registered || 1 !== preg_match( '/^[a-z]{2}$/D', $code ) || ! ( $this->is_registered )( $code ) ) {
			return '';
		}
		$canonical = ( $this->canonicalize )( $code );
		return 1 === preg_match( '/^[a-z]{2}$/D', $canonical ) && ( $this->is_registered )( $canonical ) ? $canonical : '';
	}
}
