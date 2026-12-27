<?php
/**
 * Synchronization field definition tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Sync\Field_Definition;
use PHPUnit\Framework\TestCase;

/**
 * Verifies canonical stored-value comparison at the field boundary.
 */
final class Field_Definition_Test extends TestCase {

	public function test_stored_value_comparison_preserves_wordpress_numeric_and_nested_shapes(): void {
		$adapter = new class() {
			public mixed $value = null;

			public function read( int $object_id ): mixed {
				unset( $object_id );

				return $this->value;
			}

			public function write( int $object_id, mixed $value ): void {
				unset( $object_id );
				$this->value = $value;
			}
		};
		$field   = new Field_Definition( 'post', 'example', 'Example', $adapter, true, true );

		$adapter->value = array(
			'id'     => 12,
			'nested' => array( '0' ),
		);

		self::assertTrue(
			$field->stored_value_matches(
				1,
				array(
					'id'     => '12',
					'nested' => array( 0 ),
				)
			)
		);
		self::assertFalse(
			$field->stored_value_matches(
				1,
				array(
					'nested' => array( 0 ),
					'id'     => '12',
				)
			)
		);
	}

	public function test_optional_presence_reader_distinguishes_absent_from_canonical_empty_values(): void {
		$adapter = new class() {
			public bool $exists = false;

			public mixed $value = '';

			public function read( int $object_id ): mixed {
				unset( $object_id );

				return $this->value;
			}

			public function write( int $object_id, mixed $value ): void {
				unset( $object_id );
				$this->value = $value;
			}

			public function stored_value_exists( int $object_id ): bool {
				unset( $object_id );

				return $this->exists;
			}
		};
		$field   = new Field_Definition( 'post', 'presence', 'Presence', $adapter, true, true );

		self::assertFalse( $field->stored_value_matches( 1, '' ), 'An absent row must not match a requested stored empty string.' );
		self::assertTrue( $field->source_value_matches( 1, '' ), 'Operation currentness compares the canonical source value represented in operation identity.' );
		$adapter->exists = true;
		self::assertTrue( $field->stored_value_matches( 1, '' ) );
		$adapter->value = '12';
		self::assertTrue( $field->stored_value_matches( 1, 12 ), 'Presence-aware fields retain canonical numeric comparison.' );
	}
}
