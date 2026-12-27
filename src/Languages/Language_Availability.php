<?php
/**
 * Read-only language availability policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Answers language identity and readability from one shared settings source. */
final class Language_Availability {

	/** @var array<string, mixed>|null */
	private ?array $settings_snapshot = null;

	private ?Language_Mutation_View $mutation_view = null;

	private int $settings_generation = -1;

	public function __construct(
		private Settings_Repository $settings
	) {}

	public function is_publicly_readable( string $code ): bool {
		if ( ! $this->valid_code( $code ) ) {
			return false;
		}
		$settings = $this->snapshot();
		$record   = $settings['languages'][ $code ] ?? null;

		return is_array( $record ) && ! empty( $record['active'] );
	}

	/** Registered canonical, deleting, and staged storage-alias codes remain readable internally. */
	public function is_registered_storage_readable( string $code ): bool {
		if ( ! $this->valid_code( $code ) ) {
			return false;
		}

		return null !== $this->state()->registered_source_code( $code );
	}

	public function is_retired( string $code ): bool {
		if ( ! $this->valid_code( $code ) ) {
			return false;
		}

		return in_array( $code, $this->snapshot()['retired_language_codes'], true );
	}

	public function accepts_content_writes( string $code ): bool {
		return $this->valid_code( $code ) && $this->state()->accepts_content_writes( $code );
	}

	public function is_frozen( string $code ): bool {
		$this->assert_code( $code );

		return $this->state()->is_frozen( $code );
	}

	public function canonical_code( string $code ): string {
		$this->assert_code( $code );

		return $this->state()->canonical_code( $code );
	}

	/** @return array<int, string> */
	public function storage_codes( string $code ): array {
		$this->assert_code( $code );

		return $this->state()->storage_codes( $code );
	}

	public function codes_match( string $first, string $second ): bool {
		$this->assert_code( $first );
		$this->assert_code( $second );

		return $this->state()->codes_match( $first, $second );
	}

	/**
	 * @param array<string, int> $translations Storage-keyed object IDs.
	 * @return array<string, int>
	 */
	public function canonicalize_map( array $translations ): array {
		foreach ( array_keys( $translations ) as $code ) {
			$this->assert_code( (string) $code );
		}

		return $this->state()->canonicalize_map( $translations );
	}

	private function state(): Language_Mutation_View {
		$settings = $this->snapshot();
		if ( null === $this->mutation_view ) {
			$this->mutation_view = new Language_Mutation_View( $settings );
		}

		return $this->mutation_view;
	}

	/** @return array<string, mixed> */
	private function snapshot(): array {
		$settings   = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( null === $this->settings_snapshot || $generation !== $this->settings_generation ) {
			$this->settings_snapshot   = Language_Commands::normalize_settings( $settings );
			$this->mutation_view       = null;
			$this->settings_generation = $generation;
		}

		return $this->settings_snapshot;
	}

	private function assert_code( string $code ): void {
		if ( ! $this->valid_code( $code ) ) {
			throw new DomainException( 'Language codes must contain exactly two lowercase letters.' );
		}
	}

	private function valid_code( string $code ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $code );
	}
}
