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

	public function test_post_plans_use_editable_defaults_until_a_type_has_saved_selections(): void {
		$settings = array(
			'field_selections' => array(
				'post' => array(
					'book' => array(
						'copy' => array( 'author', 'guid', 'title' ),
						'link' => array( 'status', 'title', '_edit_lock' ),
					),
				),
			),
		);
		$plan     = new Sync_Plan( $this->registry(), $this->settings( $settings ) );

		self::assertSame(
			array( 'title', 'author' ),
			array_keys( $plan->copy_fields( 'post', 'book' ) )
		);
		self::assertSame( array( 'status' ), array_keys( $plan->linked_fields( 'post', 'book' ) ) );
		self::assertSame(
			array(
				'title',
				'content',
				'excerpt',
				'author',
				'publication_date',
				'comment_status',
				'ping_status',
				'password',
				'menu_order',
				'parent',
				'template',
				'featured_image',
				'taxonomy_assignments',
			),
			array_keys( $plan->copy_fields( 'post', 'page' ) )
		);
		self::assertSame(
			array(
				'author',
				'publication_date',
				'comment_status',
				'ping_status',
				'password',
				'menu_order',
				'parent',
				'template',
				'featured_image',
				'taxonomy_assignments',
			),
			array_keys( $plan->linked_fields( 'post', 'page' ) )
		);
	}

	public function test_explicit_empty_term_copy_selection_overrides_defaults(): void {
		$settings = array(
			'field_selections' => array(
				'term' => array(
					'category' => array(
						'copy' => array(),
						'link' => array( 'name', 'slug', 'description' ),
					),
				),
			),
		);
		$plan     = new Sync_Plan( $this->registry(), $this->settings( $settings ) );

		self::assertSame( array(), array_keys( $plan->copy_fields( 'term', 'category' ) ) );
		self::assertSame(
			array( 'name', 'slug', 'description' ),
			array_keys( $plan->linked_fields( 'term', 'category' ) )
		);
	}

	public function test_term_plan_defaults_copy_every_field_and_link_only_parent(): void {
		$plan = new Sync_Plan( $this->registry(), $this->settings( array() ) );

		self::assertSame(
			array( 'name', 'slug', 'description', 'parent' ),
			array_keys( $plan->copy_fields( 'term', 'category' ) )
		);
		self::assertSame( array( 'parent' ), array_keys( $plan->linked_fields( 'term', 'category' ) ) );
	}

	public function test_malformed_or_reserved_selections_never_become_a_plan(): void {
		$settings = array(
			'field_selections' => array(
				'post' => array(
					'post' => array(
						'copy' => array( '_wp_trash_meta_status', '_pwmlang_status_linked' ),
						'link' => array( '_edit_lock', 'guid' ),
					),
				),
			),
		);
		$plan     = new Sync_Plan( $this->registry(), $this->settings( $settings ) );

		self::assertSame( array(), array_keys( $plan->copy_fields( 'post', 'post' ) ) );
		self::assertSame( array(), $plan->linked_fields( 'post', 'post' ) );
	}

	public function test_consumer_registration_flags_are_effective_defaults_without_saved_selections(): void {
		$registry = $this->registry(
			static function ( string $hook, array $fields, string $object_type = '' ): array {
				if ( 'pwmlang_post_fields' === $hook && 'book' === $object_type ) {
					$fields['consumer.setting'] = array(
						'key'      => 'consumer.setting',
						'label'    => 'Consumer setting',
						'storage'  => 'post_meta',
						'meta_key' => '_consumer_setting',
						'copy'     => true,
						'link'     => true,
					);
				}
				if ( 'pwmlang_term_fields' === $hook && 'category' === $object_type ) {
					$fields['consumer.term_setting'] = array(
						'key'      => 'consumer.term_setting',
						'label'    => 'Consumer term setting',
						'storage'  => 'term_meta',
						'meta_key' => '_consumer_term_setting',
						'copy'     => true,
						'link'     => true,
					);
				}

				return $fields;
			}
		);
		$plan     = new Sync_Plan(
			$registry,
			$this->settings(
				array(
					'field_selections' => array(
						'post' => array(
							'book' => array(
								'copy' => array(),
								'link' => array(),
							),
						),
						'term' => array(
							'category' => array(
								'copy' => array(),
								'link' => array(),
							),
						),
					),
				)
			)
		);

		self::assertArrayHasKey( 'consumer.setting', $plan->copy_fields( 'post', 'book' ) );
		self::assertArrayHasKey( 'consumer.setting', $plan->linked_fields( 'post', 'book' ) );
		self::assertArrayHasKey( 'consumer.term_setting', $plan->copy_fields( 'term', 'category' ) );
		self::assertArrayHasKey( 'consumer.term_setting', $plan->linked_fields( 'term', 'category' ) );
	}

	private function registry( ?callable $filter = null ): Field_Registry {
		global $wpdb;
		$database = $wpdb instanceof wpdb ? $wpdb : new wpdb();
		$always   = static fn(): bool => true;

		return new Field_Registry(
			$database,
			new Term_Identity_Reader( $database ),
			filter: $filter,
			post_type_supports: $always,
			post_type_is_hierarchical: $always,
			post_type_has_templates: $always,
			post_type_has_taxonomies: $always,
			taxonomy_is_hierarchical: $always
		);
	}

	/**
	 * @param array<string, mixed> $settings Settings fixture.
	 */
	private function settings( array $settings ): Settings_Repository {
		if ( function_exists( 'update_option' ) ) {
			update_option( Settings_Repository::OPTION, $settings, false );
		} else {
			$GLOBALS['pwmlang_unit_options'][ Settings_Repository::OPTION ] = $settings;
		}

		return pwmlang_unit_settings_repository();
	}
}
