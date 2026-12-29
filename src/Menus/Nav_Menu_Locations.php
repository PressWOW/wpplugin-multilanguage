<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Menus;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

final class Nav_Menu_Locations implements Hookable {

	public const OPTION = 'pwmlang_nav_menu_locations';

	private bool $reading_raw_theme_mod = false;
	/** @var array<string, array<string, int>> */
	private array $resolved_overrides_cache = array();
	private mixed $last_raw_option          = null;
	/** @var array<string, array<string, array<string, int>>>|null */
	private ?array $normalized_option = null;

	public function __construct( private Language_Catalog $languages, private Scoped_Context $context ) {}

	public function register_hooks(): void {
		add_filter( 'theme_mod_nav_menu_locations', array( $this, 'filter_theme_mod' ) );
		add_action( 'wp_delete_nav_menu', array( $this, 'on_delete_nav_menu' ) );
		add_action( 'switch_theme', array( $this, 'clear_memo' ) );
	}

	public function clear_memo(): void {
		$this->resolved_overrides_cache = array();
		$this->last_raw_option          = null;
		$this->normalized_option        = null;
	}

	public function filter_theme_mod( mixed $value ): mixed {
		$c = $this->context->current();
		return $this->reading_raw_theme_mod || $c->all_languages || null === $c->code || ( is_admin() && 'scoped' !== $c->source ) || ! $this->is_active_language( $c->code ) || $this->languages->default()?->code === $c->code ? $value : $this->apply_overrides( $this->normalize_locations( $value ), $c->code );
	}

	/** @return array<string, int> */
	public function get_locations( ?string $language = null ): array {
		$code = $language ?? $this->context->current()->code ?? $this->languages->default()->code ?? '';
		return $this->is_active_language( $code ) ? ( $this->languages->default()?->code === $code ? $this->raw_default_locations() : $this->apply_overrides( $this->raw_default_locations(), $code ) ) : array();
	}

	public function set_location( string $location, int $menu_id, string $language ): bool {
		if ( ! $this->is_valid_assignment( $location, $menu_id, $language, get_registered_nav_menus() ) ) {
			return false;
		}
		if ( $this->languages->default()?->code === $language ) {
			set_theme_mod( 'nav_menu_locations', 0 < $menu_id ? array_replace( $this->raw_default_locations(), array( $location => $menu_id ) ) : array_diff_key( $this->raw_default_locations(), array( $location => true ) ) );
		} else {
			$this->set_locations_batch( array( compact( 'location', 'menu_id', 'language' ) ) );
		}
		return true;
	}

	/** @param array<int, array{location: string, menu_id: int, language: string}> $assignments */
	public function set_locations_batch( array $assignments ): void {
		$sheet      = (string) get_stylesheet();
		$default    = $this->languages->default()?->code;
		$registered = get_registered_nav_menus();
		$stored     = $this->read_option();
		$next       = $stored;
		foreach ( $assignments as [ 'location' => $location, 'menu_id' => $menu_id, 'language' => $language ] ) {
			if ( $default !== $language && $this->is_valid_assignment( $location, $menu_id, $language, $registered ) ) {
				unset( $next[ $sheet ][ $location ][ $language ] );
				if ( 0 < $menu_id ) {
					$next[ $sheet ][ $location ][ $language ] = $menu_id;
				}
			}
		}
		if ( $next !== $stored ) {
			$this->write_option( $next );
		}
	}

	/** @return array<string, array<string, int>> */
	public function raw_overrides( ?string $stylesheet = null ): array {
		return $this->read_option()[ $stylesheet ?? (string) get_stylesheet() ] ?? array();
	}

	public function on_delete_nav_menu( mixed $term_id ): void {
		if ( is_numeric( $term_id ) && 0 < (int) $term_id ) {
			$this->mutate_stored( static fn( array $map ): array => array_filter( $map, static fn( int $m ): bool => $m !== (int) $term_id ) );
			$this->clear_memo();
		}
	}

