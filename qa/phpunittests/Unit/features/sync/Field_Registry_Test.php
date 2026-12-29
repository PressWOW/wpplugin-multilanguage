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
use PressWOW\MultiLanguage\Sync\Adapters\Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use wpdb;

final class Field_Registry_Test extends TestCase {
	/**
	 * @dataProvider default_registry_cases
	 *
	 * @param array<int, string> $expected
	 * @param array<int, string> $linked
	 * @param array<int, string> $excluded
	 */
	public function test_default_registries_are_explicit_stable_and_safe( string $kind, string $type, bool $all_applicable, array $expected, string $primary_key, bool $primary_link_allowed, string $non_copy_key, array $linked, array $excluded ): void {
		$registry = $this->registry( all_applicable: $all_applicable );
		$fields   = 'post' === $kind ? $registry->post_fields( $type ) : $registry->term_fields( $type );

		self::assertSame( $expected, array_keys( $fields ) );
		self::assertTrue( $fields[ $primary_key ]->copy_allowed() );
		self::assertSame( $primary_link_allowed, $fields[ $primary_key ]->link_allowed() );
		foreach ( $fields as $key => $field ) {
			self::assertSame( $non_copy_key !== $key, $field->copy_default(), "Unexpected copy default for {$key}." );
			self::assertSame( in_array( $key, $linked, true ), $field->link_default(), "Unexpected synchronization default for {$key}." );
		}
		foreach ( $excluded as $unsafe ) {
			self::assertArrayNotHasKey( $unsafe, $fields );
		}
	}

	/** @return array<string, array{string, string, bool, array<int, string>, string, bool, string, array<int, string>, array<int, string>}> */
	public function default_registry_cases(): array {
		$post_linked = array( 'author', 'publication_date', 'comment_status', 'ping_status', 'password', 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' );
		return array(
			'post registry' => array( 'post', 'post', true, array_merge( array( 'title', 'content', 'excerpt' ), array_slice( $post_linked, 0, 2 ), array( 'status' ), array_slice( $post_linked, 2 ) ), 'title', false, 'status', $post_linked, array( 'guid', '_edit_lock', '_edit_last' ) ),
			'term registry' => array( 'term', 'category', false, array( 'name', 'slug', 'description', 'parent' ), 'name', true, '', array( 'parent' ), array() ),
		);
	}

	public function test_core_fields_match_object_type_capabilities(): void {
		$cases = array(
			array( array( 'title' ), false, true, array( 'title', 'publication_date', 'status', 'password' ), array( 'name', 'slug', 'description' ) ),
			array( array( 'page-attributes', 'thumbnail' ), true, false, array( 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' ), array( 'parent' ) ),
		);
		foreach ( $cases as $case ) {
			$database = $this->database();
			$flag     = static fn(): bool => $case[1];
			$registry = new Field_Registry(
				$database,
				new Term_Identity_Reader( $database ),
				post_type_supports: static fn( string $_post_type, string $feature ): bool => in_array( $feature, $case[0], true ),
				post_type_is_hierarchical: $flag,
				post_type_has_templates: $flag,
				post_type_has_taxonomies: $flag,
				taxonomy_is_hierarchical: $flag
			);
			$post     = $registry->post_fields( $case[1] ? 'structured' : 'minimal' );
			$term     = $registry->term_fields( $case[1] ? 'hierarchical_taxonomy' : 'flat_taxonomy' );
			if ( $case[2] ) {
				self::assertSame( $case[3], array_keys( $post ) );
				self::assertSame( $case[4], array_keys( $term ) );
			} else {
				foreach ( $case[3] as $key ) {
					self::assertArrayHasKey( $key, $post );
				}
				self::assertArrayHasKey( $case[4][0], $term );
			}
		}
	}

	public function test_integrations_can_add_only_valid_explicit_definitions(): void {
		$custom = new Field_Definition( 'post', 'rating', 'Rating', self::fake_adapter(), true, true, static fn( mixed $value ): bool => is_int( $value ) );
		$fields = $this->registry(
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
		)->post_fields( 'book' );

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
					$fields['focus_point'] = self::meta_field( 'focus_point', 'post_meta', '_focus_point', true );
				}
				if ( 'pwmlang_term_fields' === $hook ) {
					$fields['color'] = self::meta_field( 'color', 'term_meta', '_color', false );
				}
				return $fields;
			}
		);

		self::assertArrayHasKey( 'focus_point', $registry->post_fields( 'attachment' ) );
		self::assertArrayHasKey( 'color', $registry->term_fields( 'category' ) );
		self::assertSame( array( 'pwmlang_post_taxonomy_assignments', 'pwmlang_post_fields', 'pwmlang_attachment_fields', 'pwmlang_term_fields' ), $hooks );
	}

