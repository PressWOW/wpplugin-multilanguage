<?php
/**
 * Language-aware option contracts.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Options;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Options\Option_Definition;
use PressWOW\MultiLanguage\Options\Option_Registry;

final class Option_Fallback_Test extends TestCase {

	public function test_builtins_are_string_options_and_cannot_be_removed_by_filter(): void {
		$expected = array( 'blogname', 'blogdescription', 'date_format', 'time_format' );
		$builtins = ( new Option_Registry() )->all();
		self::assertSame( $expected, array_keys( $builtins ) );
		foreach ( $builtins as $definition ) {
			self::assertSame( array( '', 'string' ), array( $definition->path(), $definition->type() ) );
		}
		self::assertSame( $expected, array_keys( ( new Option_Registry( static fn(): array => array() ) )->all() ) );
	}

	public function test_nested_paths_and_hyphenated_names_extract_inject_and_validate(): void {
		$definition = new Option_Definition( 'my-plugin_settings', 'labels.checkout', 'string' );
		$make       = static fn( string $label ): array => array(
			'labels' => array(
				'checkout' => $label,
				'other'    => 'Untouched',
			),
		);
		self::assertSame( 'my-plugin_settings', $definition->option() );
		self::assertSame( array( true, 'Pay now' ), $definition->extract( $make( 'Pay now' ) ) );
		self::assertSame( $make( 'Jetzt zahlen' ), $definition->inject( $make( 'Pay now' ), 'Jetzt zahlen' ) );
		self::assertTrue( $definition->accepts( 'Text' ) );
		self::assertFalse( $definition->accepts( array() ) );
	}

	/** @dataProvider invalid_definitions */
	public function test_invalid_paths_and_reserved_names_are_rejected( string $option, string $path, string $type ): void {
		$this->expectException( DomainException::class );
		new Option_Definition( $option, $path, $type );
	}

	/** @return array<string, array{string, string, string}> */
	public function invalid_definitions(): array {
		return array(
			'empty segment' => array( 'shop_settings', 'labels..checkout', 'string' ),
			'reserved name' => array( 'pwmlang_settings', '', 'array' ),
		);
	}

	public function test_registry_surfaces_incompatible_overlapping_and_invalid_filter_entries(): void {
		$entry = static fn( string $option, string $type, string $path = '' ): array => array(
			'option' => $option,
			'path'   => $path,
			'type'   => $type,
		);
		$build = static fn( array $extra ): Option_Registry => new Option_Registry( static fn( array $base ): array => array_merge( $base, $extra ) );

		$duplicate = $build( array( $entry( 'custom_title', 'string' ), $entry( 'custom_title', 'array' ) ) );
		self::assertArrayHasKey( 'custom_title', $duplicate->all() );
		self::assertSame( array( 'incompatible_registration' ), array_column( $duplicate->errors(), 'code' ) );

		$mixed = $build( array( $entry( 'custom', 'string', 'labels.title' ), $entry( 'custom', 'array', 'labels' ), $entry( 'bad option', 'string' ) ) );
		self::assertArrayHasKey( 'custom:labels.title', $mixed->all() );
		self::assertSame( array( 'incompatible_registration', 'invalid_registration' ), array_column( $mixed->errors(), 'code' ) );
	}
}
