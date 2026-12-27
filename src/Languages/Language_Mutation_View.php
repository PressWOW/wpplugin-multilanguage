<?php
/**
 * Read-only staged language mutation view.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;

/** Answers alias, reservation, and availability questions for one snapshot. */
final readonly class Language_Mutation_View {

	/** @var array<string, mixed> */
	private array $settings;

	/** @param array<string, mixed> $settings Normalized settings snapshot. */
	public function __construct( array $settings ) {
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
		$this->settings = $settings;
	}

	/** @return array<string, mixed>|null */
	public function mutation( string $code ): ?array {
		$mutation = $this->mutation_value( $code );

		return null === $mutation ? null : $mutation->to_array();
	}

	/** @return array<string, array<string, mixed>> */
	public function mutations(): array {
		return array_filter( $this->settings['language_mutations'], 'is_array' );
	}

	public function is_frozen( string $code ): bool {
		if ( null !== $this->mutation_value( $code ) ) {
			return true;
		}
		foreach ( $this->settings['language_mutations'] as $mutation ) {
			if ( is_array( $mutation ) && ( $mutation['target_code'] ?? '' ) === $code ) {
				return true;
			}
		}

		return false;
	}

	public function accepts_content_writes( string $code ): bool {
		if (
			! isset( $this->settings['languages'][ $code ] )
			|| ! is_array( $this->settings['languages'][ $code ] )
			|| empty( $this->settings['languages'][ $code ]['active'] )
		) {
			return false;
		}
		$mutation = $this->mutation_value( $code );

		return null === $mutation || $mutation->accepts_canonical_writes();
	}

	/** @return array<int, string> */
	public function storage_codes( string $code ): array {
		$canonical = $this->canonical_code( $code );
		$codes     = array( $canonical );
		$mutation  = $this->mutation_value( $canonical );
		if ( null !== $mutation && '' !== $mutation->storage_alias() ) {
			$codes[] = $mutation->storage_alias();
		}

		return array_values( array_unique( $codes ) );
	}

	public function canonical_code( string $code ): string {
		if ( isset( $this->settings['languages'][ $code ] ) ) {
			return $code;
		}
		foreach ( $this->settings['language_mutations'] as $source => $stored ) {
			if ( is_array( $stored ) && Language_Mutation::from_array( $stored )->storage_alias() === $code ) {
				return (string) $source;
			}
		}

		return $code;
	}

	public function registered_source_code( string $code ): ?string {
		$canonical = $this->canonical_code( $code );

		return isset( $this->settings['languages'][ $canonical ] ) ? $canonical : null;
	}

	public function codes_match( string $first, string $second ): bool {
		return $this->canonical_code( $first ) === $this->canonical_code( $second );
	}

	/**
	 * @param array<string, int> $translations Storage-keyed object IDs.
	 * @return array<string, int>
	 */
	public function canonicalize_map( array $translations ): array {
		$canonical = array();
		foreach ( $translations as $code => $object_id ) {
			$canonical[ $this->canonical_code( (string) $code ) ] = (int) $object_id;
		}

		return $canonical;
	}

	public function assert_not_frozen( string $code ): void {
		if ( $this->is_frozen( $code ) ) {
			throw new DomainException( 'The language is frozen while its staged operation is running.' );
		}
	}

	public function target_is_reserved( string $code ): bool {
		foreach ( $this->settings['language_mutations'] as $mutation ) {
			if ( is_array( $mutation ) && ( $mutation['target_code'] ?? null ) === $code ) {
				return true;
			}
		}

		return false;
	}

	public function replacement_is_reserved( string $code ): bool {
		foreach ( $this->settings['language_mutations'] as $mutation ) {
			if ( ! is_array( $mutation ) || ( $mutation['replacement_code'] ?? null ) !== $code ) {
				continue;
			}
			if (
				'deleting' === ( $mutation['state'] ?? '' )
				|| ( 'cancelling' === ( $mutation['state'] ?? '' ) && 'deleting' === ( $mutation['operation'] ?? '' ) )
			) {
				return true;
			}
		}

		return false;
	}

	public function is_deleting( string $code ): bool {
		$mutation = $this->mutation_value( $code );

		return null !== $mutation && $mutation->is_deletion();
	}

	private function mutation_value( string $code ): ?Language_Mutation {
		$mutation = $this->settings['language_mutations'][ $code ] ?? null;

		return is_array( $mutation ) ? Language_Mutation::from_array( $mutation ) : null;
	}
}
