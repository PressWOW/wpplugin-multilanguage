<?php
/**
 * Attachment field registry unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;

/**
 * Locks the safe public attachment field contract.
 */
final class Attachment_Field_Registry_Test extends TestCase {

	public function test_defaults_copy_every_field_and_link_structural_state(): void {
		$registry = new Attachment_Field_Registry(
			static fn( string $hook, array $fields ): array => $fields
		);

		self::assertSame(
			array( 'title', 'caption', 'description', 'alt_text', 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' ),
			array_keys( $registry->copy_fields() )
		);
		self::assertSame(
			array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'parent' ),
			array_keys( $registry->linked_fields() )
		);
	}

	public function test_integrations_can_register_explicit_safe_metadata(): void {
		$registry = new Attachment_Field_Registry(
			static function ( string $hook, array $fields ): array {
				if ( 'pwmlang_attachment_fields' === $hook ) {
					$fields['focus'] = array(
						'key'      => 'focus',
						'label'    => 'Focus',
						'storage'  => 'post_meta',
						'meta_key' => '_focus',
						'copy'     => true,
						'link'     => true,
						'default'  => 'both',
					);
				}

				return $fields;
			}
		);

		self::assertArrayHasKey( 'focus', $registry->available() );
		self::assertArrayHasKey( 'focus', $registry->copy_fields() );
		self::assertArrayHasKey( 'focus', $registry->linked_fields() );
	}

	public function test_reserved_or_malformed_integrations_are_rejected(): void {
		$registry = new Attachment_Field_Registry(
			static function ( string $hook, array $fields ): array {
				unset( $hook );
				$fields['guid']   = array(
					'key'     => 'guid',
					'label'   => 'GUID',
					'storage' => 'post_field',
					'field'   => 'guid',
					'copy'    => true,
					'link'    => true,
					'default' => 'link',
				);
				$fields['unsafe'] = array(
					'key'      => 'unsafe',
					'label'    => 'Unsafe',
					'storage'  => 'post_meta',
					'meta_key' => '_pwmlang_internal',
					'copy'     => true,
				);

				return $fields;
			}
		);

		self::assertArrayNotHasKey( 'guid', $registry->available() );
		self::assertArrayNotHasKey( 'unsafe', $registry->available() );
	}

	public function test_user_selections_can_make_descriptions_linked_and_file_fields_copy_only(): void {
		$settings = array(
			'field_selections' => array(
				'attachment' => array(
					'attachment' => array(
						'copy' => array( 'title', 'attached_file' ),
						'link' => array( 'title' ),
					),
				),
			),
		);
		$registry = new Attachment_Field_Registry( null, $settings );

		self::assertSame( array( 'title', 'attached_file' ), array_keys( $registry->copy_fields() ) );
		self::assertSame(
			array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes', 'title' ),
			array_keys( $registry->linked_fields() )
		);
	}

	public function test_integrations_keep_validator_and_target_mapper_callbacks(): void {
		$registry = new Attachment_Field_Registry(
			static function ( string $hook, array $fields ): array {
				unset( $hook );
				$fields['owner'] = array(
					'key'       => 'owner',
					'label'     => 'Owner',
					'storage'   => 'post_meta',
					'meta_key'  => '_external_owner',
					'copy'      => true,
					'link'      => true,
					'default'   => 'both',
					'validator' => static fn( mixed $value ): bool => is_int( $value ) && 0 < $value,
					'mapper'    => static fn( mixed $value, int $source, int $target, string $language ): string => implode(
						':',
						array( (string) $value, (string) $source, (string) $target, $language )
					),
				);

				return $fields;
			}
		);
		$field    = $registry->available()['owner'];

		self::assertTrue( $field->validate_external( 42 ) );
		self::assertFalse( $field->validate_external( '42' ) );
		self::assertSame( '42:1:2:fr', $field->map_for_target( 42, 1, 2, 'fr' ) );
		self::assertArrayHasKey( 'owner', $registry->copy_fields() );
		self::assertArrayHasKey( 'owner', $registry->linked_fields() );
	}

	public function test_empty_user_selections_still_force_only_mandatory_physical_links(): void {
		$settings = array(
			'field_selections' => array(
				'attachment' => array(
					'attachment' => array(
						'copy' => array(),
						'link' => array(),
					),
				),
			),
		);
		$registry = new Attachment_Field_Registry( null, $settings );

		self::assertSame( array(), $registry->copy_fields() );
		self::assertSame(
			array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' ),
			array_keys( $registry->linked_fields() )
		);
	}
}
