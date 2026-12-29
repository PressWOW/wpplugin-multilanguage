<?php
/**
 * Tests the direct core relationship-read stack boundary.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;

final class Authoritative_Relationship_Query_Stack_Test extends TestCase {

	/**
	 * @dataProvider stack_cases
	 * @param array<int, array<string, string>> $trace Stack frames.
	 */
	public function test_evaluates_direct_core_relationship_read_boundary( array $trace, bool $expected ): void {
		self::assertSame( $expected, ( new Authoritative_Relationship_Query_Authorization() )->has_direct_core_relationship_read( $trace ) );
	}

	/** @return array<string, array{array<int, array<string, string>>, bool}> */
	public function stack_cases(): array {
		$taxonomy = wp_normalize_path( ABSPATH . 'wp-includes/taxonomy.php' );
		$frame    = static fn( string $function_name, string $file, array $extra = array() ): array => array_merge(
			array(
				'function' => $function_name,
				'file'     => $file,
			),
			$extra
		);

		return array(
			'untrusted nested read'  => array(
				array(
					$frame( 'wp_get_object_terms', '/consumer/nested-query.php' ),
					$frame( '{closure}', '/consumer/filter.php' ),
					$frame( 'wp_get_object_terms', $taxonomy ),
					$frame( 'wp_set_object_terms', '/consumer/caller.php' ),
				),
				false,
			),
			'trusted core read'      => array(
				array(
					$frame( 'wp_get_object_terms', $taxonomy ),
					$frame( 'wp_set_object_terms', '/consumer/caller.php' ),
				),
				true,
			),
			'method named like core' => array(
				array(
					$frame( 'wp_get_object_terms', $taxonomy ),
					$frame(
						'wp_set_object_terms',
						'/consumer/caller.php',
						array(
							'class' => 'Consumer',
							'type'  => '->',
						)
					),
				),
				false,
			),
		);
	}
}
