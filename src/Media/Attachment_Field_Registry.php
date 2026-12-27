<?php
/**
 * Attachment synchronization field registry.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Meta_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Meta_Key_Policy;
use RuntimeException;
use WP_Error;
use WP_Post;

/**
 * Publishes safe attachment fields and resolves per-site copy/link choices.
 */
final class Attachment_Field_Registry {

	private ?Closure $filter;

	/**
	 * @param callable|null           $filter   Testable filter dispatcher.
	 * @param array<string, mixed>|null $settings Optional settings snapshot.
	 * @param callable|null           $parent_mapper Maps a parent to the target language.
	 */
	public function __construct(
		?callable $filter = null,
		private Settings_Repository|array|null $settings = null,
		private mixed $parent_mapper = null
	) {
		$this->filter = null === $filter ? null : Closure::fromCallable( $filter );
	}

	/**
	 * Return the stable, validated attachment field map.
	 *
	 * @return array<string, Field_Definition>
	 */
	public function available(): array {
		$fields = array(
			'title'          => $this->post_field( 'title', $this->label( 'Title' ), true, true ),
			'caption'        => $this->post_field( 'caption', $this->label( 'Caption' ), true, true ),
			'description'    => $this->post_field( 'description', $this->label( 'Description' ), true, true ),
			'alt_text'       => $this->meta_field( 'alt_text', $this->label( 'Alternative text' ), '_wp_attachment_image_alt', true, true ),
			'attached_file'  => $this->meta_field( 'attached_file', $this->label( 'Attached file' ), '_wp_attached_file', true, true ),
			'mime_type'      => $this->post_field( 'mime_type', $this->label( 'MIME type' ), true, true ),
			'metadata'       => $this->meta_field( 'metadata', $this->label( 'Dimensions and generated sizes' ), '_wp_attachment_metadata', true, true ),
			'original_image' => $this->meta_field( 'original_image', $this->label( 'Original image' ), '_wp_original_image', true, true ),
			'backup_sizes'   => $this->meta_field( 'backup_sizes', $this->label( 'Backup sizes' ), '_wp_attachment_backup_sizes', true, true ),
			'parent'         => new Field_Definition(
				'attachment',
				'parent',
				$this->label( 'Parent' ),
				$this->post_field_adapter( 'parent' ),
				true,
				true,
				null,
				is_callable( $this->parent_mapper ) ? $this->parent_mapper : null
			),
		);

		$registrations = $this->apply( $fields );
		foreach ( $registrations as $key => $registration ) {
			if ( isset( $fields[ $key ] ) || ! is_array( $registration ) ) {
				continue;
			}
			$definition = $this->integration_definition( $registration );
			if ( null !== $definition ) {
				$fields[ $definition->key() ] = $definition;
			}
		}

		return $fields;
	}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function copy_fields(): array {
		return $this->selected(
			'copy',
			array( 'title', 'caption', 'description', 'alt_text', 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' )
		);
	}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function linked_fields(): array {
		$selected = $this->selected(
			'link',
			array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' )
		);
		$physical = array_intersect_key(
			$this->available(),
			array_fill_keys( array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' ), true )
		);

		return $physical + $selected;
	}

	/**
	 * Physical metadata keys that must remain shared even if settings are damaged.
	 *
	 * @return array<int, string>
	 */
	public function physical_meta_keys(): array {
		$keys = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_original_image', '_wp_attachment_backup_sizes' );
		foreach ( $this->linked_fields() as $definition ) {
			$key = $this->meta_key( $definition->key() );
			if ( null !== $key ) {
				$keys[] = $key;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	public function meta_key( string $field_key ): ?string {
		$built_in = array(
			'alt_text'       => '_wp_attachment_image_alt',
			'attached_file'  => '_wp_attached_file',
			'metadata'       => '_wp_attachment_metadata',
			'original_image' => '_wp_original_image',
			'backup_sizes'   => '_wp_attachment_backup_sizes',
		);
		if ( isset( $built_in[ $field_key ] ) ) {
			return $built_in[ $field_key ];
		}

		$settings = $this->raw_registrations();
		$value    = $settings[ $field_key ]['meta_key'] ?? null;

		return is_string( $value ) ? $value : null;
	}

	/**
	 * @param array<int, string> $defaults Default keys.
	 * @return array<string, Field_Definition>
	 */
	private function selected( string $mode, array $defaults ): array {
		$available = $this->available();
		$settings  = $this->settings();
		$value     = $settings['field_selections']['attachment']['attachment'][ $mode ] ?? null;
		$keys      = is_array( $value ) ? array_values( array_unique( array_map( 'strval', $value ) ) ) : $defaults;
		if ( ! is_array( $value ) ) {
			foreach ( $this->raw_registrations() as $key => $registration ) {
				$default = (string) ( $registration['default'] ?? '' );
				if ( $mode === $default || 'both' === $default ) {
					$keys[] = (string) $key;
				}
			}
			$keys = array_values( array_unique( $keys ) );
		}
		$result = array();

		foreach ( $available as $key => $definition ) {
			if (
				in_array( $key, $keys, true )
				&& ( 'copy' === $mode ? $definition->copy_allowed() : $definition->link_allowed() )
			) {
				$result[ $key ] = $definition;
			}
		}

		return $result;
	}

	private function post_field( string $key, string $label, bool $copy, bool $link ): Field_Definition {
		return new Field_Definition( 'attachment', $key, $label, $this->post_field_adapter( $key ), $copy, $link );
	}

	private function post_field_adapter( string $field ): object {
		$fields = array(
			'title'       => 'post_title',
			'caption'     => 'post_excerpt',
			'description' => 'post_content',
			'parent'      => 'post_parent',
			'mime_type'   => 'post_mime_type',
		);
		if ( ! isset( $fields[ $field ] ) ) {
			throw new DomainException( 'Unsupported attachment post field.' );
		}
		$column = $fields[ $field ];

		return new readonly class( $column ) {
			public function __construct( private string $column ) {}

			public function read( int $object_id ): mixed {
				$post = get_post( $object_id );
				if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
					throw new RuntimeException( 'The attachment no longer exists.' );
				}

				return $post->{$this->column};
			}

			public function write( int $object_id, mixed $value ): void {
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'          => $object_id,
							$this->column => $value,
						)
					),
					true
				);
				if ( $result instanceof WP_Error ) {
					throw new RuntimeException( 'The attachment field could not be written.' );
				}
			}
		};
	}

	private function meta_field( string $key, string $label, string $meta_key, bool $copy, bool $link ): Field_Definition {
		return new Field_Definition( 'attachment', $key, $label, new Post_Meta_Adapter( $meta_key ), $copy, $link );
	}

	/**
	 * @param array<string, mixed> $registration Registration.
	 */
	private function integration_definition( array $registration ): ?Field_Definition {
		$key      = $registration['key'] ?? null;
		$label    = $registration['label'] ?? null;
		$storage  = $registration['storage'] ?? null;
		$meta_key = $registration['meta_key'] ?? null;
		if (
			! is_string( $key )
			|| ! Meta_Key_Policy::field_key_allowed( $key )
			|| ! is_string( $label )
			|| '' === trim( $label )
			|| 'post_meta' !== $storage
			|| ! is_string( $meta_key )
			|| ! Meta_Key_Policy::allowed( $meta_key, 'attachment' )
			|| ( empty( $registration['copy'] ) && empty( $registration['link'] ) )
		) {
			return null;
		}

		try {
			return new Field_Definition(
				'attachment',
				$key,
				$label,
				new Post_Meta_Adapter( $meta_key ),
				true === ( $registration['copy'] ?? false ),
				true === ( $registration['link'] ?? false ),
				is_callable( $registration['validator'] ?? null ) ? $registration['validator'] : null,
				is_callable( $registration['mapper'] ?? null ) ? $registration['mapper'] : null
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $fields Core fields.
	 * @return array<string, mixed>
	 */
	private function apply( array $fields ): array {
		if ( null !== $this->filter ) {
			$value = ( $this->filter )( 'pwmlang_attachment_fields', $fields );
		} elseif ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters explicitly registered attachment fields.
			 *
			 * @param array<string, mixed> $fields Core attachment fields plus registrations.
			 */
			$value = apply_filters( 'pwmlang_attachment_fields', $fields );
		} else {
			$value = $fields;
		}

		return is_array( $value ) ? $value : $fields;
	}

	/**
	 * Integration registrations from the current filter pass.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function raw_registrations(): array {
		$values = $this->apply( array() );

		return array_filter( $values, 'is_array' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		return $this->settings instanceof Settings_Repository
		? $this->settings->read()
		: ( $this->settings ?? array() );
	}

	private function label( string $label ): string {
		if ( ! function_exists( '__' ) ) {
			return $label;
		}

		return match ( $label ) {
			'Title'                           => __( 'Title', 'presswow-multilanguage' ),
			'Caption'                         => __( 'Caption', 'presswow-multilanguage' ),
			'Description'                     => __( 'Description', 'presswow-multilanguage' ),
			'Alternative text'                => __( 'Alternative text', 'presswow-multilanguage' ),
			'Attached file'                   => __( 'Attached file', 'presswow-multilanguage' ),
			'MIME type'                       => __( 'MIME type', 'presswow-multilanguage' ),
			'Dimensions and generated sizes' => __( 'Dimensions and generated sizes', 'presswow-multilanguage' ),
			'Original image'                  => __( 'Original image', 'presswow-multilanguage' ),
			'Backup sizes'                    => __( 'Backup sizes', 'presswow-multilanguage' ),
			'Parent'                          => __( 'Parent', 'presswow-multilanguage' ),
			default                           => $label,
		};
	}
}
