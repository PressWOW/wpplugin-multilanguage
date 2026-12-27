<?php
/**
 * Post type multilingual eligibility.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Configuration;

/**
 * Reads WordPress post-type support and block-editor capabilities.
 */
final class Type_Registry {

	/**
	 * Whether a registered post type may have a multilingual mode.
	 */
	public function can_configure( string $post_type ): bool {
		return post_type_exists( $post_type )
		&& 'revision' !== $post_type
		&& in_array( $post_type, $this->filtered( array( $post_type ), true ), true );
	}

	/**
	 * Whether code opted a registered post type into multilingual support.
	 */
	public function registration_opted_in( string $post_type ): bool {
		return post_type_exists( $post_type ) && post_type_supports( $post_type, 'multilanguage' );
	}

	/**
	 * Whether ordinary Gutenberg translation editing can be enabled.
	 */
	public function uses_block_editor( string $post_type ): bool {
		return post_type_exists( $post_type )
		&& post_type_supports( $post_type, 'editor' )
		&& use_block_editor_for_post_type( $post_type );
	}

	/**
	 * Validate an explicit settings or internal-code enablement request.
	 */
	public function can_enable( string $post_type, bool $internal_gutenberg = false ): bool {
		if ( ! $this->can_configure( $post_type ) ) {
			return false;
		}
		if ( 'attachment' === $post_type ) {
			return true;
		}

		if ( ! $internal_gutenberg && ! $this->uses_block_editor( $post_type ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Return currently registered code opt-ins.
	 *
	 * @return array<int, string>
	 */
	public function registration_opt_ins(): array {
		$types = array_filter(
			get_post_types( array(), 'names' ),
			fn( string $post_type ): bool => $this->registration_opted_in( $post_type )
		);
		$types = $this->filtered( array_values( $types ), false );
		sort( $types );

		return $types;
	}

	/**
	 * Apply the stable explicit post-type integration allowlist.
	 *
	 * @param array<int, string> $post_types Eligible types.
	 * @return array<int, string>
	 */
	private function filtered( array $post_types, bool $for_settings ): array {
		/**
		 * Filters post types eligible for multilingual support.
		 *
		 * @param mixed $post_types   Eligible post-type names. Invalid callback values are discarded.
		 * @param bool  $for_settings Whether the inventory is for settings.
		 */
		$post_types = apply_filters( 'pwmlang_supported_post_types', $post_types, $for_settings );
		if ( ! is_array( $post_types ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					$post_types,
					static fn( mixed $post_type ): bool => is_string( $post_type ) && post_type_exists( $post_type )
				)
			)
		);
	}
}
