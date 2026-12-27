<?php
/**
 * Database schema definition contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Schema;

/**
 * Verifies the immutable, WordPress-independent schema contract.
 */
final class Schema_Definition_Test extends TestCase {

	/**
	 * Core extensions use nullable two-character ASCII/binary language columns.
	 */
	public function test_core_table_definitions_are_exact(): void {
		$definitions = Schema::core_table_definitions();

		self::assertSame(
			array(
				'posts'    => array(
					'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
					'indexes' => array(
						'pwmlang_language' => array( 'language' ),
						'pwmlang_type_language_status_date' => array( 'post_type', 'language', 'post_status', 'post_date', 'ID' ),
					),
				),
				'terms'    => array(
					'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
					'indexes' => array(
						'pwmlang_language_slug' => array( 'language', 'slug' ),
					),
				),
				'comments' => array(
					'column'  => 'language CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
					'indexes' => array(
						'pwmlang_language_approved_date' => array( 'language', 'comment_approved', 'comment_date_gmt', 'comment_ID' ),
					),
				),
			),
			$definitions
		);
	}

	/**
	 * Translation membership tables expose all final indexes and no foreign keys.
	 */
	public function test_membership_table_definitions_are_exact(): void {
		$definitions = Schema::translation_table_definitions();

		self::assertSame(
			array(
				'post_translations'          => array(
					'columns' => array(
						'id'         => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
						'group_id'   => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						'post_id'    => 'BIGINT UNSIGNED NOT NULL',
						'language'   => 'CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						'created_at' => 'DATETIME NOT NULL',
					),
					'primary' => array( 'id' ),
					'unique'  => array(
						'post_id'        => array( 'post_id' ),
						'group_language' => array( 'group_id', 'language' ),
					),
					'indexes' => array(
						'group_id'      => array( 'group_id' ),
						'language_post' => array( 'language', 'post_id' ),
					),
				),
				'term_translations'          => array(
					'columns' => array(
						'id'               => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
						'group_id'         => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						'term_taxonomy_id' => 'BIGINT UNSIGNED NOT NULL',
						'term_id'          => 'BIGINT UNSIGNED NOT NULL',
						'taxonomy'         => 'VARCHAR(32) NOT NULL',
						'language'         => 'CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						'created_at'       => 'DATETIME NOT NULL',
					),
					'primary' => array( 'id' ),
					'unique'  => array(
						'term_taxonomy_id' => array( 'term_taxonomy_id' ),
						'group_language'   => array( 'group_id', 'language' ),
					),
					'indexes' => array(
						'group_id'          => array( 'group_id' ),
						'taxonomy_language' => array( 'taxonomy', 'language' ),
						'term_id'           => array( 'term_id' ),
					),
				),
			),
			$definitions
		);

		self::assertStringNotContainsString( 'FOREIGN KEY', strtoupper( serialize( $definitions ) ) );
	}

	public function test_plugin_table_definitions_are_separate_from_translation_memberships(): void {
		self::assertSame(
			array(
				'attachment_file_references' => array(
					'columns' => array(
						'attachment_id' => 'BIGINT UNSIGNED NOT NULL',
						'path_hash'     => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
						'path'          => 'TEXT NOT NULL',
					),
					'primary' => array( 'attachment_id', 'path_hash' ),
					'unique'  => array(),
					'indexes' => array(
						'path_hash' => array( 'path_hash' ),
					),
				),
			),
			Schema::plugin_table_definitions()
		);
	}

	/**
	 * Named locks are deterministic and remain below MySQL's identifier limit.
	 */
	public function test_group_lock_names_are_bounded_and_group_specific(): void {
		$first  = Group_Lock::name( '10000000-0000-4000-8000-000000000001' );
		$repeat = Group_Lock::name( '10000000-0000-4000-8000-000000000001' );
		$second = Group_Lock::name( '10000000-0000-4000-8000-000000000002' );

		self::assertSame( $first, $repeat );
		self::assertNotSame( $first, $second );
		self::assertLessThanOrEqual( 64, strlen( $first ) );
		self::assertStringStartsWith( 'pwmlang:', $first );
	}
}
