<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes;

use DomainException;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Options\Option_CAS_Store;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Content_Mode_Registry {

	private int $cached_generation = -1;
	/** @var array<string, array<string, Content_Mode>> */
	private array $mode_maps = array();
	/** @var array<string, array<string, array<int, string>>> */
	private array $mode_lists = array();

	public function __construct( private Type_Registry $post_types, private Taxonomy_Registry $taxonomies, private Settings_Repository $settings ) {}

	public function post_mode( string $post_type ): ?Content_Mode {
		$this->sync_cache();
		return $this->mode_maps['post_type_modes'][ $post_type ] ?? null;
	}

	public function taxonomy_mode( string $taxonomy ): ?Content_Mode {
		$this->sync_cache();
		return $this->mode_maps['taxonomy_modes'][ $taxonomy ] ?? null;
	}

	/** @return array<int, string> */
	public function linked_post_types(): array {
		return $this->types_for_mode( 'post_type_modes', Content_Mode::LINKED );
	}

	/** @return array<int, string> */
	public function integrated_post_types(): array {
		return $this->types_for_mode( 'post_type_modes', Content_Mode::INTEGRATED );
	}

	/** @return array<int, string> */
	public function linked_taxonomies(): array {
		return $this->types_for_mode( 'taxonomy_modes', Content_Mode::LINKED );
	}

	/** @return array<int, string> */
	public function integrated_taxonomies(): array {
		return $this->types_for_mode( 'taxonomy_modes', Content_Mode::INTEGRATED );
	}

	public function is_linked_post_type( string $post_type ): bool {
		return Content_Mode::LINKED === $this->post_mode( $post_type );
	}

	public function is_integrated_post_type( string $post_type ): bool {
		return Content_Mode::INTEGRATED === $this->post_mode( $post_type );
	}

	public function is_linked_taxonomy( string $taxonomy ): bool {
		return Content_Mode::LINKED === $this->taxonomy_mode( $taxonomy );
	}

	public function is_integrated_taxonomy( string $taxonomy ): bool {
		return Content_Mode::INTEGRATED === $this->taxonomy_mode( $taxonomy );
	}

	public function refresh(): void {
		Option_CAS_Store::delete_option_cache( Settings_Repository::OPTION );
		$this->settings->handle_option_change( Settings_Repository::OPTION );
		$this->cached_generation = -1;
	}

	public function set_post_mode( string $post_type, ?Content_Mode $mode ): void {
		$this->set_mode( 'post_type_modes', $post_type, $mode, $this->post_types->can_configure( $post_type ), 'The post type is not available for multilingual configuration.' );
	}

	public function set_taxonomy_mode( string $taxonomy, ?Content_Mode $mode ): void {
		$this->set_mode( 'taxonomy_modes', $taxonomy, $mode, $this->taxonomies->can_configure( $taxonomy ), 'The taxonomy is not available for multilingual configuration.' );
	}

	/** @return array<int, string> */
	private function types_for_mode( string $key, Content_Mode $mode ): array {
		$this->sync_cache();
		return $this->mode_lists[ $key ][ $mode->value ] ?? array();
	}

	private function sync_cache(): void {
		$settings   = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( $generation === $this->cached_generation ) {
			return;
		}
		$this->mode_maps  = array();
		$this->mode_lists = array();
		foreach ( array( 'post_type_modes', 'taxonomy_modes' ) as $section ) {
			foreach ( is_array( $settings[ $section ] ?? null ) ? $settings[ $section ] : array() as $type => $value ) {
				$mode = is_string( $type ) && is_string( $value ) ? Content_Mode::tryFrom( $value ) : null;
				if ( null !== $mode ) {
					$this->mode_maps[ $section ][ $type ]           = $mode;
					$this->mode_lists[ $section ][ $mode->value ][] = $type;
				}
			}
			foreach ( array_keys( $this->mode_lists[ $section ] ?? array() ) as $mode_key ) {
				sort( $this->mode_lists[ $section ][ $mode_key ] );
			}
		}
		$this->cached_generation = $generation;
	}

	private function set_mode( string $key, string $type, ?Content_Mode $mode, bool $allowed, string $message ): void {
		if ( ! $allowed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception message.
			throw new DomainException( $message );
		}
		$this->settings->mutate(
			static function ( array $settings ) use ( $key, $type, $mode ): array {
				$modes = is_array( $settings[ $key ] ?? null ) ? $settings[ $key ] : array();
				if ( null === $mode ) {
					unset( $modes[ $type ] );
				} else {
					$modes[ $type ] = $mode->value;
				}
				ksort( $modes );
				$settings[ $key ] = $modes;
				return array(
					'settings' => $settings,
					'result'   => null,
				);
			}
		);
	}
}
