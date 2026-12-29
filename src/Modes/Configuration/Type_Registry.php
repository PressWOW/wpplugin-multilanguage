<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Configuration;

final class Type_Registry extends Abstract_Object_Registry {

	public function can_configure( string $post_type ): bool {
		return post_type_exists( $post_type ) && 'revision' !== $post_type && in_array( $post_type, $this->filtered( array( $post_type ), true ), true );
	}

	public function registration_opted_in( string $name ): bool {
		return post_type_exists( $name ) && post_type_supports( $name, 'multilanguage' );
	}

	public function uses_block_editor( string $post_type ): bool {
		return post_type_exists( $post_type ) && post_type_supports( $post_type, 'editor' ) && use_block_editor_for_post_type( $post_type );
	}

	public function can_enable( string $post_type, bool $internal_gutenberg = false ): bool {
		return $this->can_configure( $post_type ) && ( 'attachment' === $post_type || $internal_gutenberg || $this->uses_block_editor( $post_type ) );
	}

	protected function filter_hook(): string {
		return 'pwmlang_supported_post_types';
	}

	protected function exists( string $name ): bool {
		return post_type_exists( $name );
	}

	/** @return array<int, string> */
	protected function all_registered_names(): array {
		return array_values( get_post_types( array(), 'names' ) );
	}
}
