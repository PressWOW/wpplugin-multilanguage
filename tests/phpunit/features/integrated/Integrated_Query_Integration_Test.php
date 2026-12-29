<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/query/Query_Test_Case.php';

final class Integrated_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	private const POST_TYPES = array( 'pwml_linked', 'pwml_integrated', 'pwml_off' );
	private const TAXONOMIES = array( 'pwml_linked_topic', 'pwml_integrated_topic', 'pwml_off_topic' );

	public function set_up(): void {
		parent::set_up();
		$args = array(
			'public'  => true,
			'show_ui' => true,
		);
		foreach ( self::POST_TYPES as $post_type ) {
			register_post_type( $post_type, $args );
		}
		foreach ( self::TAXONOMIES as $taxonomy ) {
			register_taxonomy( $taxonomy, array( 'post' ), $args );
		}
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

	public function tear_down(): void {
		foreach ( self::POST_TYPES as $post_type ) {
			unregister_post_type( $post_type );
		}
		foreach ( self::TAXONOMIES as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		parent::tear_down();
	}

	public function test_mixed_post_queries_filter_only_linked_types_across_search_pagination_inactive_and_cache(): void {
		$linked_en    = $this->post( 'pwml_linked', 'en', 'Needle linked English' );
		$linked_de    = $this->post( 'pwml_linked', 'de', 'Needle linked German' );
		$linked_fr    = $this->post( 'pwml_linked', 'fr', 'Linked inactive' );
		$integrated_a = $this->post( 'pwml_integrated', null, '[en]Needle one[/en][de]Nadel eins[/de]' );
		$integrated_b = $this->post( 'pwml_integrated', 'fr', '[en]Needle two[/en][de]Nadel zwei[/de]' );
		$off          = $this->post( 'pwml_off', 'de', 'Needle ordinary' );

		$page_one = $this->post_query( 'en', 2, 1 );
		self::assertSameSets( array( $linked_en, $integrated_a ), $page_one->posts );
		self::assertSame( array( 4, 2 ), array( $page_one->found_posts, $page_one->max_num_pages ) );

		$page_two = $this->post_query( 'en', 2, 2 );
		self::assertSameSets( array( $integrated_b, $off ), $page_two->posts );
		self::assertNotContains( $linked_de, array_merge( $page_one->posts, $page_two->posts ) );

		$german = $this->post_query( 'de', -1, 1 );
		self::assertSameSets( array( $linked_de, $integrated_a, $integrated_b, $off ), $german->posts );
		self::assertNotContains( $linked_en, $german->posts );

		self::assertSame( array( $integrated_a ), $this->post_query( 'en', -1, 1, search: 'Nadel eins' )->posts );

		$cached = $this->post_query( 'en', -1, 1 );
		self::assertContains( $linked_en, $cached->posts );
		self::assertNotContains( $linked_de, $cached->posts );

		foreach ( array( array( 'fr', false ), array( 'all', false ), array( 'fr', true ) ) as $case ) {
			$posts = $this->post_query( $case[0], -1, 1, rest: $case[1] )->posts;
			self::assertContains( $integrated_a, $posts );
			self::assertContains( $off, $posts );
			self::assertNotContains( $linked_fr, $posts );
		}

		$singular = new WP_Query(
			array(
				'p'         => $integrated_a,
				'post_type' => 'pwml_integrated',
				'language'  => 'fr',
			)
		);
		self::assertSame( $integrated_a, $singular->post->ID );
	}

	public function test_mixed_term_queries_filter_only_linked_taxonomies(): void {
		$linked_en    = $this->term( 'pwml_linked_topic', 'en' );
		$linked_de    = $this->term( 'pwml_linked_topic', 'de' );
		$integrated_a = $this->term( 'pwml_integrated_topic', null );
		$integrated_b = $this->term( 'pwml_integrated_topic', 'fr' );
		$off          = $this->term( 'pwml_off_topic', 'de' );

		$english = $this->term_ids( 'en' );
		self::assertSameSets( array( $linked_en, $integrated_a, $integrated_b, $off ), $english );
		self::assertNotContains( $linked_de, $english );

		$inactive = $this->term_ids( 'fr' );
		self::assertSameSets( array( $integrated_a, $integrated_b, $off ), $inactive );
		self::assertNotContains( $linked_en, $inactive );
		self::assertNotContains( $linked_de, $inactive );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-tags' );
		try {
			self::assertSameSets( array( $linked_en, $linked_de, $integrated_a, $integrated_b, $off ), $this->term_ids( 'all' ) );
		} finally {
			set_current_screen( 'front' );
			wp_set_current_user( 0 );
		}

		self::assertSame( array( $integrated_b ), array_values( $this->term_ids( 'en', inc: array( $linked_de, $integrated_b ) ) ) );

		$first  = $this->term_ids( 'en', number: 2, offset: 0 );
		$second = $this->term_ids( 'en', number: 2, offset: 2 );
		self::assertSame( array( 2, 2 ), array( count( $first ), count( $second ) ) );
		self::assertSameSets( $english, array_merge( $first, $second ) );

		self::assertSameSets( $english, $this->term_ids( 'en', rest: true, cache: true ) );
		$de_cached = $this->term_ids( 'de', cache: true );
		self::assertContains( $linked_de, $de_cached );
		self::assertNotContains( $linked_en, $de_cached );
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
		$this->set_term_language( $term_id, $taxonomy, $language );
		return $term_id;
	}

	private function post_query( string $language, int $per_page, int $page, ?string $search = null, bool $rest = false ): WP_Query {
		$args = array(
			'post_type'      => self::POST_TYPES,
			'post_status'    => 'publish',
			'language'       => $language,
			'fields'         => 'ids',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'cache_results'  => true,
		);
		if ( null !== $search ) {
			$args['s'] = $search;
		}
		if ( $rest ) {
			$args['_pwmlang_rest_request'] = true;
		}
		return new WP_Query( $args );
	}

	/**
	 * @param array<int, int>|null $inc Optional term IDs to include.
	 * @return array<int, int>
	 */
	private function term_ids( string $language, ?array $inc = null, ?int $number = null, ?int $offset = null, bool $rest = false, bool $cache = false ): array {
		$args = array(
			'taxonomy'   => self::TAXONOMIES,
			'language'   => $language,
			'hide_empty' => false,
			'fields'     => 'ids',
		);
		if ( null !== $inc ) {
			$args['include'] = $inc;
		}
		if ( null !== $number ) {
			$args['number'] = $number;
			$args['offset'] = $offset ?? 0;
		}
		if ( $rest ) {
			$args['_pwmlang_rest_request'] = true;
		}
		if ( $cache ) {
			$args['cache_results'] = true;
		}
		return get_terms( $args );
	}
}
