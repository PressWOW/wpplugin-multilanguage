<?php
/**
 * Term language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Query_Test_Case.php';

final class Term_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function tear_down(): void {
		unregister_taxonomy( 'pwml_topic' );
		parent::tear_down();
	}

	/** @dataProvider term_visibility_cases */
	public function test_term_visibility_and_admin_all_boundaries( ?array $taxonomy, string $language, ?string $role, string $screen, array $present, array $absent, bool $exact_set ): void {
		$seeded = array(
			'en'     => $this->seed_term( 'category', 'en' ),
			'de'     => $this->seed_term( 'category', 'de' ),
			'fr'     => $this->seed_term( 'category', 'fr' ),
			'tag_de' => $this->seed_term( 'post_tag', 'de' ),
			'tag_fr' => $this->seed_term( 'post_tag', 'fr' ),
		);
		if ( null !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		set_current_screen( $screen );

		$ids = $this->term_ids( $language, null !== $taxonomy ? array( 'taxonomy' => $taxonomy ) : array() );
		if ( $exact_set ) {
			self::assertSameSets( array_map( static fn( string $k ): int => $seeded[ $k ], $present ), $ids );
			return;
		}
		foreach ( $present as $key ) {
			self::assertContains( $seeded[ $key ], $ids );
		}
		foreach ( $absent as $key ) {
			self::assertNotContains( $seeded[ $key ], $ids );
		}
	}

	/** @return array<string, array{?array<int, string>, string, ?string, string, array<int, string>, array<int, string>, bool}> */
	public static function term_visibility_cases(): array {
		return array(
			'mixed enabled and disabled'         => array( array( 'category', 'post_tag' ), 'en', null, 'front', array( 'en', 'tag_de', 'tag_fr' ), array( 'de', 'fr' ), true ),
			'taxonomyless global hides disabled' => array( null, 'en', null, 'front', array( 'en', 'tag_de' ), array( 'de' ), false ),
			'inactive skips disabled taxonomies' => array( array( 'category', 'post_tag' ), 'fr', null, 'front', array( 'tag_fr' ), array( 'fr' ), false ),
			'authorized admin all bypasses'      => array( array( 'category' ), 'all', 'editor', 'edit-tags.php', array( 'en', 'de' ), array(), false ),
		);
	}

	public function test_default_null_transition_and_inactive_archives(): void {
		$null = $this->seed_term( 'category', null );
		$fr   = $this->seed_term( 'category', 'fr' );
		$this->start_backfill( 'term', 'category' );

		self::assertContains( $null, $this->term_ids( 'en', array( 'taxonomy' => 'category' ) ) );
		self::assertEmpty( $this->term_ids( 'fr', array( 'taxonomy' => 'category' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$include = array(
			'taxonomy' => 'category',
			'include'  => array( $fr ),
		);
		self::assertSame( array( $fr ), $this->term_ids( 'fr', $include ) );

		set_current_screen( 'edit-tags.php' );
		self::assertContains( $fr, $this->term_ids( 'fr', array( 'taxonomy' => 'category' ) ) );
	}

	public function test_exact_inactive_term_uses_the_requested_objects_meta_capability(): void {
		$allowed = $this->seed_term( 'category', 'fr', array( 'name' => 'Allowed inactive term' ) );
		$denied  = $this->seed_term( 'category', 'fr', array( 'name' => 'Denied inactive term' ) );
		$query   = fn( int $id ): array => $this->term_ids(
			'fr',
			array(
				'taxonomy' => 'category',
				'include'  => array( $id ),
			)
		);
		self::assertSame( array(), $query( $allowed ) );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$deny_exact = static fn( array $caps, string $cap, int $uid, array $args ): array => 'edit_term' === $cap && $user_id === $uid && (int) ( $args[0] ?? 0 ) === $denied
			? array( 'do_not_allow' )
			: $caps;
		$this->with_filter(
			'map_meta_cap',
			$deny_exact,
			static function () use ( $allowed, $denied, $query ): void {
				self::assertSame( array( $allowed ), $query( $allowed ) );
				self::assertSame( array(), $query( $denied ) );
			},
			10,
			4
		);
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
		$en      = $this->seed_term( 'pwml_topic', 'en' );
		$de      = $this->seed_term( 'pwml_topic', 'de' );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		set_current_screen( 'edit-tags.php' );

		$denied = $this->term_ids( 'all', array( 'taxonomy' => 'pwml_topic' ) );
		self::assertContains( $en, $denied );
		self::assertNotContains( $de, $denied );

		$user = new WP_User( $user_id );
		$user->add_cap( 'manage_pwml_topics' );
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
		try {
			$allowed = $this->term_ids( 'all', array( 'taxonomy' => 'pwml_topic' ) );
			self::assertContains( $en, $allowed );
			self::assertContains( $de, $allowed );
		} finally {
			$user->remove_cap( 'manage_pwml_topics' );
		}
	}

	public function test_term_query_plan_uses_language_slug_index(): void {
		global $wpdb;

		$this->seed_term( 'category', 'en', array( 'slug' => 'news' ) );
		$de = $this->seed_term( 'category', 'de', array( 'slug' => 'nachrichten' ) );
		wp_cache_flush();

		$query = new WP_Term_Query();
		$ids   = $query->query(
			array(
				'taxonomy'   => 'category',
				'slug'       => 'nachrichten',
				'language'   => 'de',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		self::assertSame( array( $de ), $ids );
		self::assertNotSame( '', trim( $query->request ) );
		self::assertStringNotContainsString( 'force index', strtolower( $query->request ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Explains the real WP_Term_Query SQL generated above.
		$plans = $wpdb->get_results( 'EXPLAIN ' . $query->request, ARRAY_A );
		self::assertIsArray( $plans );
		$terms_plan = current( array_filter( $plans, static fn( array $row ): bool => in_array( $row['table'] ?? null, array( 't', $wpdb->terms ), true ) ) );
		self::assertIsArray( $terms_plan );
		self::assertStringContainsString( 'pwmlang_language_slug', (string) ( $terms_plan['possible_keys'] ?? '' ) );
	}

	/** @return array<int, int> */
	private function term_ids( string $language, array $args = array() ): array {
		$defaults = array(
			'language'   => $language,
			'hide_empty' => false,
			'fields'     => 'ids',
		);
		$result   = get_terms( array_merge( $defaults, $args ) );
		return is_array( $result ) ? $result : array();
	}
}
