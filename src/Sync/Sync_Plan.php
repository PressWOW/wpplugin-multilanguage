<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Resolves valid per-type copy and link selections without exposing arbitrary metadata. */
final class Sync_Plan {

	public function __construct( private Field_Registry $registry, private Settings_Repository $settings ) {}

	/** @return array<string, Field_Definition> */
	public function copy_fields( string $object_kind, string $object_type ): array {
		return $this->resolve( $object_kind, $object_type, true );
	}

	/** @return array<string, Field_Definition> */
	public function linked_fields( string $object_kind, string $object_type ): array {
		return $this->resolve( $object_kind, $object_type, false );
	}

	/** @return array<string, Field_Definition> */
	public function attachment_selection( string $key ): array {
		return $this->resolve( 'attachment', 'attachment', 'copy' === $key );
	}

	/** @return array{definitions: array<string, Field_Definition>, linked: array<string, Field_Definition>, meta_keys: array<string, string>} */
	public function attachment_snapshot(): array {
		$definitions = $this->registry->attachment_fields();
		return array(
			'definitions' => $definitions,
			'linked'      => $this->resolve( 'attachment', 'attachment', false, $definitions ),
			'meta_keys'   => array_filter( array_map( static fn( Field_Definition $d ): ?string => $d->meta_key(), $definitions ), 'is_string' ),
		);
	}

	/** @return array<string, Field_Definition> */
	public function available( string $object_kind, string $object_type ): array {
		return match ( $object_kind ) {
			'attachment' => $this->registry->attachment_fields(),
			'term'       => $this->registry->term_fields( $object_type ),
			default      => $this->registry->post_fields( $object_type ),
		};
	}

	/**
	 * @param array<string, Field_Definition>|null $available
	 * @return array<string, Field_Definition>
	 */
	private function resolve( string $object_kind, string $object_type, bool $copy, ?array $available = null ): array {
		$available ??= $this->available( $object_kind, $object_type );
		$selection   = $this->selection( $object_kind, $object_type, $copy ? 'copy' : 'link' );
		$defaults    = array_keys( array_filter( $available, static fn( Field_Definition $f ): bool => $copy ? $f->copy_default : $f->link_default ) );
		$keys        = null === $selection ? $defaults : ( 'attachment' === $object_kind ? $selection : array_merge( $selection, array_diff( $defaults, $this->registry->built_in_keys( $object_kind, $object_type ) ) ) );
		$selected    = array_filter( array_intersect_key( $available, array_fill_keys( $keys, true ) ), static fn( Field_Definition $d ): bool => $copy ? $d->copy_allowed : $d->link_allowed );
		return 'attachment' === $object_kind && ! $copy ? array_intersect_key( $available, array_fill_keys( $this->registry->attachment_locked_keys(), true ) ) + $selected : $selected;
	}

	/** @return array<int, string>|null */
	private function selection( string $kind, string $type, string $mode ): ?array {
		$selections = $this->settings->read()['field_selections'] ?? null;
		if ( ! is_array( $selections ) || ! is_array( $selections[ $kind ] ?? null ) || ! is_array( $selections[ $kind ][ $type ] ?? null ) || ! array_key_exists( $mode, $selections[ $kind ][ $type ] ) ) {
			return null;
		}
		$value = $selections[ $kind ][ $type ][ $mode ];
		return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'strval', $value ), static fn( string $k ): bool => '' !== $k ) ) ) : array();
	}
}
