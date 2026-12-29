<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Configuration;

final class Taxonomy_Registry extends Abstract_Object_Registry {

	public function can_configure( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );
		return false !== $object && ! empty( $object->show_ui ) && in_array( $taxonomy, $this->filtered( array( $taxonomy ), true ), true );
	}

	public function registration_opted_in( string $name ): bool {
		$object = get_taxonomy( $name );
		return false !== $object && true === ( get_object_vars( $object )['multilanguage'] ?? false );
	}

	public function can_enable( string $taxonomy ): bool {
		return $this->can_configure( $taxonomy );
	}

	protected function filter_hook(): string {
		return 'pwmlang_supported_taxonomies';
	}

	protected function exists( string $name ): bool {
		return taxonomy_exists( $name );
	}

	/** @return array<int, string> */
	protected function all_registered_names(): array {
		return array_values( get_taxonomies( array(), 'names' ) );
	}
}
