<?php
/**
 * Validated staged language mutation.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;

/**
 * Immutable transition state with a legacy-compatible persistence shape.
 */
final readonly class Language_Mutation {

	private const CODE_STATES = array( 'changing', 'finalizing' );

	private const OPERATIONS = array( 'changing', 'finalizing', 'deleting' );

	private function __construct(
		private string $state,
		private string $target_code,
		private string $replacement_code,
		private ?bool $prior_active,
		private string $job_id,
		private string $operation
	) {
		if ( ! in_array( $state, array( 'changing', 'finalizing', 'deleting', 'cancelling' ), true ) ) {
			throw new DomainException( 'The language mutation state is invalid.' );
		}
		if ( '' !== $job_id && 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $job_id ) ) {
			throw new DomainException( 'The language mutation job identifier is invalid.' );
		}
		if ( 'cancelling' === $state && ! in_array( $operation, self::OPERATIONS, true ) ) {
			throw new DomainException( 'The language mutation cancellation operation is invalid.' );
		}
		if ( 'cancelling' !== $state && '' !== $operation ) {
			throw new DomainException( 'Only a cancellation may retain its prior operation.' );
		}

		$effective = 'cancelling' === $state ? $operation : $state;
		if ( in_array( $effective, self::CODE_STATES, true ) ) {
			self::assert_code( $target_code );
			if ( '' !== $replacement_code || null !== $prior_active ) {
				throw new DomainException( 'A code change contains deletion state.' );
			}
			return;
		}

		self::assert_code( $replacement_code );
		if ( null === $prior_active || '' !== $target_code ) {
			throw new DomainException( 'A deletion contains invalid staged state.' );
		}
	}

	public static function code_change( string $target_code, string $job_id = '' ): self {
		return new self( 'changing', $target_code, '', null, $job_id, '' );
	}

	public static function deletion( string $replacement_code, bool $prior_active, string $job_id = '' ): self {
		return new self( 'deleting', '', $replacement_code, $prior_active, $job_id, '' );
	}

	/**
	 * Rehydrate the established `language_mutations` option shape.
	 *
	 * @param array<string, mixed> $state Stored state.
	 */
	public static function from_array( array $state ): self {
		$allowed = array( 'state', 'target_code', 'alias', 'replacement_code', 'prior_active', 'job_id', 'operation' );
		if ( array() !== array_diff( array_keys( $state ), $allowed ) ) {
			throw new DomainException( 'The stored language mutation contains unknown fields.' );
		}

		$mutation = new self(
			is_string( $state['state'] ?? null ) ? $state['state'] : '',
			is_string( $state['target_code'] ?? null ) ? $state['target_code'] : '',
			is_string( $state['replacement_code'] ?? null ) ? $state['replacement_code'] : '',
			is_bool( $state['prior_active'] ?? null ) ? $state['prior_active'] : null,
			is_string( $state['job_id'] ?? null ) ? $state['job_id'] : '',
			is_string( $state['operation'] ?? null ) ? $state['operation'] : ''
		);

		if ( '' !== $mutation->target_code ) {
			$alias = $state['alias'] ?? $mutation->target_code;
			if ( ! is_string( $alias ) || $mutation->target_code !== $alias ) {
				throw new DomainException( 'The staged language alias is invalid.' );
			}
		} elseif ( array_key_exists( 'alias', $state ) ) {
			throw new DomainException( 'A deletion cannot contain a staged alias.' );
		}

		return $mutation;
	}

	public function prepare_code_finalization(): self {
		if ( ! in_array( $this->state, self::CODE_STATES, true ) ) {
			throw new DomainException( 'Only a code change can enter final verification.' );
		}

		return new self( 'finalizing', $this->target_code, '', null, $this->job_id, '' );
	}

	public function cancel(): self {
		if ( 'cancelling' === $this->state ) {
			return $this;
		}

		return new self(
			'cancelling',
			$this->target_code,
			$this->replacement_code,
			$this->prior_active,
			$this->job_id,
			$this->state
		);
	}

	public function state(): string {
		return $this->state;
	}

	public function operation(): string {
		return $this->operation;
	}

	public function job_id(): string {
		return $this->job_id;
	}

	public function target_code(): string {
		return $this->target_code;
	}

	public function replacement_code(): string {
		return $this->replacement_code;
	}

	public function prior_active(): bool {
		if ( null === $this->prior_active ) {
			throw new DomainException( 'A code change has no prior activation state.' );
		}

		return $this->prior_active;
	}

	public function is_code_change(): bool {
		$effective = 'cancelling' === $this->state ? $this->operation : $this->state;

		return in_array( $effective, self::CODE_STATES, true );
	}

	public function is_deletion(): bool {
		$effective = 'cancelling' === $this->state ? $this->operation : $this->state;

		return 'deleting' === $effective;
	}

	public function accepts_canonical_writes(): bool {
		return 'changing' === $this->state
		|| ( 'cancelling' === $this->state && 'changing' === $this->operation );
	}

	public function storage_alias(): string {
		return $this->is_code_change() ? $this->target_code : '';
	}

	/**
	 * Return the unchanged persisted array contract.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$state = array( 'state' => $this->state );
		if ( $this->is_code_change() ) {
			$state['target_code'] = $this->target_code;
			$state['alias']       = $this->target_code;
		} else {
			$state['replacement_code'] = $this->replacement_code;
			$state['prior_active']     = $this->prior_active;
		}
		if ( '' !== $this->job_id ) {
			$state['job_id'] = $this->job_id;
		}
		if ( 'cancelling' === $this->state ) {
			$state['operation'] = $this->operation;
		}

		return $state;
	}

	private static function assert_code( string $code ): void {
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			throw new DomainException( 'The staged language code is invalid.' );
		}
	}
}
