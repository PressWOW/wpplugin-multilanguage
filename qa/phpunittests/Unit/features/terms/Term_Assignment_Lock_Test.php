<?php
/**
 * Taxonomy-assignment lock scope tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use wpdb;

final class Term_Assignment_Lock_Test extends TestCase {

	public function test_closed_scope_subset_is_a_borrowed_lease_owned_only_by_outer_lock(): void {
		$database = new class() extends wpdb {
			/** @var array<int, string> */
			public array $recorded_queries = array();

			public function __construct() {}

			public function prepare( $query, ...$args ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP unit test double.
				return (string) $query . '|' . json_encode( $args );
			}

			public function get_var( $query = null, $x = 0, $y = 0 ) {
				unset( $x, $y );
				$this->recorded_queries[] = (string) $query;
				return '1';
			}
		};
		$outer    = new Term_Assignment_Lock( $database );
		$inner    = new Term_Assignment_Lock( $database );
		$union    = array( 'post:17:category', 'term:41', 'term:52' );

		self::assertSame( $union, $outer->acquire( array_reverse( $union ) ) );
		self::assertCount( 3, $database->recorded_queries );
		$token = $outer->begin_closed_scope( $union );
		self::assertTrue( $inner->borrows_closed_scope() );

		$borrowed = $inner->acquire( array( 'term:52', 'post:17:category' ) );
		self::assertSame( array( 'post:17:category', 'term:52' ), $borrowed );
		self::assertCount( 3, $database->recorded_queries, 'Subset re-entry must not issue recursive GET_LOCK SQL.' );
		$inner->release( $borrowed );
		$inner->release_all();
		self::assertCount( 3, $database->recorded_queries, 'An inner release must not decrement the outer owner.' );

		$outer->end_closed_scope( $token );
		self::assertFalse( $inner->borrows_closed_scope() );
		$outer->release( $union );
		self::assertCount( 6, $database->recorded_queries );
	}
}
