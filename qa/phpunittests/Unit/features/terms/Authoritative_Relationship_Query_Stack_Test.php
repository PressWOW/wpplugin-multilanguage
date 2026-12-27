<?php
/**
 * Tests the direct core relationship-read stack boundary.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;

final class Authoritative_Relationship_Query_Stack_Test extends TestCase {

	public function test_untrusted_nearest_relationship_read_cannot_borrow_a_trusted_outer_frame(): void {
		$taxonomy_file = '/wordpress/wp-includes/taxonomy.php';
		$trace         = array(
			array(
				'function' => 'wp_get_object_terms',
				'file'     => '/consumer/nested-query.php',
			),
			array(
				'function' => '{closure}',
				'file'     => '/consumer/filter.php',
			),
			array(
				'function' => 'wp_get_object_terms',
				'file'     => $taxonomy_file,
			),
			array(
				'function' => 'wp_set_object_terms',
				'file'     => '/consumer/caller.php',
			),
		);

		self::assertFalse( $this->classify( $trace, $taxonomy_file ) );
	}

	public function test_nearest_canonical_global_relationship_read_is_trusted(): void {
		$taxonomy_file = '/wordpress/wp-includes/taxonomy.php';
		$trace         = array(
			array(
				'function' => 'wp_get_object_terms',
				'file'     => $taxonomy_file,
			),
			array(
				'function' => 'wp_set_object_terms',
				'file'     => '/consumer/caller.php',
			),
		);

		self::assertTrue( $this->classify( $trace, $taxonomy_file ) );
	}

	public function test_method_named_like_core_assignment_is_not_a_global_core_frame(): void {
		$taxonomy_file = '/wordpress/wp-includes/taxonomy.php';
		$trace         = array(
			array(
				'function' => 'wp_get_object_terms',
				'file'     => $taxonomy_file,
			),
			array(
				'function' => 'wp_set_object_terms',
				'class'    => 'Consumer',
				'type'     => '->',
				'file'     => '/consumer/caller.php',
			),
		);

		self::assertFalse( $this->classify( $trace, $taxonomy_file ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $trace Backtrace frames.
	 */
	private function classify( array $trace, string $taxonomy_file ): bool {
		$coordinator = ( new \ReflectionClass( Term_Assignment_Coordinator::class ) )->newInstanceWithoutConstructor();
		$method      = new \ReflectionMethod( $coordinator, 'has_direct_core_relationship_read' );

		return true === $method->invoke( $coordinator, $trace, $taxonomy_file );
	}
}
