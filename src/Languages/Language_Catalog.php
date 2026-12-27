<?php
/**
 * Validated language catalog.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Owns ordered language lookup over normalized settings snapshots. */
final class Language_Catalog {

	private int $cached_generation = -1;

	/** @var array<string, mixed>|null */
	private ?array $cached_snapshot = null;

	/** @var array<string, Language>|null */
	private ?array $cached_all = null;

	/** @var array<string, Language>|null */
	private ?array $cached_active = null;

	private ?Language $cached_default = null;

	/** @var array<int, string>|null */
	private ?array $cached_retired = null;

	public function __construct(
		private Language_Validator $validator,
		private Settings_Repository $settings
	) {}

	/** @return array<string, Language> */
	public function all( bool $active_only = false ): array {
		$this->sync_cache();

		return $active_only ? ( $this->cached_active ?? array() ) : ( $this->cached_all ?? array() );
	}

	public function get( string $code ): ?Language {
		$code = $this->validator->validate_code( $code );

		return $this->all()[ $code ] ?? null;
	}

	/** Registered inactive languages and temporary aliases are available only to internal readers. */
	public function get_for_internal_read( string $code ): ?Language {
		$code      = $this->validator->validate_code( $code );
		$languages = $this->all();
		if ( isset( $languages[ $code ] ) ) {
			return $languages[ $code ];
		}

		$settings = $this->snapshot();
		$source   = ( new Language_Mutation_View( $settings ) )->registered_source_code( $code );
		if ( null === $source || ! isset( $settings['languages'][ $source ] ) || ! is_array( $settings['languages'][ $source ] ) ) {
			return null;
		}

		return $this->validator->validate( array_merge( $settings['languages'][ $source ], array( 'code' => $code ) ) );
	}

	public function default(): ?Language {
		$this->sync_cache();

		return $this->cached_default;
	}

	/** @return array<int, string> */
	public function retired_codes(): array {
		$this->sync_cache();

		return $this->cached_retired ?? array();
	}

	/** @return array<string, mixed> */
	private function snapshot(): array {
		$this->sync_cache();

		return $this->cached_snapshot ?? array();
	}

	private function sync_cache(): void {
		$raw        = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( null !== $this->cached_snapshot && $generation === $this->cached_generation ) {
			return;
		}

		$snapshot  = Language_Commands::normalize_settings( $raw );
		$languages = array();
		foreach ( $snapshot['languages'] as $code => $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			$language                     = $this->validator->validate( array_merge( $data, array( 'code' => $code ) ) );
			$languages[ $language->code ] = $language;
		}
		uasort(
			$languages,
			static function ( Language $first, Language $second ): int {
				$position = $first->position <=> $second->position;

				return 0 !== $position ? $position : $first->code <=> $second->code;
			}
		);

		$active = array_filter(
			$languages,
			static fn( Language $language ): bool => $language->active
		);

		$default_code = (string) $snapshot['default_language'];
		$default      = '' !== $default_code && isset( $active[ $default_code ] ) ? $active[ $default_code ] : null;

		$retired = array_values(
			array_filter(
				$snapshot['retired_language_codes'],
				static fn( mixed $code ): bool => is_string( $code ) && 1 === preg_match( '/^[a-z]{2}$/D', $code )
			)
		);

		$this->cached_snapshot   = $snapshot;
		$this->cached_all        = $languages;
		$this->cached_active     = $active;
		$this->cached_default    = $default;
		$this->cached_retired    = $retired;
		$this->cached_generation = $generation;
	}
}
