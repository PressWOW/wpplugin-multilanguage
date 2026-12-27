<?php
/**
 * Integrated content query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

/**
 * Verifies mixed off, linked, and integrated query visibility.
 */
final class Integrated_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'pwml_linked',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_post_type(
			'pwml_integrated',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_post_type(
			'pwml_off',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_taxonomy(
			'pwml_linked_topic',
			array( 'post' ),
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_taxonomy(
			'pwml_integrated_topic',
			array( 'post' ),
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		register_taxonomy(
			'pwml_off_topic',
			array( 'post' ),
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		$this->set_mixed_modes();
	}

	public function tear_down(): void {
		foreach ( array( 'pwml_linked', 'pwml_integrated', 'pwml_off' ) as $post_type ) {
			unregister_post_type( $post_type );
		}
		foreach ( array( 'pwml_linked_topic', 'pwml_integrated_topic', 'pwml_off_topic' ) as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		parent::tear_down();
	}

	public function test_mixed_post_queries_filter_only_linked_types_across_search_pagination_and_cache(): void {
		$linked_en     = $this->post( 'pwml_linked', 'en', 'Needle linked English' );
		$linked_de     = $this->post( 'pwml_linked', 'de', 'Needle linked German' );
		$integrated_a  = $this->post( 'pwml_integrated', null, '[en]Needle one[/en][de]Nadel eins[/de]' );
		$integrated_b  = $this->post( 'pwml_integrated', 'fr', '[en]Needle two[/en][de]Nadel zwei[/de]' );
		$off           = $this->post( 'pwml_off', 'de', 'Needle ordinary' );
		$english_query = $this->post_query( 'en', 2, 1 );

		self::assertSameSets( array( $linked_en, $integrated_a ), $english_query->posts );
		self::assertSame( 4, $english_query->found_posts );
		self::assertSame( 2, $english_query->max_num_pages );

		$english_page_two = $this->post_query( 'en', 2, 2 );
		self::assertSameSets( array( $integrated_b, $off ), $english_page_two->posts );
		self::assertNotContains( $linked_de, array_merge( $english_query->posts, $english_page_two->posts ) );

		$german = $this->post_query( 'de', -1, 1 );
		self::assertSameSets( array( $linked_de, $integrated_a, $integrated_b, $off ), $german->posts );
		self::assertNotContains( $linked_en, $german->posts );

		$raw_search = new WP_Query(
			array(
				'post_type'      => array( 'pwml_linked', 'pwml_integrated', 'pwml_off' ),
				'post_status'    => 'publish',
				'language'       => 'en',
				's'              => 'Nadel eins',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'cache_results'  => true,
			)
		);
		self::assertSame( array( $integrated_a ), $raw_search->posts );

		$cached_english = $this->post_query( 'en', -1, 1 );
		self::assertContains( $linked_en, $cached_english->posts );
		self::assertNotContains( $linked_de, $cached_english->posts );
	}

	public function test_integrated_and_off_posts_remain_visible_for_inactive_and_anonymous_all_queries(): void {
		$linked_fr  = $this->post( 'pwml_linked', 'fr', 'Linked inactive' );
		$integrated = $this->post( 'pwml_integrated', null, 'Integrated inactive folder' );
		$off        = $this->post( 'pwml_off', 'fr', 'Ordinary inactive folder' );

		foreach ( array( 'fr', 'all' ) as $language ) {
			$query = new WP_Query(
				array(
					'post_type'      => array( 'pwml_linked', 'pwml_integrated', 'pwml_off' ),
					'post_status'    => 'publish',
					'language'       => $language,
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			);
			self::assertContains( $integrated, $query->posts );
			self::assertContains( $off, $query->posts );
			self::assertNotContains( $linked_fr, $query->posts );
		}

		$singular = new WP_Query(
			array(
				'p'         => $integrated,
				'post_type' => 'pwml_integrated',
				'language'  => 'fr',
			)
		);
		self::assertSame( $integrated, $singular->post->ID );

		$rest = new WP_Query(
			array(
				'post_type'             => array( 'pwml_linked', 'pwml_integrated', 'pwml_off' ),
				'post_status'           => 'publish',
				'language'              => 'fr',
				'_pwmlang_rest_request' => true,
				'fields'                => 'ids',
				'posts_per_page'        => -1,
			)
		);
		self::assertContains( $integrated, $rest->posts );
		self::assertContains( $off, $rest->posts );
		self::assertNotContains( $linked_fr, $rest->posts );
	}

	public function test_mixed_term_queries_filter_only_linked_taxonomies(): void {
		$linked_en    = $this->term( 'pwml_linked_topic', 'en' );
		$linked_de    = $this->term( 'pwml_linked_topic', 'de' );
		$integrated_a = $this->term( 'pwml_integrated_topic', null );
		$integrated_b = $this->term( 'pwml_integrated_topic', 'fr' );
		$off          = $this->term( 'pwml_off_topic', 'de' );
		$taxonomies   = array( 'pwml_linked_topic', 'pwml_integrated_topic', 'pwml_off_topic' );
		$english      = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'en',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		self::assertSameSets( array( $linked_en, $integrated_a, $integrated_b, $off ), $english );
		self::assertNotContains( $linked_de, $english );

		$inactive = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'fr',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		self::assertSameSets( array( $integrated_a, $integrated_b, $off ), $inactive );
		self::assertNotContains( $linked_en, $inactive );
		self::assertNotContains( $linked_de, $inactive );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-tags' );
		$all = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'all',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		self::assertSameSets( array( $linked_en, $linked_de, $integrated_a, $integrated_b, $off ), $all );
		$admin_all = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'all',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		self::assertSameSets( $all, $admin_all );
		set_current_screen( 'front' );
		wp_set_current_user( 0 );

		$exact = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'include'    => array( $linked_de, $integrated_b ),
				'language'   => 'en',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		self::assertSame( array( $integrated_b ), array_values( $exact ) );

		$first_page = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'en',
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 2,
				'offset'     => 0,
			)
		);
		$second_page = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'language'   => 'en',
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 2,
				'offset'     => 2,
			)
		);
		self::assertCount( 2, $first_page );
		self::assertCount( 2, $second_page );
		self::assertSameSets( $english, array_merge( $first_page, $second_page ) );

		$rest = get_terms(
			array(
				'taxonomy'               => $taxonomies,
				'language'               => 'en',
				'_pwmlang_rest_request' => true,
				'hide_empty'             => false,
				'fields'                 => 'ids',
				'cache_results'          => true,
			)
		);
		self::assertSameSets( $english, $rest );
		$german_cached = get_terms(
			array(
				'taxonomy'      => $taxonomies,
				'language'      => 'de',
				'hide_empty'    => false,
				'fields'        => 'ids',
				'cache_results' => true,
			)
		);
		self::assertContains( $linked_de, $german_cached );
		self::assertNotContains( $linked_en, $german_cached );
	}

	private function set_mixed_modes(): void {
		$settings                    = get_option( 'pwmlang_settings', array() );
		$settings['post_type_modes'] = array(
			'pwml_linked'     => 'linked',
			'pwml_integrated' => 'integrated',
		);
		$settings['taxonomy_modes']  = array(
			'pwml_linked_topic'     => 'linked',
			'pwml_integrated_topic' => 'integrated',
		);
		update_option( 'pwmlang_settings', $settings, false );
		wp_cache_flush();
	}

	private function post( string $post_type, ?string $language, string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$this->set_post_language( $post_id, $language );

		return $post_id;
	}

	private function term( string $taxonomy, ?string $language ): int {
		$term_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
		$this->set_term_language( $term_id, $language );

		return $term_id;
	}

	private function post_query( string $language, int $per_page, int $page ): WP_Query {
		return new WP_Query(
			array(
				'post_type'      => array( 'pwml_linked', 'pwml_integrated', 'pwml_off' ),
				'post_status'    => 'publish',
				'language'       => $language,
				'fields'         => 'ids',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'cache_results'  => true,
			)
		);
	}
}
