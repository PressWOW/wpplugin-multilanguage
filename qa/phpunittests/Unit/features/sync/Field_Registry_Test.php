<?php
/**
 * Field registry contracts.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Adapters\Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use wpdb;

if ( ! class_exists( 'wpdb' ) ) {
	class_alias( Unit_Fake_Wpdb::class, 'wpdb' );
}

final class Field_Registry_Test extends TestCase {

	public function test_post_registry_is_explicit_stable_and_excludes_unsafe_fields(): void {
		$registry = $this->registry( all_applicable: true );
		$fields   = $registry->post_fields( 'post' );

		self::assertSame(
			array(
				'title',
				'content',
				'excerpt',
				'author',
				'publication_date',
				'status',
				'comment_status',
				'ping_status',
				'password',
				'menu_order',
				'parent',
				'template',
				'featured_image',
				'taxonomy_assignments',
			),
			array_keys( $fields )
		);
		self::assertTrue( $fields['title']->copy_allowed() );
		self::assertFalse( $fields['title']->link_allowed() );
		foreach ( $fields as $key => $field ) {
			self::assertSame( 'status' !== $key, $field->copy_default(), "Unexpected copy default for {$key}." );
			self::assertSame(
				in_array(
					$key,
					array( 'author', 'publication_date', 'comment_status', 'ping_status', 'password', 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' ),
					true
				),
				$field->link_default(),
				"Unexpected synchronization default for {$key}."
			);
		}
		self::assertArrayNotHasKey( 'guid', $fields );
		self::assertArrayNotHasKey( '_edit_lock', $fields );
		self::assertArrayNotHasKey( '_edit_last', $fields );
	}

	public function test_term_registry_has_safe_text_defaults_and_no_discovered_meta(): void {
		$registry = $this->registry();
		$fields   = $registry->term_fields( 'category' );

		self::assertSame( array( 'name', 'slug', 'description', 'parent' ), array_keys( $fields ) );
		self::assertTrue( $fields['name']->copy_allowed() );
		self::assertTrue( $fields['name']->link_allowed() );
		foreach ( $fields as $key => $field ) {
			self::assertTrue( $field->copy_default(), "Expected {$key} to copy by default." );
			self::assertSame( 'parent' === $key, $field->link_default(), "Unexpected synchronization default for {$key}." );
		}
	}

	public function test_core_fields_are_exposed_only_when_the_object_type_can_use_them(): void {
		$supported = array(
			'title'           => true,
			'editor'          => false,
			'excerpt'         => false,
			'author'          => false,
			'comments'        => false,
			'trackbacks'      => false,
			'page-attributes' => false,
			'thumbnail'       => false,
		);
		$database  = $this->database();
		$registry  = new Field_Registry(
			$database,
			new Term_Identity_Reader( $database ),
			post_type_supports: static fn( string $_post_type, string $feature ): bool => $supported[ $feature ] ?? false,
			post_type_is_hierarchical: static fn(): bool => false,
			post_type_has_templates: static fn(): bool => false,
			post_type_has_taxonomies: static fn(): bool => false,
			taxonomy_is_hierarchical: static fn(): bool => false
		);

		self::assertSame(
			array( 'title', 'publication_date', 'status', 'password' ),
			array_keys( $registry->post_fields( 'minimal' ) )
		);
		self::assertSame(
			array( 'name', 'slug', 'description' ),
			array_keys( $registry->term_fields( 'flat_taxonomy' ) )
		);
	}

	public function test_hierarchy_templates_thumbnails_and_taxonomies_enable_their_exact_fields(): void {
		$database = $this->database();
		$registry = new Field_Registry(
			$database,
			new Term_Identity_Reader( $database ),
			post_type_supports: static fn( string $_post_type, string $feature ): bool => in_array(
				$feature,
				array( 'page-attributes', 'thumbnail' ),
				true
			),
			post_type_is_hierarchical: static fn(): bool => true,
			post_type_has_templates: static fn(): bool => true,
			post_type_has_taxonomies: static fn(): bool => true,
			taxonomy_is_hierarchical: static fn(): bool => true
		);
		$post     = $registry->post_fields( 'structured' );
		$term     = $registry->term_fields( 'hierarchical_taxonomy' );

		foreach ( array( 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' ) as $key ) {
			self::assertArrayHasKey( $key, $post );
		}
		self::assertArrayHasKey( 'parent', $term );
	}

	public function test_integrations_can_add_only_valid_explicit_definitions(): void {
		$custom   = new Field_Definition(
			'post',
			'rating',
			'Rating',
			new Fake_Field_Adapter(),
			true,
			true,
			static fn( mixed $value ): bool => is_int( $value )
		);
		$registry = $this->registry(
			filter: static function ( string $hook, array $fields ) use ( $custom ): array {
				if ( 'pwmlang_post_fields' === $hook ) {
					$fields['rating'] = $custom;
					$fields['unsafe'] = array( 'key' => 'guid' );
					$fields['title']  = $custom;
				}

				return $fields;
			},
			allow_object_registrations: true,
			all_applicable: true
		);

		$fields = $registry->post_fields( 'book' );
		self::assertSame( $custom, $fields['rating'] );
		self::assertSame( 'title', $fields['title']->key(), 'Core definitions cannot be replaced by integrations.' );
		self::assertArrayNotHasKey( 'unsafe', $fields );
		self::assertTrue( $custom->validate_external( 5 ) );
		self::assertFalse( $custom->validate_external( '5' ) );
	}

	public function test_attachment_and_term_registration_filters_accept_explicit_meta_only(): void {
		$hooks    = array();
		$registry = $this->registry(
			filter: static function ( string $hook, array $fields ) use ( &$hooks ): array {
				$hooks[] = $hook;
				if ( 'pwmlang_attachment_fields' === $hook ) {
					$fields['focus_point'] = array(
						'key'      => 'focus_point',
						'label'    => 'Focus point',
						'storage'  => 'post_meta',
						'meta_key' => '_focus_point',
						'copy'     => true,
						'link'     => true,
					);
				}
				if ( 'pwmlang_term_fields' === $hook ) {
					$fields['color'] = array(
						'key'      => 'color',
						'label'    => 'Color',
						'storage'  => 'term_meta',
						'meta_key' => '_color',
						'copy'     => true,
						'link'     => false,
					);
				}

				return $fields;
			}
		);

		self::assertArrayHasKey( 'focus_point', $registry->post_fields( 'attachment' ) );
		self::assertArrayHasKey( 'color', $registry->term_fields( 'category' ) );
		self::assertSame(
			array( 'pwmlang_post_taxonomy_assignments', 'pwmlang_post_fields', 'pwmlang_attachment_fields', 'pwmlang_term_fields' ),
			$hooks
		);
	}

	public function test_registration_filters_cannot_expose_lifecycle_or_internal_metadata(): void {
		$registry = $this->registry(
			filter: static function ( string $hook, array $fields ): array {
				if ( in_array( $hook, array( 'pwmlang_post_fields', 'pwmlang_attachment_fields' ), true ) ) {
					$fields['object_bypass'] = new Field_Definition(
						'post',
						'object_bypass',
						'Object bypass',
						new Fake_Field_Adapter(),
						true,
						true
					);
					foreach (
						array(
							'trash_status' => '_wp_trash_meta_status',
							'trash_time'   => '_wp_trash_meta_time',
							'edit_lock'    => '_edit_lock',
							'autosave'     => '_wp_autosave_marker',
							'revision'     => '_wp_last_revision_id',
							'internal'     => '_pwmlang_status_linked',
						) as $key => $meta_key
					) {
						$fields[ $key ] = array(
							'key'      => $key,
							'label'    => $key,
							'storage'  => 'post_meta',
							'meta_key' => $meta_key,
							'copy'     => true,
							'link'     => true,
						);
					}
				}
				if ( 'pwmlang_term_fields' === $hook ) {
					$fields['internal'] = array(
						'key'      => 'internal',
						'label'    => 'Internal',
						'storage'  => 'term_meta',
						'meta_key' => '_pwmlang_private',
						'copy'     => true,
						'link'     => true,
					);
				}

				return $fields;
			}
		);

		foreach ( array( 'post', 'attachment' ) as $post_type ) {
			$fields = $registry->post_fields( $post_type );
			foreach ( array( 'object_bypass', 'trash_status', 'trash_time', 'edit_lock', 'autosave', 'revision', 'internal' ) as $key ) {
				self::assertArrayNotHasKey( $key, $fields );
			}
		}
		self::assertArrayNotHasKey( 'internal', $registry->term_fields( 'category' ) );
	}

	public function test_filters_cannot_smuggle_cross_kind_core_keys_as_object_definitions(): void {
		$registry = $this->registry(
			filter: static function ( string $hook, array $fields ): array {
				if ( 'pwmlang_post_fields' === $hook ) {
					$fields['name'] = new Field_Definition(
						'post',
						'name',
						'Term-like name',
						new Fake_Field_Adapter(),
						true,
						true
					);
				}
				if ( 'pwmlang_term_fields' === $hook ) {
					$fields['title']  = new Field_Definition(
						'term',
						'title',
						'Post-like title',
						new Fake_Field_Adapter(),
						true,
						true
					);
					$fields['status'] = new Field_Definition(
						'term',
						'status',
						'Lifecycle status',
						new Fake_Field_Adapter(),
						true,
						true
					);
				}

				return $fields;
			}
		);

		self::assertArrayNotHasKey( 'name', $registry->post_fields( 'post' ) );
		$terms = $registry->term_fields( 'category' );
		self::assertArrayNotHasKey( 'title', $terms );
		self::assertArrayNotHasKey( 'status', $terms );
	}

	public function test_taxonomy_assignment_batch_mapping_is_constant_per_target(): void {
		$single_calls = 0;
		$batch_calls  = 0;
		$adapter      = new Taxonomy_Assignment_Adapter(
			static function () use ( &$single_calls ): ?int {
				++$single_calls;
				return null;
			},
			static function ( array $assignments, string $language ) use ( &$batch_calls ): array {
				++$batch_calls;
				self::assertSame( 'en', $language );
				return $assignments;
			}
		);
		$assignments  = array( 'category' => range( 1, 200 ) );

		self::assertSame( $assignments, $adapter->map( $assignments, 'en' ) );
		self::assertSame( 1, $batch_calls );
		self::assertSame( 0, $single_calls );
	}

	public function test_consumer_taxonomy_assignments_are_scoped_validated_and_defaulted(): void {
		$registry = $this->registry(
			filter: static function ( string $hook, array $values, string $post_type = '' ): array {
				if ( 'pwmlang_post_taxonomy_assignments' !== $hook || 'post' !== $post_type ) {
					return $values;
				}

				return array(
					'category'      => array( 'copy' => true, 'link' => true ),
					'post_tag'      => array( 'copy' => true, 'link' => false ),
					'bad taxonomy'  => array( 'copy' => true, 'link' => true ),
					'neither'       => array( 'copy' => false, 'link' => false ),
					'invalid-shape' => true,
				);
			},
			all_applicable: true
		);

		$fields = $registry->post_fields( 'post' );

		self::assertArrayHasKey( 'taxonomy_assignment:category', $fields );
		self::assertArrayHasKey( 'taxonomy_assignment:post_tag', $fields );
		self::assertArrayNotHasKey( 'taxonomy_assignment:bad taxonomy', $fields );
		self::assertArrayNotHasKey( 'taxonomy_assignment:neither', $fields );
		self::assertTrue( $fields['taxonomy_assignment:category']->copy_default() );
		self::assertTrue( $fields['taxonomy_assignment:category']->link_default() );
		self::assertTrue( $fields['taxonomy_assignment:post_tag']->copy_default() );
		self::assertFalse( $fields['taxonomy_assignment:post_tag']->link_default() );
	}

	private function registry(
		?callable $filter = null,
		bool $allow_object_registrations = false,
		bool $all_applicable = false
	): Field_Registry {
		$database = $this->database();
		$always   = $all_applicable ? static fn(): bool => true : null;

		return new Field_Registry(
			$database,
			new Term_Identity_Reader( $database ),
			filter: $filter,
			allow_object_registrations: $allow_object_registrations,
			post_type_supports: $always,
			post_type_is_hierarchical: $always,
			post_type_has_templates: $always,
			post_type_has_taxonomies: $always,
			taxonomy_is_hierarchical: $always
		);
	}

	private function database(): wpdb {
		global $wpdb;

		return $wpdb instanceof wpdb ? $wpdb : new wpdb();
	}
}

final class Unit_Fake_Wpdb {}

final class Fake_Field_Adapter {

	public function read( int $object_id ): mixed {
		return $object_id;
	}

	public function write( int $object_id, mixed $value ): void {}
}