	public function migrate_language( string $source, ?string $target ): void {
		$this->mutate_stored( static fn( array $map ): array => ! isset( $map[ $source ] ) ? $map : array_diff_key( $map, array( $source => true ) ) + ( null !== $target && '' !== $target ? array( $target => $map[ $source ] ) : array() ) );
	}

	public function has_language( string $code ): bool {
		return array_any( $this->read_option(), static fn( array $locs ): bool => array_any( $locs, static fn( array $map ): bool => isset( $map[ $code ] ) ) );
	}

	/** @param array<string, int> $locations
	 * @return array<string, int> */
	private function apply_overrides( array $locations, string $code ): array {
		$stylesheet                               = (string) get_stylesheet();
		$key                                      = $stylesheet . '|' . $code;
		$this->resolved_overrides_cache[ $key ] ??= array_filter( array_map( static fn( array $map ): int => $map[ $code ] ?? 0, $this->raw_overrides( $stylesheet ) ), static fn( int $id ): bool => 0 < $id && is_nav_menu( $id ) );
		return array_replace( $locations, $this->resolved_overrides_cache[ $key ] );
	}

	private function is_active_language( string $code ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $code ) && ( $this->languages->get( $code )->active ?? false );
	}

	/** @param array<string, string> $registered */
	private function is_valid_assignment( string $location, int $menu_id, string $language, array $registered ): bool {
		return '' !== $location && array_key_exists( $location, $registered ) && 0 <= $menu_id && ( 0 === $menu_id || is_nav_menu( $menu_id ) ) && $this->is_active_language( $language );
	}

	/** @param callable(array<string, int>): array<string, int> $mutator */
	private function mutate_stored( callable $mutator ): void {
		$stored = $this->read_option();
		$next   = array_map( static fn( array $locs ): array => array_map( $mutator, $locs ), $stored );
		if ( $next !== $stored ) {
			$this->write_option( $next );
		}
	}

	/** @return array<string, int> */
	private function raw_default_locations(): array {
		$this->reading_raw_theme_mod = true;
		try {
			return $this->normalize_locations( get_theme_mod( 'nav_menu_locations' ) );
		} finally {
			$this->reading_raw_theme_mod = false;
		}
	}

	/** @return array<string, int> */
	private function normalize_locations( mixed $value ): array {
		$normalized = array();
		foreach ( is_array( $value ) ? $value : array() as $location => $menu_id ) {
			if ( is_string( $location ) && '' !== $location && is_numeric( $menu_id ) ) {
				$normalized[ $location ] = absint( $menu_id );
			}
		}
		return $normalized;
	}

	/** @return array<string, array<string, array<string, int>>> */
	private function read_option(): array {
		$raw = get_option( self::OPTION, array() );
		if ( null !== $this->normalized_option && $raw === $this->last_raw_option ) {
			return $this->normalized_option;
		}
		$this->clear_memo();
		$this->last_raw_option   = $raw;
		$this->normalized_option = array();
		foreach ( is_array( $raw ) ? $raw : array() as $sheet => $locs ) {
			foreach ( is_string( $sheet ) && '' !== $sheet && is_array( $locs ) ? $locs : array() as $loc => $map ) {
				foreach ( is_string( $loc ) && '' !== $loc && is_array( $map ) ? $map : array() as $code => $id ) {
					if ( is_string( $code ) && 1 === preg_match( '/^[a-z]{2}$/D', $code ) && is_numeric( $id ) && 0 < (int) $id ) {
						$this->normalized_option[ $sheet ][ $loc ][ $code ] = (int) $id;
					}
				}
			}
		}
		return $this->normalized_option;
	}

	/** @param array<string, array<string, array<string, int>>> $stored */
	private function write_option( array $stored ): void {
		$stored = array_filter( array_map( static fn( array $locs ): array => array_filter( $locs ), $stored ) );
		array() === $stored ? delete_option( self::OPTION ) : update_option( self::OPTION, $stored, false );
		$this->clear_memo();
	}
}
