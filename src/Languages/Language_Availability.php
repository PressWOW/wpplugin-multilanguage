<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Language_Availability {

	/** @var array<string, mixed>|null */
	private ?array $settings_snapshot     = null;
	private ?Language_Mutation_View $view = null;
	private int $settings_generation      = -1;

	public function __construct( private Settings_Repository $settings ) {}
	public function is_publicly_readable( string $code ): bool {
		return Language_Validator::is_valid_code( $code ) && ! empty( $this->snapshot()['languages'][ $code ]['active'] );
	}
	public function is_registered_storage_readable( string $code ): bool {
		$snapshot = Language_Validator::is_valid_code( $code ) ? $this->snapshot() : null;
		return null !== $snapshot && ( array() === $snapshot['language_mutations'] ? is_array( $snapshot['languages'][ $code ] ?? null ) : null !== $this->state()->registered_source_code( $code ) );
	}
	public function is_retired( string $code ): bool {
		return Language_Validator::is_valid_code( $code ) && in_array( $code, $this->snapshot()['retired_language_codes'], true );
	}
	public function accepts_content_writes( string $code ): bool {
		$snapshot = Language_Validator::is_valid_code( $code ) ? $this->snapshot() : null;
		return null !== $snapshot && ( array() === $snapshot['language_mutations'] ? ! empty( $snapshot['languages'][ $code ]['active'] ) : $this->state()->accepts_content_writes( $code ) );
	}
	public function is_frozen( string $code ): bool {
		$this->assert_code( $code );
		return array() !== $this->snapshot()['language_mutations'] && $this->state()->is_frozen( $code );
	}
	public function canonical_code( string $code ): string {
		$this->assert_code( $code );
		return array() === $this->snapshot()['language_mutations'] ? $code : $this->state()->canonical_code( $code );
	}
	/** @return array<int, string> */
	public function storage_codes( string $code ): array {
		$this->assert_code( $code );
		return array() === $this->snapshot()['language_mutations'] ? array( $code ) : $this->state()->storage_codes( $code );
	}
	public function codes_match( string $first, string $second ): bool {
		$this->assert_code( $first );
		$this->assert_code( $second );
		return array() === $this->snapshot()['language_mutations'] ? $first === $second : $this->state()->codes_match( $first, $second );
	}
	/**
	 * @param array<string, int> $translations
	 * @return array<string, int>
	 */
	public function canonicalize_map( array $translations ): array {
		foreach ( array_keys( $translations ) as $code ) {
			$this->assert_code( (string) $code );
		}
		return array() === $this->snapshot()['language_mutations'] ? array_map( 'intval', $translations ) : $this->state()->canonicalize_map( $translations );
	}
	private function state(): Language_Mutation_View {
		$settings            = $this->snapshot();
		return $this->view ??= new Language_Mutation_View( $settings );
	}
	/** @return array<string, mixed> */
	private function snapshot(): array {
		$settings   = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( null === $this->settings_snapshot || $generation !== $this->settings_generation ) {
			$this->settings_snapshot   = Language_Commands::normalize_settings( $settings );
			$this->view                = null;
			$this->settings_generation = $generation;
		}
		return $this->settings_snapshot;
	}
	private function assert_code( string $code ): void {
		if ( ! Language_Validator::is_valid_code( $code ) ) {
			throw new DomainException( 'Language codes must contain exactly two lowercase letters.' );
		}
	}
}
