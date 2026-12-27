<?php
/**
 * Translation map value tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Translations\Translation_Map;

/**
 * Verifies the immutable translation-map boundary.
 */
final class Translation_Map_Test extends TestCase {

	public function test_it_exposes_a_sorted_typed_map_without_mutable_references(): void {
		$map = new Translation_Map(
			'post',
			'10000000-0000-4000-8000-000000000001',
			array(
				'fr' => 31,
				'de' => 12,
			)
		);

		self::assertSame( 'post', $map->object_kind() );
		self::assertSame( '10000000-0000-4000-8000-000000000001', $map->group_id() );
		self::assertNull( $map->taxonomy() );
		self::assertSame(
			array(
				'de' => 12,
				'fr' => 31,
			),
			$map->translations()
		);
		self::assertSame( 12, $map->get( 'de' ) );
		self::assertNull( $map->get( 'en' ) );
		self::assertFalse( $map->is_empty() );

		$translations       = $map->translations();
		$translations['de'] = 999;

		self::assertSame( 12, $map->get( 'de' ) );
	}

	public function test_it_represents_an_empty_group_without_a_synthetic_identifier(): void {
		$map = Translation_Map::empty( 'term', 'category' );

		self::assertTrue( $map->is_empty() );
		self::assertNull( $map->group_id() );
		self::assertSame( 'category', $map->taxonomy() );
		self::assertSame( array(), $map->translations() );
	}

	/**
	 * @dataProvider invalid_maps
	 *
	 * @param array<string, mixed> $arguments Constructor arguments.
	 */
	public function test_it_rejects_invalid_or_ambiguous_maps( array $arguments ): void {
		$this->expectException( DomainException::class );

		new Translation_Map(
			$arguments['kind'],
			$arguments['group'],
			$arguments['translations'],
			$arguments['taxonomy']
		);
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function invalid_maps(): array {
		return array(
			'unknown kind'          => array(
				array(
					'kind'         => 'comment',
					'group'        => null,
					'translations' => array(),
					'taxonomy'     => null,
				),
			),
			'empty with group'      => array(
				array(
					'kind'         => 'post',
					'group'        => '10000000-0000-4000-8000-000000000001',
					'translations' => array(),
					'taxonomy'     => null,
				),
			),
			'members without id'    => array(
				array(
					'kind'         => 'post',
					'group'        => null,
					'translations' => array( 'de' => 1 ),
					'taxonomy'     => null,
				),
			),
			'invalid UUID version'  => array(
				array(
					'kind'         => 'post',
					'group'        => '10000000-0000-3000-8000-000000000001',
					'translations' => array( 'de' => 1 ),
					'taxonomy'     => null,
				),
			),
			'invalid language'      => array(
				array(
					'kind'         => 'post',
					'group'        => '10000000-0000-4000-8000-000000000001',
					'translations' => array( 'DE' => 1 ),
					'taxonomy'     => null,
				),
			),
			'invalid object id'     => array(
				array(
					'kind'         => 'post',
					'group'        => '10000000-0000-4000-8000-000000000001',
					'translations' => array( 'de' => 0 ),
					'taxonomy'     => null,
				),
			),
			'post taxonomy'         => array(
				array(
					'kind'         => 'post',
					'group'        => '10000000-0000-4000-8000-000000000001',
					'translations' => array( 'de' => 1 ),
					'taxonomy'     => 'category',
				),
			),
			'term without taxonomy' => array(
				array(
					'kind'         => 'term',
					'group'        => '10000000-0000-4000-8000-000000000001',
					'translations' => array( 'de' => 1 ),
					'taxonomy'     => null,
				),
			),
		);
	}
}