	public function test_registration_filters_reject_lifecycle_internal_and_cross_kind_fields(): void {
		$blocked  = array_combine(
			array( 'trash_status', 'trash_time', 'edit_lock', 'autosave', 'revision', 'internal' ),
			array( '_wp_trash_meta_status', '_wp_trash_meta_time', '_edit_lock', '_wp_autosave_marker', '_wp_last_revision_id', '_pwmlang_status_linked' )
		);
		$registry = $this->registry(
			filter: static function ( string $hook, array $fields ) use ( $blocked ): array {
				if ( in_array( $hook, array( 'pwmlang_post_fields', 'pwmlang_attachment_fields' ), true ) ) {
					$fields['object_bypass'] = self::def( 'post', 'object_bypass' );
					$fields['name']          = self::def( 'post', 'name' );
					foreach ( $blocked as $key => $meta_key ) {
						$fields[ $key ] = self::meta_field( $key, 'post_meta', $meta_key, true );
					}
				}
				if ( 'pwmlang_term_fields' === $hook ) {
					$fields['internal'] = self::meta_field( 'internal', 'term_meta', '_pwmlang_private', true );
					$fields['title']    = self::def( 'term', 'title' );
					$fields['status']   = self::def( 'term', 'status' );
				}
				return $fields;
			}
		);

		foreach ( array( 'post', 'attachment' ) as $post_type ) {
			$fields = $registry->post_fields( $post_type );
			foreach ( array_merge( array( 'object_bypass', 'name' ), array_keys( $blocked ) ) as $key ) {
				self::assertArrayNotHasKey( $key, $fields );
			}
		}
		$terms = $registry->term_fields( 'category' );
		foreach ( array( 'internal', 'title', 'status' ) as $key ) {
			self::assertArrayNotHasKey( $key, $terms );
		}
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
		self::assertSame( array( 1, 0 ), array( $batch_calls, $single_calls ) );
	}

	public function test_consumer_taxonomy_assignments_are_scoped_validated_and_defaulted(): void {
		$flags  = static fn( bool $copy, bool $link ): array => array_combine( array( 'copy', 'link' ), array( $copy, $link ) );
		$fields = $this->registry(
			filter: static fn( string $hook, array $values, string $post_type = '' ): array => ( 'pwmlang_post_taxonomy_assignments' === $hook && 'post' === $post_type )
				? array_combine( array( 'category', 'post_tag', 'bad taxonomy', 'neither', 'invalid-shape' ), array( $flags( true, true ), $flags( true, false ), $flags( true, true ), $flags( false, false ), true ) )
				: $values,
			all_applicable: true
		)->post_fields( 'post' );

		self::assertArrayHasKey( 'taxonomy_assignment:category', $fields );
		self::assertArrayHasKey( 'taxonomy_assignment:post_tag', $fields );
		self::assertArrayNotHasKey( 'taxonomy_assignment:bad taxonomy', $fields );
		self::assertArrayNotHasKey( 'taxonomy_assignment:neither', $fields );
		self::assertSame( array( true, true, true, false ), array( $fields['taxonomy_assignment:category']->copy_default(), $fields['taxonomy_assignment:category']->link_default(), $fields['taxonomy_assignment:post_tag']->copy_default(), $fields['taxonomy_assignment:post_tag']->link_default() ) );
	}

	private function registry( ?callable $filter = null, bool $allow_object_registrations = false, bool $all_applicable = false ): Field_Registry {
		$database = $this->database();
		$always   = $all_applicable ? static fn(): bool => true : null;

		return new Field_Registry( $database, new Term_Identity_Reader( $database ), filter: $filter, allow_object_registrations: $allow_object_registrations, post_type_supports: $always, post_type_is_hierarchical: $always, post_type_has_templates: $always, post_type_has_taxonomies: $always, taxonomy_is_hierarchical: $always );
	}

	private function database(): wpdb {
		global $wpdb;
		return $wpdb instanceof wpdb ? $wpdb : new wpdb();
	}

	/** @return array<string, mixed> */
	private static function meta_field( string $key, string $storage, string $meta_key, bool $link ): array {
		return array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link' ), array( $key, $key, $storage, $meta_key, true, $link ) );
	}

	private static function def( string $kind, string $key ): Field_Definition {
		return new Field_Definition( $kind, $key, $key, self::fake_adapter(), true, true );
	}

	private static function fake_adapter(): Field_Adapter {
		return new class() implements Field_Adapter {
			public function read( int $object_id ): mixed {
				return $object_id;
			}
			public function write( int $object_id, mixed $value ): void {}
		};
	}
}
