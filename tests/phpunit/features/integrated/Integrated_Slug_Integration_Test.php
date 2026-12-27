<?php
/**
 * Integrated automatic slug integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Slug_Generator;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;

final class Integrated_Slug_Integration_Test extends WP_UnitTestCase {

	private Integrated_Slug_Generator $generator;

	public function set_up(): void {
		parent::set_up();
		register_post_type( 'pwml_off', array( 'public' => true ) );
		register_taxonomy( 'pwml_integrated_topic', 'post', array( 'public' => true ) );
		register_taxonomy( 'pwml_off_topic', 'post', array( 'public' => true ) );
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 0 ),
					'de' => $this->language( 'de', 1 ),
					'fr' => $this->language( 'fr', 2, false ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array(
					'post' => 'integrated',
					'page' => 'linked',
				),
				'taxonomy_modes'   => array(
					'pwml_integrated_topic' => 'integrated',
					'post_tag'              => 'linked',
				),
			),
			false
		);
		wp_cache_flush();

		$languages       = Test_Service_Factory::languages();
		$this->generator = new Integrated_Slug_Generator(
			Test_Service_Factory::modes(),
			$languages->catalog,
			new Language_Tag_Parser()
		);
		$this->generator->register_hooks();
	}

	public function tear_down(): void {
		remove_filter( 'wp_insert_post_data', array( $this->generator, 'post_data' ), 20 );
		remove_filter( 'wp_insert_attachment_data', array( $this->generator, 'post_data' ), 20 );
		remove_filter( 'wp_insert_term_data', array( $this->generator, 'term_data' ), 20 );
		remove_filter( 'wp_update_term_data', array( $this->generator, 'update_term_data' ), 20 );
		unregister_post_type( 'pwml_off' );
		unregister_taxonomy( 'pwml_integrated_topic' );
		unregister_taxonomy( 'pwml_off_topic' );
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		parent::tear_down();
	}

	public function test_automatic_post_slug_uses_default_then_first_configured_available_segment(): void {
		$default_id  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => '[de]Deutscher Titel[/de][en]English title[/en]',
			)
		);
		$fallback_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => '[fr]Titre français[/fr][de]Deutscher Titel[/de]',
			)
		);
		$inactive_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => '[fr]Titre français[/fr]',
			)
		);

		self::assertSame( 'english-title', get_post_field( 'post_name', $default_id, 'raw' ) );
		self::assertSame( 'deutscher-titel', get_post_field( 'post_name', $fallback_id, 'raw' ) );
		self::assertSame( 'titre-francais', get_post_field( 'post_name', $inactive_id, 'raw' ) );
		self::assertSame(
			'[de]Deutscher Titel[/de][en]English title[/en]',
			get_post_field( 'post_title', $default_id, 'raw' )
		);
	}

	public function test_explicit_post_slug_is_not_changed_by_the_generator(): void {
		$data = array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => '[de]Deutsch[/de][en]English[/en]',
			'post_name'   => 'Exact_Bytes--Stay',
		);

		self::assertSame(
			$data,
			$this->generator->post_data(
				$data,
				array(),
				array( 'post_name' => 'Exact_Bytes--Stay' ),
				false
			)
		);
	}

	public function test_title_only_post_updates_preserve_the_existing_slug(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => '[de]Deutsch[/de][en]English[/en]',
				'post_name'   => 'existing-shared-slug',
			)
		);

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => '[de]Geändert[/de][en]Changed[/en]',
			)
		);

		self::assertSame( 'existing-shared-slug', get_post_field( 'post_name', $post_id, 'raw' ) );
		self::assertSame(
			'[de]Geändert[/de][en]Changed[/en]',
			get_post_field( 'post_title', $post_id, 'raw' )
		);
	}

	public function test_publishing_a_blank_slug_draft_generates_from_the_default_language(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => '[de]Deutscher Entwurf[/de][en]English draft[/en]',
			)
		);
		self::assertSame( '', get_post_field( 'post_name', $post_id, 'raw' ) );

		wp_insert_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
				'post_title'  => '[de]Deutscher Entwurf[/de][en]English draft[/en]',
			)
		);

		self::assertSame( 'english-draft', get_post_field( 'post_name', $post_id, 'raw' ) );
		self::assertSame(
			'[de]Deutscher Entwurf[/de][en]English draft[/en]',
			get_post_field( 'post_title', $post_id, 'raw' )
		);
	}

	public function test_linked_and_off_post_types_keep_core_slug_generation(): void {
		$title  = '[de]Deutscher Titel[/de][en]English title[/en]';
		$linked = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		$off    = self::factory()->post->create(
			array(
				'post_type'   => 'pwml_off',
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);

		self::assertSame( sanitize_title( $title ), get_post_field( 'post_name', $linked, 'raw' ) );
		self::assertSame( sanitize_title( $title ), get_post_field( 'post_name', $off, 'raw' ) );
	}

	public function test_automatic_term_slug_uses_default_and_keeps_name_and_explicit_slug_raw(): void {
		$automatic = wp_insert_term(
			'[de]Deutsches Thema[/de][en]English topic[/en]',
			'pwml_integrated_topic'
		);
		$explicit  = wp_insert_term(
			'[de]Andere[/de][en]Other[/en]',
			'pwml_integrated_topic',
			array( 'slug' => 'exact-custom-slug' )
		);
		$fallback  = wp_insert_term(
			'[fr]Sujet français[/fr][de]Deutsches Ersatzthema[/de]',
			'pwml_integrated_topic'
		);
		$inactive  = wp_insert_term(
			'[fr]Sujet inactif[/fr]',
			'pwml_integrated_topic'
		);

		self::assertNotWPError( $automatic );
		self::assertNotWPError( $explicit );
		self::assertNotWPError( $fallback );
		self::assertNotWPError( $inactive );
		$automatic_term = WP_Term::get_instance( $automatic['term_id'], 'pwml_integrated_topic' );
		$explicit_term  = WP_Term::get_instance( $explicit['term_id'], 'pwml_integrated_topic' );
		$fallback_term  = WP_Term::get_instance( $fallback['term_id'], 'pwml_integrated_topic' );
		$inactive_term  = WP_Term::get_instance( $inactive['term_id'], 'pwml_integrated_topic' );

		self::assertSame( 'english-topic', $automatic_term->slug );
		self::assertSame( 'deutsches-ersatzthema', $fallback_term->slug );
		self::assertSame( 'sujet-inactif', $inactive_term->slug );
		self::assertSame( '[de]Deutsches Thema[/de][en]English topic[/en]', $automatic_term->name );
		self::assertSame( 'exact-custom-slug', $explicit_term->slug );

		$data = array(
			'name' => '[de]Andere[/de][en]Other[/en]',
			'slug' => 'Exact_Bytes--Stay',
		);
		self::assertSame(
			$data,
			$this->generator->term_data(
				$data,
				'pwml_integrated_topic',
				array( 'slug' => 'Exact_Bytes--Stay' )
			)
		);
	}

	public function test_term_updates_generate_only_a_previously_blank_or_explicitly_blank_slug(): void {
		global $wpdb;

		$blank = wp_insert_term( 'Initial blank', 'pwml_integrated_topic' );
		self::assertNotWPError( $blank );
		$wpdb->update( $wpdb->terms, array( 'slug' => '' ), array( 'term_id' => $blank['term_id'] ) );
		clean_term_cache( $blank['term_id'], 'pwml_integrated_topic' );

		$updated_blank = wp_update_term(
			$blank['term_id'],
			'pwml_integrated_topic',
			array( 'name' => '[de]Aktualisiert[/de][en]Updated[/en]' )
		);
		self::assertNotWPError( $updated_blank );
		self::assertSame(
			'updated',
			WP_Term::get_instance( $blank['term_id'], 'pwml_integrated_topic' )->slug
		);

		$existing = wp_insert_term(
			'[de]Bestehend[/de][en]Existing[/en]',
			'pwml_integrated_topic',
			array( 'slug' => 'keep-existing' )
		);
		self::assertNotWPError( $existing );
		self::assertNotWPError(
			wp_update_term(
				$existing['term_id'],
				'pwml_integrated_topic',
				array( 'name' => '[de]Geändert[/de][en]Changed[/en]' )
			)
		);
		self::assertSame(
			'keep-existing',
			WP_Term::get_instance( $existing['term_id'], 'pwml_integrated_topic' )->slug
		);

		self::assertNotWPError(
			wp_update_term(
				$existing['term_id'],
				'pwml_integrated_topic',
				array(
					'name' => '[de]Nochmals[/de][en]Again[/en]',
					'slug' => 'explicit-update',
				)
			)
		);
		self::assertSame(
			'explicit-update',
			WP_Term::get_instance( $existing['term_id'], 'pwml_integrated_topic' )->slug
		);
	}

	public function test_linked_and_off_taxonomies_keep_core_slug_generation(): void {
		$name   = '[de]Deutsches Thema[/de][en]English topic[/en]';
		$linked = wp_insert_term( $name, 'post_tag' );
		$off    = wp_insert_term( $name, 'pwml_off_topic' );

		self::assertNotWPError( $linked );
		self::assertNotWPError( $off );
		self::assertSame(
			sanitize_title( $name ),
			WP_Term::get_instance( $linked['term_id'], 'post_tag' )->slug
		);
		self::assertSame(
			sanitize_title( $name ),
			WP_Term::get_instance( $off['term_id'], 'pwml_off_topic' )->slug
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function language( string $code, int $position, bool $active = true ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		);
	}
}
