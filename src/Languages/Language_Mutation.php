<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;

final readonly class Language_Mutation {

	private const CODE_STATES = array( 'changing', 'finalizing' );
	private const OPERATIONS  = array( 'changing', 'finalizing', 'deleting' );

	private function __construct( private string $state, private string $target_code, private string $replacement_code, private ?bool $prior_active, private string $job_id, private string $operation ) {
		if ( ! in_array( $state, array( 'changing', 'finalizing', 'deleting', 'cancelling' ), true ) ) {
			throw new DomainException( 'The language mutation state is invalid.' );
		}
		if ( '' !== $job_id && 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $job_id ) ) {
			throw new DomainException( 'The language mutation job identifier is invalid.' );
		}
		if ( 'cancelling' === $state ? ! in_array( $operation, self::OPERATIONS, true ) : '' !== $operation ) {
			throw new DomainException( 'cancelling' === $state ? 'The language mutation cancellation operation is invalid.' : 'Only a cancellation may retain its prior operation.' );
		}
		$code_change = $this->is_code_change();
		if ( ! Language_Validator::is_valid_code( $code_change ? $target_code : $replacement_code ) ) {
			throw new DomainException( 'The staged language code is invalid.' );
		}
		if ( $code_change ? ( '' !== $replacement_code || null !== $prior_active ) : ( null === $prior_active || '' !== $target_code ) ) {
			throw new DomainException( $code_change ? 'A code change contains deletion state.' : 'A deletion contains invalid staged state.' );
		}
	}
	public static function code_change( string $target_code, string $job_id = '' ): self {
		return new self( 'changing', $target_code, '', null, $job_id, '' );
	}
	public static function deletion( string $replacement_code, bool $prior_active, string $job_id = '' ): self {
		return new self( 'deleting', '', $replacement_code, $prior_active, $job_id, '' );
	}
	/** @param array<string, mixed> $state */
	public static function from_array( array $state ): self {
		if ( array() !== array_diff( array_keys( $state ), array( 'state', 'target_code', 'replacement_code', 'prior_active', 'job_id', 'operation' ) ) ) {
			throw new DomainException( 'The stored language mutation contains unknown fields.' );
		}
		$str = static fn( string $k ): string => is_string( $state[ $k ] ?? null ) ? $state[ $k ] : '';
		return new self( $str( 'state' ), $str( 'target_code' ), $str( 'replacement_code' ), is_bool( $state['prior_active'] ?? null ) ? $state['prior_active'] : null, $str( 'job_id' ), $str( 'operation' ) );
	}
	public function prepare_code_finalization(): self {
		return in_array( $this->state, self::CODE_STATES, true ) ? new self( 'finalizing', $this->target_code, '', null, $this->job_id, '' ) : throw new DomainException( 'Only a code change can enter final verification.' );
	}
	public function cancel(): self {
		return 'cancelling' === $this->state ? $this : new self( 'cancelling', $this->target_code, $this->replacement_code, $this->prior_active, $this->job_id, $this->state );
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
		return $this->prior_active ?? throw new DomainException( 'A code change has no prior activation state.' );
	}
	public function is_code_change(): bool {
		return in_array( 'cancelling' === $this->state ? $this->operation : $this->state, self::CODE_STATES, true );
	}
	public function is_deletion(): bool {
		return 'deleting' === ( 'cancelling' === $this->state ? $this->operation : $this->state );
	}
	public function accepts_canonical_writes(): bool {
		return 'changing' === ( 'cancelling' === $this->state ? $this->operation : $this->state );
	}
	public function storage_alias(): string {
		return $this->is_code_change() ? $this->target_code : '';
	}
	/** @return array<string, mixed> */
	public function to_array(): array {
		$state = array( 'state' => $this->state );
		if ( $this->is_code_change() ) {
			$state['target_code'] = $this->target_code;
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
}
