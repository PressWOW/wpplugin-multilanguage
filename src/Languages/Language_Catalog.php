<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Language_Catalog {

	private int $cached_generation = -1;
	/** @var array<string, mixed>|null */
	private ?array $cached_snapshot = null;
	/** @var array<string, Language> */
	private array $cached_all = array();
	/** @var array<string, Language> */
	private array $cached_active      = array();
	private ?Language $cached_default = null;
	/** @var array<int, string> */
	private array $cached_retired         = array();
	private ?Language_Mutation_View $view = null;

	public function __construct( private Language_Validator $validator, private Settings_Repository $settings ) {}

	/** @return array<string, Language> */
	public function all( bool $active_only = false ): array {
		$this->sync_cache();
		return $active_only ? $this->cached_active : $this->cached_all;
	}
	public function get( string $code ): ?Language {
		return $this->all()[ $this->validator->validate_code( $code ) ] ?? null;
	}
	public function get_for_internal_read( string $code ): ?Language {
		$code      = $this->validator->validate_code( $code );
		$languages = $this->all();
		if ( isset( $languages[ $code ] ) ) {
			return $languages[ $code ];
		}
		if ( array() === ( $this->cached_snapshot['language_mutations'] ?? array() ) ) {
			return null;
		}
		$this->view ??= new Language_Mutation_View( $this->cached_snapshot ?? array() );
		$source       = $this->view->registered_source_code( $code );
		if ( null === $source || ! isset( $languages[ $source ] ) ) {
			return null;
		}
		$base = $languages[ $source ];
		return new Language( $code, $base->locale, $base->name, $base->native_name, $base->direction, $base->position, $base->active, $base->flag );
	}
	public function default(): ?Language {
		$this->sync_cache();
		return $this->cached_default;
	}
	/** @return array<int, string> */
	public function retired_codes(): array {
		$this->sync_cache();
		return $this->cached_retired;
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
			if ( is_array( $data ) ) {
				$language                     = $this->validator->hydrate_stored( (string) $code, $data );
				$languages[ $language->code ] = $language;
			}
		}
		uasort( $languages, static fn( Language $a, Language $b ): int => array( $a->position, $a->code ) <=> array( $b->position, $b->code ) );
		$active                  = array_filter( $languages, static fn( Language $l ): bool => $l->active );
		$default_code            = (string) $snapshot['default_language'];
		$this->cached_snapshot   = $snapshot;
		$this->cached_all        = $languages;
		$this->cached_active     = $active;
		$this->cached_default    = '' !== $default_code && isset( $active[ $default_code ] ) ? $active[ $default_code ] : null;
		$this->cached_retired    = array_values( array_filter( $snapshot['retired_language_codes'], static fn( mixed $c ): bool => is_string( $c ) && Language_Validator::is_valid_code( $c ) ) );
		$this->view              = null;
		$this->cached_generation = $generation;
	}
}
