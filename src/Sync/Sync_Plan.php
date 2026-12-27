<?php
/**
 * Per-type copy and link plan.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Options\Settings_Repository;

/**
 * Resolves valid selections without exposing arbitrary metadata.
 */
final class Sync_Plan {

	public function __construct(
		private Field_Registry $registry,
		private Settings_Repository $settings
	) {}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function copy_fields( string $object_kind, string $object_type ): array {
		$available = $this->available( $object_kind, $object_type );
		$selection = $this->selection( $object_kind, $object_type, 'copy' );
		$selected  = $this->selected_keys( $object_kind, $object_type, $available, $selection, true );

		return $this->select( $available, $selected, true );
	}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function linked_fields( string $object_kind, string $object_type ): array {
		$available = $this->available( $object_kind, $object_type );
		$selection = $this->selection( $object_kind, $object_type, 'link' );
		$selected  = $this->selected_keys( $object_kind, $object_type, $available, $selection, false );

		return $this->select(
			$available,
			$selected,
			false
		);
	}

	/**
	 * @param array<string, Field_Definition> $available Available fields.
	 * @return array<int, string>
	 */
	private function default_keys( array $available, bool $copy ): array {
		return array_keys(
			array_filter(
				$available,
				static fn( Field_Definition $field ): bool => $copy ? $field->copy_default() : $field->link_default()
			)
		);
	}

	/**
	 * Keep late consumer defaults effective without making provider defaults mandatory.
	 *
	 * @param array<string, Field_Definition>                   $available Available fields.
	 * @param array{configured: bool, keys: array<int, string>} $selection Saved selection state.
	 * @return array<int, string>
	 */
	private function selected_keys(
		string $object_kind,
		string $object_type,
		array $available,
		array $selection,
		bool $copy
	): array {
		$defaults = $this->default_keys( $available, $copy );
		if ( ! $selection['configured'] ) {
			return $defaults;
		}
		$consumer_defaults = array_values(
			array_diff( $defaults, $this->registry->built_in_keys( $object_kind, $object_type ) )
		);

		return array_values( array_unique( array_merge( $selection['keys'], $consumer_defaults ) ) );
	}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function available( string $object_kind, string $object_type ): array {
		return 'term' === $object_kind
		? $this->registry->term_fields( $object_type )
		: $this->registry->post_fields( $object_type );
	}

	/**
	 * @return array{configured: bool, keys: array<int, string>}
	 */
	private function selection( string $kind, string $type, string $mode ): array {
		$settings   = $this->settings->read();
		$selections = $settings['field_selections'] ?? array();
		if ( ! is_array( $selections ) ) {
			return array(
				'configured' => false,
				'keys'       => array(),
			);
		}
		$kinds = $selections[ $kind ] ?? array();
		if ( ! is_array( $kinds ) ) {
			return array(
				'configured' => false,
				'keys'       => array(),
			);
		}
		$type_selection = $kinds[ $type ] ?? array();
		if ( ! is_array( $type_selection ) || ! array_key_exists( $mode, $type_selection ) ) {
			return array(
				'configured' => false,
				'keys'       => array(),
			);
		}
		$value = $type_selection[ $mode ];
		if ( ! is_array( $value ) ) {
			return array(
				'configured' => true,
				'keys'       => array(),
			);
		}

		return array(
			'configured' => true,
			'keys'       => array_values(
				array_unique(
					array_filter( array_map( 'strval', $value ), static fn( string $key ): bool => '' !== $key )
				)
			),
		);
	}

	/**
	 * @param array<string, Field_Definition> $available Available fields.
	 * @param array<int, string>              $selected Selected keys.
	 * @return array<string, Field_Definition>
	 */
	private function select( array $available, array $selected, bool $copy ): array {
		$fields = array();
		foreach ( $available as $key => $definition ) {
			if (
				in_array( $key, $selected, true )
				&& ( $copy ? $definition->copy_allowed() : $definition->link_allowed() )
			) {
				$fields[ $key ] = $definition;
			}
		}

		return $fields;
	}
}
