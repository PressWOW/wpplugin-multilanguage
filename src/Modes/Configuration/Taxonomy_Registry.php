<?php
/**
 * Taxonomy multilingual registration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Configuration;

/**
 * Reads the retained custom `multilanguage` taxonomy argument.
 */
final class Taxonomy_Registry {

	/**
	 * Whether a registered editable taxonomy may have a multilingual mode.
	 */
	public function can_configure( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );

		return false !== $object
		&& ! empty( $object->show_ui )
		&& in_array( $taxonomy, $this->filtered( array( $taxonomy ), true ), true );
	}

	/**
	 * Whether code opted a taxonomy into multilingual support.
	 */
	public function registration_opted_in( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		if ( false === $object ) {
			return false;
		}

		$properties = get_object_vars( $object );

		return true === ( $properties['multilanguage'] ?? false );
	}

	/**
	 * Whether a settings request targets a real editable taxonomy.
	 */
	public function can_enable( string $taxonomy ): bool {
		return $this->can_configure( $taxonomy );
	}

	/**
	 * Return registered code opt-ins.
	 *
	 * @return array<int, string>
	 */
	public function registration_opt_ins(): array {
		$taxonomies = array_filter(
			get_taxonomies( array(), 'names' ),
			fn( string $taxonomy ): bool => $this->registration_opted_in( $taxonomy )
		);
		$taxonomies = $this->filtered( array_values( $taxonomies ), false );
		sort( $taxonomies );

		return $taxonomies;
	}

	/**
	 * Apply the stable explicit taxonomy integration allowlist.
	 *
	 * @param array<int, string> $taxonomies Eligible taxonomies.
	 * @return array<int, string>
	 */
	private function filtered( array $taxonomies, bool $for_settings ): array {
		/**
		 * Filters taxonomies eligible for multilingual support.
		 *
		 * @param mixed $taxonomies   Eligible taxonomy names. Invalid callback values are discarded.
		 * @param bool  $for_settings Whether the inventory is for settings.
		 */
		$taxonomies = apply_filters( 'pwmlang_supported_taxonomies', $taxonomies, $for_settings );
		if ( ! is_array( $taxonomies ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					$taxonomies,
					static fn( mixed $taxonomy ): bool => is_string( $taxonomy ) && taxonomy_exists( $taxonomy )
				)
			)
		);
	}
}
