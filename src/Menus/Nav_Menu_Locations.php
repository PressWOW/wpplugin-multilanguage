<?php
/**
 * Per-language classic navigation menu locations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Menus;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

/**
 * Stores and resolves per-language theme menu locations while keeping native default storage intact.
 */
final class Nav_Menu_Locations implements Hookable {

	public const OPTION = 'pwmlang_nav_menu_locations';

	private bool $reading_raw_theme_mod = false;

	public function __construct(
		private Language_Catalog $languages,
		private Scoped_Context $context
	) {}

	public function register_hooks(): void {
		add_filter( 'theme_mod_nav_menu_locations', array( $this, 'filter_theme_mod' ) );
		add_action( 'wp_delete_nav_menu', array( $this, 'on_delete_nav_menu' ) );
	}

	/**
	 * Substitute non-default active language menu locations when resolving theme mods.
	 */
	public function filter_theme_mod( mixed $value ): mixed {
		if ( $this->reading_raw_theme_mod ) {
			return $value;
		}
		$current = $this->context->current();
		if ( $current->all_languages || null === $current->code ) {
			return $value;
		}
		if ( is_admin() && 'scoped' !== $current->source ) {
			return $value;
		}
		$language = $this->languages->get( $current->code );
		$default  = $this->languages->default();
		if ( null === $language || ! $language->active || ( null !== $default && $default->code === $language->code ) ) {
			return $value;
		}

		$locations = $this->normalize_locations( $value );
		foreach ( $this->raw_overrides() as $location => $lang_map ) {
			$menu_id = (int) ( $lang_map[ $language->code ] ?? 0 );
			if ( 0 < $menu_id && is_nav_menu( $menu_id ) ) {
				$locations[ $location ] = $menu_id;
			}
		}

		return $locations;
	}

	/**
	 * Return effective menu location assignments for an active language.
	 *
	 * @return array<string, int>
	 */
	public function get_locations( ?string $language = null ): array {
		$code = null === $language
		? ( $this->context->current()->code ?? $this->languages->default()->code ?? '' )
		: $language;
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return array();
		}
		$record = $this->languages->get( $code );
		if ( null === $record || ! $record->active ) {
			return array();
		}

		$locations = $this->raw_default_locations();
		$default   = $this->languages->default();
		if ( null !== $default && $default->code === $record->code ) {
			return $locations;
		}

		foreach ( $this->raw_overrides() as $location => $lang_map ) {
			$menu_id = (int) ( $lang_map[ $record->code ] ?? 0 );
			if ( 0 < $menu_id && is_nav_menu( $menu_id ) ) {
				$locations[ $location ] = $menu_id;
			}
		}

