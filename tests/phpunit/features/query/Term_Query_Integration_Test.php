<?php
/**
 * Term language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

/**
 * Verifies term query language isolation.
 */
final class Term_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function tear_down(): void {
		unregister_taxonomy( 'pwml_topic' );
		parent::tear_down();
	}

	public function test_enabled_taxonomies_are_filtered_and_disabled_taxonomies_remain_visible(): void {
		$en  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'English',
			)
		);
		$de  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'German',
			)
		);
		$tag = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Tag',
			)
		);
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );
		$this->set_term_language( $tag, 'de' );

		$terms = get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag' ),
				'hide_empty' => false,
				'language'   => 'en',
				'fields'     => 'ids',
			)
		);
		self::assertSameSets( array( $en, $tag ), $terms );
	}

	public function test_default_null_transition_and_inactive_archives(): void {
		$null = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$fr   = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->set_term_language( $null, null );
		$this->set_term_language( $fr, 'fr' );
		$this->start_backfill( 'term', 'category' );

		self::assertContains(
			$null,
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'language'   => 'en',
					'fields'     => 'ids',
				)
			)
		);
		self::assertEmpty(
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'language'   => 'fr',
					'fields'     => 'ids',
				)
			)
		);

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$exact = get_terms(
			array(
				'taxonomy'   => 'category',
				'include'    => array( $fr ),
				'hide_empty' => false,
				'language'   => 'fr',
				'fields'     => 'ids',
			)
		);
		self::assertSame( array( $fr ), $exact );

		set_current_screen( 'edit-tags.php' );
		$admin = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'language'   => 'fr',
				'fields'     => 'ids',
			)
		);
		self::assertContains( $fr, $admin );
	}

	public function test_exact_inactive_term_uses_the_requested_objects_meta_capability(): void {
		$allowed = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Allowed inactive term',
			)
		);
		$denied  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Denied inactive term',
			)
		);
		$this->set_term_language( $allowed, 'fr' );
		$this->set_term_language( $denied, 'fr' );
		self::assertSame(
			array(),
			get_terms(
				array(
					'taxonomy'   => 'category',
					'include'    => array( $allowed ),
					'hide_empty' => false,
					'language'   => 'fr',
					'fields'     => 'ids',
				)
			)
		);
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $denied, $user_id ): array {
			if ( 'edit_term' === $cap && $user_id === $mapped_user_id && (int) ( $args[0] ?? 0 ) === $denied ) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		try {
			$allowed_result = get_terms(
				array(
					'taxonomy'   => 'category',
					'include'    => array( $allowed ),
					'hide_empty' => false,
					'language'   => 'fr',
					'fields'     => 'ids',
				)
			);
			$denied_result  = get_terms(
				array(
					'taxonomy'   => 'category',
					'include'    => array( $denied ),
					'hide_empty' => false,
					'language'   => 'fr',
					'fields'     => 'ids',
				)
			);
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}

		self::assertSame( array( $allowed ), $allowed_result );
		self::assertSame( array(), $denied_result );
	}

	public function test_authorized_admin_all_bypasses_language_filtering(): void {
		$en = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$de = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		set_current_screen( 'edit-tags.php' );
		$all = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'language'   => 'all',
				'fields'     => 'ids',
			)
		);
		self::assertContains( $en, $all );
		self::assertContains( $de, $all );
	}

	public function test_taxonomyless_global_queries_do_not_leak_enabled_terms(): void {
		$en  = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$de  = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$tag = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );
		$this->set_term_language( $tag, 'de' );

		$global = get_terms(
			array(
				'hide_empty' => false,
				'language'   => 'en',
				'fields'     => 'ids',
			)
		);
		self::assertContains( $en, $global );
		self::assertNotContains( $de, $global );
		self::assertContains( $tag, $global );
	}

	public function test_inactive_language_rejection_applies_only_to_enabled_taxonomies(): void {
		$enabled  = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$disabled = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$this->set_term_language( $enabled, 'fr' );
		$this->set_term_language( $disabled, 'fr' );

		$terms = get_terms(
			array(
				'taxonomy'   => array( 'category', 'post_tag' ),
				'hide_empty' => false,
				'language'   => 'fr',
				'fields'     => 'ids',
			)
		);
		self::assertNotContains( $enabled, $terms );
		self::assertContains( $disabled, $terms );
	}

	public function test_all_language_bypass_uses_taxonomy_edit_capability(): void {
		register_taxonomy(
			'pwml_topic',
			'post',
			array(
				'public'       => true,
				'show_ui'      => true,
				'capabilities' => array(
					'manage_terms' => 'manage_pwml_topics',
					'edit_terms'   => 'manage_pwml_topics',
					'delete_terms' => 'manage_pwml_topics',
					'assign_terms' => 'edit_posts',
				),
			)
		);
		$this->set_language_settings( array( 'post' ), array( 'pwml_topic' ) );
		$en = self::factory()->term->create( array( 'taxonomy' => 'pwml_topic' ) );
		$de = self::factory()->term->create( array( 'taxonomy' => 'pwml_topic' ) );
		$this->set_term_language( $en, 'en' );
		$this->set_term_language( $de, 'de' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		set_current_screen( 'edit-tags.php' );

		$denied = get_terms(
			array(
				'taxonomy'   => 'pwml_topic',
				'hide_empty' => false,
				'language'   => 'all',
				'fields'     => 'ids',
			)
		);
		self::assertContains( $en, $denied );
		self::assertNotContains( $de, $denied );

		$user = new WP_User( $user_id );
		$user->add_cap( 'manage_pwml_topics' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
		try {
			$allowed = get_terms(
				array(
					'taxonomy'   => 'pwml_topic',
					'hide_empty' => false,
					'language'   => 'all',
					'fields'     => 'ids',
				)
			);
			self::assertContains( $en, $allowed );
			self::assertContains( $de, $allowed );
		} finally {
			$user->remove_cap( 'manage_pwml_topics' );
		}
	}

	public function test_term_query_plan_uses_language_slug_index(): void {
		global $wpdb;
		$sql  = $wpdb->prepare(
			'EXPLAIN SELECT term_id FROM %i WHERE language = %s AND slug = %s',
			$wpdb->terms,
			'en',
			'news'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$plan = $wpdb->get_row( $sql, ARRAY_A );
		self::assertStringContainsString( 'pwmlang_language_slug', (string) $plan['key'] );
		self::assertStringNotContainsString( 'term_taxonomy', strtolower( $sql ) );
	}
}
