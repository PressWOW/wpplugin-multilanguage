<?php
/**
 * Authoritative content mode policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes;

use DomainException;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

final class Content_Mode_Registry {

	public function __construct(
		private Type_Registry $post_types,
		private Taxonomy_Registry $taxonomies,
		private Settings_Repository $settings
	) {}

	public function post_mode( string $post_type ): ?Content_Mode {
		return $this->mode( 'post_type_modes', $post_type );
	}

	public function taxonomy_mode( string $taxonomy ): ?Content_Mode {
		return $this->mode( 'taxonomy_modes', $taxonomy );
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

	/**
	 * Discard request-cached mode state at an external coordination boundary.
	 */
	public function refresh(): void {
		wp_cache_delete( Settings_Repository::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	public function set_post_mode( string $post_type, ?Content_Mode $mode ): void {
		if ( ! $this->post_types->can_configure( $post_type ) ) {
			throw new DomainException( 'The post type is not available for multilingual configuration.' );
		}

		$this->set_mode( 'post_type_modes', $post_type, $mode );
	}

	public function set_taxonomy_mode( string $taxonomy, ?Content_Mode $mode ): void {
		if ( ! $this->taxonomies->can_configure( $taxonomy ) ) {
			throw new DomainException( 'The taxonomy is not available for multilingual configuration.' );
		}

		$this->set_mode( 'taxonomy_modes', $taxonomy, $mode );
	}

	private function mode( string $key, string $type ): ?Content_Mode {
		$settings = $this->settings->read();
		$modes    = $settings[ $key ] ?? array();
		$value    = is_array( $modes ) ? $modes[ $type ] ?? null : null;

		return is_string( $value ) ? Content_Mode::tryFrom( $value ) : null;
	}

	/** @return array<int, string> */
	private function types_for_mode( string $key, Content_Mode $mode ): array {
		$settings = $this->settings->read();
		$stored   = $settings[ $key ] ?? array();
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$types = array_keys(
			array_filter(
				$stored,
				static fn( mixed $value ): bool => $mode->value === $value
			)
		);
		$types = array_values( array_filter( $types, 'is_string' ) );
		sort( $types );

		return $types;
	}

	private function set_mode( string $key, string $type, ?Content_Mode $mode ): void {
		$this->settings->mutate(
			static function ( array $settings ) use ( $key, $type, $mode ): array {
				$modes = isset( $settings[ $key ] ) && is_array( $settings[ $key ] )
					? $settings[ $key ]
					: array();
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