		return $locations;
	}

	/**
	 * Assign or clear a registered theme menu location for an active language.
	 */
	public function set_location( string $location, int $menu_id, string $language ): bool {
		if ( '' === $location || ! array_key_exists( $location, get_registered_nav_menus() ) ) {
			return false;
		}
		if ( 0 > $menu_id || ( 0 < $menu_id && ! is_nav_menu( $menu_id ) ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			return false;
		}
		$record = $this->languages->get( $language );
		if ( null === $record || ! $record->active ) {
			return false;
		}

		$default = $this->languages->default();
		if ( null !== $default && $default->code === $record->code ) {
			$locations = $this->raw_default_locations();
			if ( 0 < $menu_id ) {
				$locations[ $location ] = $menu_id;
			} else {
				unset( $locations[ $location ] );
			}
			set_theme_mod( 'nav_menu_locations', $locations );

			return true;
		}

		$stylesheet = (string) get_stylesheet();
		$stored     = $this->read_option();
		if ( 0 < $menu_id ) {
			$stored[ $stylesheet ][ $location ][ $record->code ] = $menu_id;
		} elseif ( isset( $stored[ $stylesheet ][ $location ][ $record->code ] ) ) {
			unset( $stored[ $stylesheet ][ $location ][ $record->code ] );
			$stored = $this->prune( $stored );
		}
		$this->write_option( $stored );

		return true;
	}

	/**
	 * Return stored per-location overrides for one stylesheet.
	 *
	 * @return array<string, array<string, int>>
	 */
	public function raw_overrides( ?string $stylesheet = null ): array {
		$stylesheet ??= (string) get_stylesheet();
		$stored       = $this->read_option();

		return $stored[ $stylesheet ] ?? array();
	}

	/**
	 * Remove deleted navigation menu IDs from stored per-language overrides.
	 */
	public function on_delete_nav_menu( mixed $term_id ): void {
		if ( ! is_numeric( $term_id ) || 1 > (int) $term_id ) {
			return;
		}
		$term_id = (int) $term_id;
		$stored  = $this->read_option();
		$changed = false;
		foreach ( $stored as $stylesheet => $locations ) {
			foreach ( $locations as $location => $lang_map ) {
				foreach ( $lang_map as $code => $assigned ) {
					if ( $assigned === $term_id ) {
						unset( $stored[ $stylesheet ][ $location ][ $code ] );
						$changed = true;
					}
				}
			}
		}
		if ( $changed ) {
			$this->write_option( $this->prune( $stored ) );
		}
	}

	/**
	 * Rename or remove stored overrides during language code changes and deletions.
	 */
	public function migrate_language( string $source, ?string $target ): void {
		$stored  = $this->read_option();
		$changed = false;
		foreach ( $stored as $stylesheet => $locations ) {
			foreach ( $locations as $location => $lang_map ) {
				if ( ! isset( $lang_map[ $source ] ) ) {
					continue;
				}
				$menu_id = $lang_map[ $source ];
				unset( $stored[ $stylesheet ][ $location ][ $source ] );
				if ( null !== $target && '' !== $target && ! isset( $stored[ $stylesheet ][ $location ][ $target ] ) ) {
					$stored[ $stylesheet ][ $location ][ $target ] = $menu_id;
				}
				$changed = true;
			}
		}
		if ( $changed ) {
			$this->write_option( $this->prune( $stored ) );
		}
	}

	/**
	 * Check whether any stored override still references one language code.
	 */
	public function has_language( string $code ): bool {
		foreach ( $this->read_option() as $locations ) {
			foreach ( $locations as $lang_map ) {
				if ( isset( $lang_map[ $code ] ) ) {
					return true;
				}
			}
		}

		return false;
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
		if ( ! is_array( $value ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $value as $location => $menu_id ) {
			if ( is_string( $location ) && '' !== $location && is_numeric( $menu_id ) ) {
				$normalized[ $location ] = absint( $menu_id );
			}
		}

		return $normalized;
	}

	/** @return array<string, array<string, array<string, int>>> */
	private function read_option(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $raw as $stylesheet => $locations ) {
			if ( ! is_string( $stylesheet ) || '' === $stylesheet || ! is_array( $locations ) ) {
				continue;
			}
			foreach ( $locations as $location => $lang_map ) {
				if ( ! is_string( $location ) || '' === $location || ! is_array( $lang_map ) ) {
					continue;
				}
				foreach ( $lang_map as $code => $menu_id ) {
					if ( is_string( $code ) && 1 === preg_match( '/^[a-z]{2}$/D', $code ) && is_numeric( $menu_id ) && 0 < (int) $menu_id ) {
						$normalized[ $stylesheet ][ $location ][ $code ] = (int) $menu_id;
					}
				}
			}
		}

		return $normalized;
	}

	/**
	 * @param array<string, array<string, array<string, int>>> $stored Stored map.
	 */
	private function write_option( array $stored ): void {
		if ( array() === $stored ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * @param array<string, array<string, array<string, int>>> $stored Stored map.
	 * @return array<string, array<string, array<string, int>>>
	 */
	private function prune( array $stored ): array {
		foreach ( $stored as $stylesheet => $locations ) {
			foreach ( $locations as $location => $lang_map ) {
				if ( array() === $lang_map ) {
					unset( $stored[ $stylesheet ][ $location ] );
				}
			}
			if ( array() === $stored[ $stylesheet ] ) {
				unset( $stored[ $stylesheet ] );
			}
		}

		return $stored;
	}
}
