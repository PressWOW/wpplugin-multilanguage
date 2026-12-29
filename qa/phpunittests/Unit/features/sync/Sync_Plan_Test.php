<?php
/**
 * Synchronization plan contracts.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use wpdb;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Sync_Plan_Test extends TestCase {
	/**
	 * @dataProvider plan_cases
	 *
	 * @param array<string, mixed> $settings
	 * @param array<int, string>   $expected_copy
	 * @param array<int, string>   $expected_linked
	 */
	public function test_plans_apply_saved_selections_defaults_and_reject_reserved_fields( array $settings, string $kind, string $type, array $expected_copy, array $expected_linked ): void {
		$plan = $this->plan( $settings );

		self::assertSame( $expected_copy, array_keys( $plan->copy_fields( $kind, $type ) ) );
		self::assertSame( $expected_linked, array_keys( $plan->linked_fields( $kind, $type ) ) );
	}

	/** @return array<string, array{array<string, mixed>, string, string, array<int, string>, array<int, string>}> */
	public function plan_cases(): array {
		$sel  = static fn( string $kind, string $type, array $copy, array $link ): array => array( 'field_selections' => array( $kind => array( $type => array_combine( array( 'copy', 'link' ), array( $copy, $link ) ) ) ) );
		$book = $sel( 'post', 'book', array( 'author', 'guid', 'title' ), array( 'status', 'title', '_edit_lock' ) );

		return array(
			'post saved selections'    => array( $book, 'post', 'book', array( 'title', 'author' ), array( 'status' ) ),
			'post editable defaults'   => array(
				$book,
				'post',
				'page',
				array( 'title', 'content', 'excerpt', 'author', 'publication_date', 'comment_status', 'ping_status', 'password', 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' ),
				array( 'author', 'publication_date', 'comment_status', 'ping_status', 'password', 'menu_order', 'parent', 'template', 'featured_image', 'taxonomy_assignments' ),
			),
			'term empty copy override' => array( $sel( 'term', 'category', array(), array( 'name', 'slug', 'description' ) ), 'term', 'category', array(), array( 'name', 'slug', 'description' ) ),
			'term defaults'            => array( array(), 'term', 'category', array( 'name', 'slug', 'description', 'parent' ), array( 'parent' ) ),
			'reserved fields ignored'  => array( $sel( 'post', 'post', array( '_wp_trash_meta_status', '_pwmlang_status_linked' ), array( '_edit_lock', 'guid' ) ), 'post', 'post', array(), array() ),
		);
	}

	public function test_consumer_registration_flags_are_effective_defaults_without_saved_selections(): void {
		$meta  = static fn( string $key, string $storage, string $meta_key ): array => array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link' ), array( $key, $key, $storage, $meta_key, true, true ) );
		$empty = array_combine( array( 'copy', 'link' ), array( array(), array() ) );
		$plan  = $this->plan(
			array( 'field_selections' => array_combine( array( 'post', 'term' ), array( array( 'book' => $empty ), array( 'category' => $empty ) ) ) ),
			static function ( string $hook, array $fields, string $object_type = '' ) use ( $meta ): array {
				if ( 'pwmlang_post_fields' === $hook && 'book' === $object_type ) {
					$fields['consumer.setting'] = $meta( 'consumer.setting', 'post_meta', '_consumer_setting' );
				}
				if ( 'pwmlang_term_fields' === $hook && 'category' === $object_type ) {
					$fields['consumer.term_setting'] = $meta( 'consumer.term_setting', 'term_meta', '_consumer_term_setting' );
				}
				return $fields;
			}
		);

		self::assertArrayHasKey( 'consumer.setting', $plan->copy_fields( 'post', 'book' ) );
		self::assertArrayHasKey( 'consumer.setting', $plan->linked_fields( 'post', 'book' ) );
		self::assertArrayHasKey( 'consumer.term_setting', $plan->copy_fields( 'term', 'category' ) );
		self::assertArrayHasKey( 'consumer.term_setting', $plan->linked_fields( 'term', 'category' ) );
	}

	/** @param array<string, mixed> $settings Settings fixture. */
	private function plan( array $settings, ?callable $filter = null ): Sync_Plan {
		global $wpdb;
		$database = $wpdb instanceof wpdb ? $wpdb : new wpdb();
		$always   = static fn(): bool => true;
		if ( function_exists( 'update_option' ) ) {
			update_option( Settings_Repository::OPTION, $settings, false );
		} else {
			$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings;
		}

		return new Sync_Plan(
			new Field_Registry( $database, new Term_Identity_Reader( $database ), filter: $filter, post_type_supports: $always, post_type_is_hierarchical: $always, post_type_has_templates: $always, post_type_has_taxonomies: $always, taxonomy_is_hierarchical: $always ),
			pwmlang_unit_settings_repository()
		);
	}
}
