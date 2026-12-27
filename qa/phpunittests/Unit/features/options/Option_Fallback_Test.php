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

	public function test_registry_contains_exact_string_builtins(): void {
		$definitions = ( new Option_Registry() )->all();

		self::assertSame( array( 'blogname', 'blogdescription', 'date_format', 'time_format' ), array_keys( $definitions ) );
		foreach ( $definitions as $definition ) {
			self::assertSame( '', $definition->path() );
			self::assertSame( 'string', $definition->type() );
		}
	}

	public function test_filter_cannot_remove_the_four_builtins(): void {
		$definitions = ( new Option_Registry( static fn(): array => array() ) )->all();

		self::assertSame( array( 'blogname', 'blogdescription', 'date_format', 'time_format' ), array_keys( $definitions ) );
	}

	public function test_nested_paths_are_explicit_validated_and_preserve_values(): void {
		$definition = new Option_Definition( 'shop_settings', 'labels.checkout', 'string' );
		$value      = array(
			'labels' => array(
				'checkout' => 'Pay now',
				'other'    => 'Untouched',
			),
		);

		self::assertSame( array( true, 'Pay now' ), $definition->extract( $value ) );
		self::assertSame(
			array(
				'labels' => array(
					'checkout' => 'Jetzt zahlen',
					'other'    => 'Untouched',
				),
			),
			$definition->inject( $value, 'Jetzt zahlen' )
		);
		self::assertTrue( $definition->accepts( 'Text' ) );
		self::assertFalse( $definition->accepts( array() ) );
	}

	public function test_invalid_paths_are_rejected_at_the_definition_boundary(): void {
		$this->expectException( DomainException::class );
		new Option_Definition( 'shop_settings', 'labels..checkout', 'string' );
	}

	public function test_registry_surfaces_incompatible_duplicates_without_breaking_builtins(): void {
		$registry = new Option_Registry(
			static fn( array $entries ): array => array_merge(
				$entries,
				array(
					array(
						'option' => 'custom_title',
						'type'   => 'string',
					),
					array(
						'option' => 'custom_title',
						'type'   => 'array',
					),
				)
			)
		);

		self::assertArrayHasKey( 'custom_title', $registry->all() );
		self::assertCount( 1, $registry->errors() );
		self::assertSame( 'incompatible_registration', $registry->errors()[0]['code'] );
	}

	public function test_invalid_and_overlapping_filter_entries_surface_deterministic_errors(): void {
		$registry = new Option_Registry(
			static fn( array $entries ): array => array_merge(
				$entries,
				array(
					array(
						'option' => 'custom',
						'path'   => 'labels.title',
						'type'   => 'string',
					),
					array(
						'option' => 'custom',
						'path'   => 'labels',
						'type'   => 'array',
					),
					array(
						'option' => 'bad option',
						'type'   => 'string',
					),
				)
			)
		);

		$definitions = $registry->all();

		self::assertArrayHasKey( 'custom:labels.title', $definitions );
		self::assertCount( 2, $registry->errors() );
		self::assertSame( array( 'incompatible_registration', 'invalid_registration' ), array_column( $registry->errors(), 'code' ) );
	}

	public function test_wordpress_compatible_hyphenated_option_names_are_valid(): void {
		$definition = new Option_Definition( 'my-plugin_settings', 'labels.checkout', 'string' );

		self::assertSame( 'my-plugin_settings', $definition->option() );
	}

	public function test_internal_option_names_are_reserved(): void {
		$this->expectException( DomainException::class );
		new Option_Definition( 'pwmlang_settings', '', 'array' );
	}
}
