<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Slug_Generator;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;

final class Integrated_Slug_Integration_Test extends Integration_Test_Case {

	private Integrated_Slug_Generator $generator;

	public function set_up(): void {
		parent::set_up();
		register_post_type( 'pwml_off', array( 'public' => true ) );
		register_taxonomy( 'pwml_integrated_topic', 'post', array( 'public' => true ) );
		register_taxonomy( 'pwml_off_topic', 'post', array( 'public' => true ) );
		$this->seed_languages(
			array( self::language( 'en', position: 0 ), self::language( 'de', position: 1 ), self::language( 'fr', position: 2, active: false ) ),
			default: 'en',
			post_type_modes: array(
				'post' => 'integrated',
				'page' => 'linked',
			),
			taxonomy_modes: array(
				'pwml_integrated_topic' => 'integrated',
				'post_tag'              => 'linked',
			)
		);
		wp_cache_flush();
		$this->generator = new Integrated_Slug_Generator( Test_Service_Factory::modes(), Test_Service_Factory::languages()->catalog, new Language_Tag_Parser() );
		$this->generator->register_hooks();
	}

	public function tear_down(): void {
		foreach ( array( array( 'wp_insert_post_data', 'post_data' ), array( 'wp_insert_attachment_data', 'post_data' ), array( 'wp_insert_term_data', 'term_data' ), array( 'wp_update_term_data', 'update_term_data' ) ) as $h ) {
			remove_filter( $h[0], array( $this->generator, $h[1] ), 20 );
		}
		unregister_post_type( 'pwml_off' );
		unregister_taxonomy( 'pwml_integrated_topic' );
		unregister_taxonomy( 'pwml_off_topic' );
		parent::tear_down();
	}

	public function test_automatic_and_non_integrated_post_slug_generation_and_updates(): void {
		$raw_title = '[de]Deutscher Titel[/de][en]English title[/en]';
		foreach ( array( array( 'post', $raw_title, 'english-title' ), array( 'post', '[fr]Titre français[/fr][de]Deutscher Titel[/de]', 'deutscher-titel' ), array( 'post', '[fr]Titre français[/fr]', 'titre-francais' ), array( 'page', $raw_title, sanitize_title( $raw_title ) ), array( 'pwml_off', $raw_title, sanitize_title( $raw_title ) ) ) as $case ) {
			$id = $this->make_post( $case[0], 'publish', $case[1] );
			self::assertSame( array( $case[2], $case[1] ), array( get_post_field( 'post_name', $id, 'raw' ), get_post_field( 'post_title', $id, 'raw' ) ) );
		}

		$data = array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => '[de]Deutsch[/de][en]English[/en]',
			'post_name'   => 'Exact_Bytes--Stay',
		);
		self::assertSame( $data, $this->generator->post_data( $data, array(), array( 'post_name' => 'Exact_Bytes--Stay' ), false ) );

		$existing = $this->make_post( 'post', 'publish', '[de]Deutsch[/de][en]English[/en]', 'existing-shared-slug' );
		wp_update_post(
			array(
				'ID'         => $existing,
				'post_title' => '[de]Geändert[/de][en]Changed[/en]',
			)
		);
		self::assertSame( array( 'existing-shared-slug', '[de]Geändert[/de][en]Changed[/en]' ), array( get_post_field( 'post_name', $existing, 'raw' ), get_post_field( 'post_title', $existing, 'raw' ) ) );

		$draft_title = '[de]Deutscher Entwurf[/de][en]English draft[/en]';
		$draft       = $this->make_post( 'post', 'draft', $draft_title );
		self::assertSame( '', get_post_field( 'post_name', $draft, 'raw' ) );
		wp_insert_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
				'post_title'  => $draft_title,
			)
		);
		self::assertSame( array( 'english-draft', $draft_title ), array( get_post_field( 'post_name', $draft, 'raw' ), get_post_field( 'post_title', $draft, 'raw' ) ) );
	}

	public function test_automatic_and_non_integrated_term_slug_generation_and_updates(): void {
		global $wpdb;

		$raw_name = '[de]Deutsches Thema[/de][en]English topic[/en]';
		foreach ( array( array( 'pwml_integrated_topic', $raw_name, array(), 'english-topic' ), array( 'pwml_integrated_topic', '[de]Andere[/de][en]Other[/en]', array( 'slug' => 'exact-custom-slug' ), 'exact-custom-slug' ), array( 'pwml_integrated_topic', '[fr]Sujet français[/fr][de]Deutsches Ersatzthema[/de]', array(), 'deutsches-ersatzthema' ), array( 'pwml_integrated_topic', '[fr]Sujet inactif[/fr]', array(), 'sujet-inactif' ), array( 'post_tag', $raw_name, array(), sanitize_title( $raw_name ) ), array( 'pwml_off_topic', $raw_name, array(), sanitize_title( $raw_name ) ) ) as $case ) {
			$inserted = wp_insert_term( $case[1], $case[0], $case[2] );
			self::assertNotWPError( $inserted );
			$term = WP_Term::get_instance( $inserted['term_id'], $case[0] );
			self::assertSame( array( $case[3], $case[1] ), array( $term->slug, $term->name ) );
		}

		$data = array(
			'name' => '[de]Andere[/de][en]Other[/en]',
			'slug' => 'Exact_Bytes--Stay',
		);
		self::assertSame( $data, $this->generator->term_data( $data, 'pwml_integrated_topic', array( 'slug' => 'Exact_Bytes--Stay' ) ) );

		$blank = wp_insert_term( 'Initial blank', 'pwml_integrated_topic' );
		self::assertNotWPError( $blank );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates pre-existing blank term slug.
		$wpdb->update( $wpdb->terms, array( 'slug' => '' ), array( 'term_id' => $blank['term_id'] ) );
		clean_term_cache( $blank['term_id'], 'pwml_integrated_topic' );
		self::assertNotWPError( wp_update_term( $blank['term_id'], 'pwml_integrated_topic', array( 'name' => '[de]Aktualisiert[/de][en]Updated[/en]' ) ) );
		self::assertSame( 'updated', WP_Term::get_instance( $blank['term_id'], 'pwml_integrated_topic' )->slug );

		$existing = wp_insert_term( '[de]Bestehend[/de][en]Existing[/en]', 'pwml_integrated_topic', array( 'slug' => 'keep-existing' ) );
		self::assertNotWPError( $existing );
		self::assertNotWPError( wp_update_term( $existing['term_id'], 'pwml_integrated_topic', array( 'name' => '[de]Geändert[/de][en]Changed[/en]' ) ) );
		self::assertSame( 'keep-existing', WP_Term::get_instance( $existing['term_id'], 'pwml_integrated_topic' )->slug );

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
		self::assertSame( 'explicit-update', WP_Term::get_instance( $existing['term_id'], 'pwml_integrated_topic' )->slug );
	}

	private function make_post( string $type, string $status, string $title, string $slug = '' ): int {
		$args = array(
			'post_type'   => $type,
			'post_status' => $status,
			'post_title'  => $title,
		);
		if ( '' !== $slug ) {
			$args['post_name'] = $slug;
		}
		return self::factory()->post->create( $args );
	}
}
