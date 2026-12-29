<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;

final readonly class Language_Mutation_View {

	/** @var array<string, array<string, mixed>> */
	private array $languages;
	/** @var array<string, Language_Mutation> */
	private array $mutations;
	/** @var array<string, string> */
	private array $aliases;

	/** @param array<string, mixed> $settings */
	public function __construct( array $settings ) {
		$languages = array();
		foreach ( is_array( $settings['languages'] ?? null ) ? $settings['languages'] : array() as $code => $record ) {
			if ( is_array( $record ) ) {
				$languages[ (string) $code ] = $record;
			}
		}
		if ( ! is_array( $settings['language_mutations'] ?? array() ) ) {
			throw new DomainException( 'The stored language mutations are invalid.' );
		}
		$mutations = array();
		$aliases   = array();
		foreach ( $settings['language_mutations'] ?? array() as $code => $raw ) {
			$mutation                    = is_array( $raw ) ? Language_Mutation::from_array( $raw ) : throw new DomainException( 'The stored language mutation is invalid.' );
			$mutations[ (string) $code ] = $mutation;
			if ( '' !== $mutation->storage_alias() ) {
				$aliases[ $mutation->storage_alias() ] = (string) $code;
			}
		}
		$this->languages = $languages;
		$this->mutations = $mutations;
		$this->aliases   = $aliases;
	}
	/** @return array<string, mixed>|null */
	public function mutation( string $code ): ?array {
		return isset( $this->mutations[ $code ] ) ? $this->mutations[ $code ]->to_array() : null;
	}
	public function mutation_object( string $code ): ?Language_Mutation {
		return $this->mutations[ $code ] ?? null;
	}
	/** @return array<string, array<string, mixed>> */
	public function mutations(): array {
		return array_map( static fn( Language_Mutation $m ): array => $m->to_array(), $this->mutations );
	}
	public function is_frozen( string $code ): bool {
		return isset( $this->mutations[ $code ] ) || isset( $this->aliases[ $code ] );
	}
	public function accepts_content_writes( string $code ): bool {
		return ! empty( $this->languages[ $code ]['active'] ) && ( ! isset( $this->mutations[ $code ] ) || $this->mutations[ $code ]->accepts_canonical_writes() );
	}
	/** @return array<int, string> */
	public function storage_codes( string $code ): array {
		$canonical = $this->canonical_code( $code );
		$alias     = isset( $this->mutations[ $canonical ] ) ? $this->mutations[ $canonical ]->storage_alias() : '';
		return '' !== $alias && $alias !== $canonical ? array( $canonical, $alias ) : array( $canonical );
	}
	public function canonical_code( string $code ): string {
		return isset( $this->languages[ $code ] ) ? $code : ( $this->aliases[ $code ] ?? $code );
	}
	public function registered_source_code( string $code ): ?string {
		$canonical = $this->canonical_code( $code );
		return isset( $this->languages[ $canonical ] ) ? $canonical : null;
	}
	public function codes_match( string $first, string $second ): bool {
		return $this->canonical_code( $first ) === $this->canonical_code( $second );
	}
	/**
	 * @param array<string, int> $translations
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
		return isset( $this->aliases[ $code ] );
	}
	public function replacement_is_reserved( string $code ): bool {
		return array_any( $this->mutations, static fn( Language_Mutation $m ): bool => $m->is_deletion() && $m->replacement_code() === $code );
	}
	public function is_deleting( string $code ): bool {
		return isset( $this->mutations[ $code ] ) && $this->mutations[ $code ]->is_deletion();
	}
}
