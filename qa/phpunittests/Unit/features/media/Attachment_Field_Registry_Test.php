<?php
/**
 * Attachment field registry and synchronization plan unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Attachment_Field_Registry_Test extends TestCase {

	public function test_defaults_and_user_selections_respect_mandatory_physical_links(): void {
		$selection = static fn( array $copy, array $link ): array => array(
			'field_selections' => array(
				'attachment' => array(
					'attachment' => array(
						'copy' => $copy,
						'link' => $link,
					),
				),
			),
		);
		$link_base = array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' );

		pwmlang_unit_with_settings(
			array(),
			function () use ( $link_base ): void {
				$plan = new Sync_Plan( $this->registry( static fn( string $hook, array $fields ): array => $fields ), pwmlang_unit_settings_repository() );
				self::assertSame( array( 'title', 'caption', 'description', 'alt_text', ...$link_base, 'parent' ), array_keys( $plan->attachment_selection( 'copy' ) ) );
				self::assertSame( array( ...$link_base, 'parent' ), array_keys( $plan->attachment_selection( 'link' ) ) );
			}
		);
		pwmlang_unit_with_settings(
			$selection( array( 'title', 'attached_file' ), array( 'title' ) ),
			function () use ( $link_base ): void {
				$plan = new Sync_Plan( $this->registry(), pwmlang_unit_settings_repository() );
				self::assertSame( array( 'title', 'attached_file' ), array_keys( $plan->attachment_selection( 'copy' ) ) );
				self::assertSame( array( ...$link_base, 'title' ), array_keys( $plan->attachment_selection( 'link' ) ) );
			}
		);
		pwmlang_unit_with_settings(
			$selection( array(), array() ),
			function (): void {
				$registry = $this->registry();
				$plan     = new Sync_Plan( $registry, pwmlang_unit_settings_repository() );
				self::assertSame( array(), $plan->attachment_selection( 'copy' ) );
				self::assertSame( $registry->attachment_locked_keys(), array_keys( $plan->attachment_selection( 'link' ) ) );
			}
		);
	}

	public function test_integrations_accept_safe_fields_with_callbacks_and_reject_reserved_ones(): void {
		$field = static fn( string $key, string $storage, array $extra ): array => array_merge(
			array(
				'key'     => $key,
				'label'   => ucfirst( $key ),
				'storage' => $storage,
				'copy'    => true,
				'link'    => true,
				'default' => 'both',
			),
			$extra
		);
		pwmlang_unit_with_settings(
			array(),
			function () use ( $field ): void {
				$registry = $this->registry(
					static function ( string $hook, array $fields ) use ( $field ): array {
						if ( 'pwmlang_attachment_fields' !== $hook ) {
							return $fields;
						}
						$fields['focus']  = $field( 'focus', 'post_meta', array( 'meta_key' => '_focus' ) );
						$fields['owner']  = $field(
							'owner',
							'post_meta',
							array(
								'meta_key'  => '_external_owner',
								'validator' => static fn( mixed $value ): bool => is_int( $value ) && 0 < $value,
								'mapper'    => static fn( mixed $value, int $source, int $target, string $language ): string => "{$value}:{$source}:{$target}:{$language}",
							)
						);
						$fields['guid']   = $field(
							'guid',
							'post_field',
							array(
								'field'   => 'guid',
								'default' => 'link',
							)
						);
						$fields['unsafe'] = $field(
							'unsafe',
							'post_meta',
							array(
								'meta_key' => '_pwmlang_internal',
								'link'     => false,
							)
						);
						return $fields;
					}
				);
				$plan     = new Sync_Plan( $registry, pwmlang_unit_settings_repository() );
				$fields   = $registry->attachment_fields();

				self::assertArrayHasKey( 'focus', $fields );
				self::assertArrayHasKey( 'focus', $plan->attachment_selection( 'copy' ) );
				self::assertArrayHasKey( 'focus', $plan->attachment_selection( 'link' ) );
				self::assertArrayNotHasKey( 'guid', $fields );
				self::assertArrayNotHasKey( 'unsafe', $fields );
				self::assertTrue( $fields['owner']->validate_external( 42 ) );
				self::assertFalse( $fields['owner']->validate_external( '42' ) );
				self::assertSame( '42:1:2:fr', $fields['owner']->map_for_target( 42, 1, 2, 'fr' ) );
				self::assertArrayHasKey( 'owner', $plan->attachment_selection( 'copy' ) );
				self::assertArrayHasKey( 'owner', $plan->attachment_selection( 'link' ) );
			}
		);
	}

	private function registry( ?callable $filter = null ): Field_Registry {
		global $wpdb;
		$database = $wpdb instanceof wpdb ? $wpdb : new wpdb();
		return new Field_Registry( $database, new Term_Identity_Reader( $database ), filter: $filter );
	}
}
