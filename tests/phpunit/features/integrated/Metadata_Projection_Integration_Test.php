<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

require_once __DIR__ . '/Integrated_Projection_Test_Case.php';

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

final class Metadata_Projection_Integration_Test extends Integrated_Projection_Test_Case {

	use After_Commit_Assertion_Trait;

	private const REST_META_KEY = 'pwmlang_integrated_rest_meta';
	private Metadata_Projector $projector;
	private Scoped_Context $context;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages(
			array( self::language( 'en', position: 0 ), self::language( 'de', position: 1 ), self::language( 'fr', position: 2, active: false ) ),
			default: 'en',
			post_type_modes: array(
				'post'       => 'integrated',
				'attachment' => 'integrated',
				'page'       => 'linked',
			),
			taxonomy_modes: array(
				'category' => 'integrated',
				'post_tag' => 'linked',
			)
		);
		wp_cache_flush();
		set_current_screen( 'front' );

		$this->remove_registered_projectors( Metadata_Projector::class, array( 'get_post_metadata', 'get_term_metadata' ) );
		$this->context   = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->projector = new Metadata_Projector( Test_Service_Factory::modes(), Test_Service_Factory::languages()->catalog, $this->context, new Language_Tag_Parser(), new Projection_Context() );
		add_filter( 'get_post_metadata', array( $this->projector, 'project_post_metadata' ), 1, 5 );
		add_filter( 'get_term_metadata', array( $this->projector, 'project_term_metadata' ), 1, 5 );
	}

	public function tear_down(): void {
		remove_filter( 'get_post_metadata', array( $this->projector, 'project_post_metadata' ), 1 );
		remove_filter( 'get_term_metadata', array( $this->projector, 'project_term_metadata' ), 1 );
		unregister_meta_key( 'post', self::REST_META_KEY, 'post' );
		unregister_meta_key( 'post', self::REST_META_KEY, 'attachment' );
		unregister_meta_key( 'term', self::REST_META_KEY, 'category' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_projects_core_nested_serialized_and_budgeted_metadata_safely(): void {
		global $wpdb;

		list( $post_id, $attachment_id, $term ) = $this->triple();
		add_post_meta( $post_id, 'scalar', '[de]Hallo[/de][en]Hello[/en]' );
		add_post_meta(
			$post_id,
			'nested',
			array(
				'label' => '[de]Verschachtelt[/de][en]Nested[/en]',
				'list'  => array( '[de]Eins[/de][en]One[/en]', 7, false, null ),
			)
		);
		add_post_meta( $post_id, 'multiple', '[de]Erste[/de][en]First[/en]' );
		add_post_meta( $post_id, 'multiple', '[de]Zweite[/de][en]Second[/en]' );
		add_post_meta( $post_id, 'inactive_fallback', '[fr]Français[/fr]' );
		$object = (object) array( 'raw' => '[de]Objekt[/de][en]Object[/en]' );
		add_post_meta( $post_id, 'object', $object );
		add_term_meta( $term->term_id, 'label', '[de]Kategorie[/de][en]Category[/en]' );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', '[de]Alternativtext[/de][en]Alt text[/en]' );

		$serialized = $this->serialized( '[de]Deutsch[/de][en]English[/en]' );
		add_post_meta( $post_id, 'ser_one', $serialized );
		add_post_meta( $post_id, 'ser_many', $serialized );
		add_post_meta( $post_id, 'ser_many', $serialized );

		self::assertSame( 'Hallo', get_post_meta( $post_id, 'scalar', true ) );
		self::assertSame(
			array(
				'label' => 'Verschachtelt',
				'list'  => array( 'Eins', 7, false, null ),
			),
			get_post_meta( $post_id, 'nested', true )
		);
		self::assertSame( array( 'Erste', 'Zweite' ), get_post_meta( $post_id, 'multiple', false ) );
		self::assertSame( 'Français', get_post_meta( $post_id, 'inactive_fallback', true ) );
		self::assertEquals( $object, get_post_meta( $post_id, 'object', true ) );
		self::assertSame( 'Kategorie', get_term_meta( $term->term_id, 'label', true ) );
		self::assertSame( 'Alternativtext', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		self::assertSame( array( '', array() ), array( get_post_meta( $post_id, 'missing', true ), get_post_meta( $post_id, 'missing', false ) ) );

		$expected_ser = $this->serialized( 'Deutsch' );
		$expected_dbl = $this->serialized( $expected_ser );
		$post_cache   = wp_cache_get( $post_id, 'post_meta' );
		$q_before     = $wpdb->num_queries;
		$all          = get_post_meta( $post_id );
		self::assertLessThanOrEqual( 1, $wpdb->num_queries - $q_before, 'Nested values must not create per-value queries.' );
		self::assertSame( $post_cache, wp_cache_get( $post_id, 'post_meta' ) );
		self::assertSame( $expected_ser, get_post_meta( $post_id, 'ser_one', true ) );
		self::assertSame( array( $expected_ser, $expected_ser ), get_post_meta( $post_id, 'ser_many', false ) );
		self::assertSame( array( $expected_dbl, $expected_dbl, $expected_dbl ), array( $all['ser_one'][0], $all['ser_many'][0], $all['ser_many'][1] ) );
		self::assertCount( 2, $all['multiple'] );
		self::assertSame( 'Erste', $all['multiple'][0] );
		self::assertSame( 'Verschachtelt', maybe_unserialize( $all['nested'][0] )['label'] );

		get_term_meta( $term->term_id );
		$term_cache = wp_cache_get( $term->term_id, 'term_meta' );
		$calls      = 0;
		$observed   = array();
		$result     = $this->with_filter(
			'get_term',
			static function ( WP_Term $filtered ) use ( &$calls, &$observed ): WP_Term {
				++$calls;
				if ( 2 < $calls ) {
					throw new RuntimeException( 'Recursive term owner detection.' );
				}
				$observed[] = get_term_meta( $filtered->term_id, 'label', true );
				return $filtered;
			},
			static fn() => get_term( $term->term_id, 'category' ),
			20
		);
		self::assertInstanceOf( WP_Term::class, $result );
		self::assertSame( array( 1, array( 'Kategorie' ), '[de]Kategorie[/de][en]Category[/en]' ), array( $calls, $observed, $term_cache['label'][0] ) );
		self::assertSame( $term_cache, wp_cache_get( $term->term_id, 'term_meta' ) );
	}

	public function test_admin_linked_all_language_persistence_and_rest_keep_metadata_raw(): void {
		list( $post_id, $attachment_id, $term ) = $this->triple();
		$page_id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$raw_post                               = '[de]Beitrag[/de][en]Post[/en]';
		$raw_term                               = '[de]Begriff[/de][en]Term[/en]';
		$raw_attachment                         = '[de]Anhang[/de][en]Attachment[/en]';
		update_post_meta( $page_id, 'persisted', $raw_post );
		update_post_meta( $post_id, 'persisted', $raw_post );
		update_term_meta( $term->term_id, 'persisted', $raw_term );
		update_post_meta( $attachment_id, 'persisted', $raw_attachment );

		self::assertSame( $raw_post, get_post_meta( $page_id, 'persisted', true ) );
		self::assertSame( array( $raw_post, $raw_attachment, $raw_term ), $this->context->with_all_languages( static fn(): array => array( get_post_meta( $post_id, 'persisted', true ), get_post_meta( $attachment_id, 'persisted', true ), get_term_meta( $term->term_id, 'persisted', true ) ) ) );

		$observed = array();
		$watch    = array(
			array( 'save_post_post', $post_id, 'post', 'post' ),
			array( 'edit_attachment', $attachment_id, 'attachment', 'post' ),
			array( 'edited_category', $term->term_id, 'term', 'term' ),
		);
		$cbs      = array();
		foreach ( $watch as $w ) {
			$cbs[ $w[0] ] = static function ( int $id ) use ( $w, &$observed ): void {
				if ( $w[1] === $id ) {
					$observed[ $w[2] ] = 'term' === $w[3] ? get_term_meta( $id, 'persisted', true ) : get_post_meta( $id, 'persisted', true );
				}
			};
			add_action( $w[0], $cbs[ $w[0] ] );
		}
		try {
			wp_update_post( array( 'ID' => $post_id ) + array( 'post_title' => 'Persistence probe' ) );
			wp_update_post( array( 'ID' => $attachment_id ) + array( 'post_title' => 'Attachment persistence probe' ) );
			wp_update_term( $term->term_id, 'category', array( 'description' => 'Persistence probe' ) );
		} finally {
			foreach ( $cbs as $hook => $cb ) {
				remove_action( $hook, $cb );
			}
		}
		self::assertSame( array( $raw_post, $raw_attachment, $raw_term ), array( $observed['post'] ?? null, $observed['attachment'] ?? null, $observed['term'] ?? null ) );
		self::assertSame( array( 'Beitrag', 'Anhang', 'Begriff' ), array( get_post_meta( $post_id, 'persisted', true ), get_post_meta( $attachment_id, 'persisted', true ), get_term_meta( $term->term_id, 'persisted', true ) ) );

		add_post_type_support( 'post', 'custom-fields' );
		add_post_type_support( 'attachment', 'custom-fields' );
		$schema = array(
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => array(
				'schema' => array(
					'type'    => 'string',
					'context' => array( 'view', 'embed', 'edit' ),
				),
			),
		);
		register_post_meta( 'post', self::REST_META_KEY, $schema );
		register_post_meta( 'attachment', self::REST_META_KEY, $schema );
		register_term_meta( 'category', self::REST_META_KEY, $schema );
		$raw = '[de]Roh[/de][en]Raw[/en]';
		update_post_meta( $post_id, self::REST_META_KEY, $raw );
		update_post_meta( $attachment_id, self::REST_META_KEY, $raw );
		update_term_meta( $term->term_id, self::REST_META_KEY, $raw );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( array( array( 'post', '/wp/v2/posts/' . $post_id ), array( 'term', '/wp/v2/categories/' . $term->term_id ), array( 'attachment', '/wp/v2/media/' . $attachment_id ) ) as $target ) {
			foreach ( array( 'view', 'embed', 'edit' ) as $context ) {
				$request = new WP_REST_Request( 'GET', $target[1] );
				$request->set_param( 'context', $context );
				$response = rest_do_request( $request );
				self::assertSame( 200, $response->get_status(), $target[0] . ':' . $context );
				$data = $response->get_data();
				if ( 'embed' === $context ) {
					self::assertArrayNotHasKey( 'meta', $data, $target[0] . ':embed follows native REST field contexts.' );
				} else {
					self::assertSame( $raw, $data['meta'][ self::REST_META_KEY ] ?? null, $target[0] . ':' . $context );
				}
			}
		}

		set_current_screen( 'edit-post' );
		self::assertSame( array( $raw_post, $raw_attachment, $raw_term ), array( get_post_meta( $post_id, 'persisted', true ), get_post_meta( $attachment_id, 'persisted', true ), get_term_meta( $term->term_id, 'persisted', true ) ) );
	}

	/** @return array{int, int, WP_Term} */
	private function triple(): array {
		$post_id       = self::factory()->post->create( array( 'post_type' => 'post' ) + array( 'post_status' => 'publish' ) );
		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) + array( 'post_status' => 'inherit' ) );
		$term          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term );
		return array( $post_id, $attachment_id, $term );
	}

	private function serialized( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verifies serialized-string metadata contract.
		return serialize( $value );
	}
}
