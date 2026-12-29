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

final class Translation_Map_Test extends TestCase {

	private const UUID = '10000000-0000-4000-8000-000000000001';

	public function test_it_exposes_a_sorted_typed_map_without_mutable_references_and_empty_groups(): void {
		$map = new Translation_Map(
			'post',
			self::UUID,
			array(
				'fr' => 31,
				'de' => 12,
			)
		);

		self::assertSame( 'post', $map->object_kind() );
		self::assertSame( self::UUID, $map->group_id() );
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

		$empty = Translation_Map::empty( 'term', 'category' );
		self::assertTrue( $empty->is_empty() );
		self::assertNull( $empty->group_id() );
		self::assertSame( 'category', $empty->taxonomy() );
		self::assertSame( array(), $empty->translations() );
	}

	/**
	 * @dataProvider invalid_maps
	 * @param array<string, int> $translations Translation map.
	 */
	public function test_it_rejects_invalid_or_ambiguous_maps( string $kind, ?string $group, array $translations, ?string $taxonomy ): void {
		$this->expectException( DomainException::class );
		new Translation_Map( $kind, $group, $translations, $taxonomy );
	}

	/** @return array<string, array{string, ?string, array<string, int>, ?string}> */
	public function invalid_maps(): array {
		return array(
			'unknown kind'          => array( 'comment', null, array(), null ),
			'empty with group'      => array( 'post', self::UUID, array(), null ),
			'members without id'    => array( 'post', null, array( 'de' => 1 ), null ),
			'invalid UUID version'  => array( 'post', '10000000-0000-3000-8000-000000000001', array( 'de' => 1 ), null ),
			'invalid language'      => array( 'post', self::UUID, array( 'DE' => 1 ), null ),
			'invalid object id'     => array( 'post', self::UUID, array( 'de' => 0 ), null ),
			'post taxonomy'         => array( 'post', self::UUID, array( 'de' => 1 ), 'category' ),
			'term without taxonomy' => array( 'term', self::UUID, array( 'de' => 1 ), null ),
		);
	}
}
