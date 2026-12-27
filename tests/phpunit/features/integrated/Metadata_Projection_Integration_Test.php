<?php
/**
 * Integrated metadata projection integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

final class Metadata_Projection_Integration_Test extends WP_UnitTestCase {

	private const REST_META_KEY = 'pwmlang_integrated_rest_meta';

	private Metadata_Projector $projector;

	private Scoped_Context $context;

	/** @var array<int,array{hook:string,function:callable,priority:int,accepted_args:int}> */
	private array $removed_projectors = array();

	public function set_up(): void {
		parent::set_up();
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
					'post'       => 'integrated',
					'attachment' => 'integrated',
					'page'       => 'linked',
				),
				'taxonomy_modes'   => array(
					'category' => 'integrated',
					'post_tag' => 'linked',
				),
			),
			false
		);
		wp_cache_flush();
		set_current_screen( 'front' );

		$this->remove_registered_projectors();
		$this->context   = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$languages       = Test_Service_Factory::languages();
		$this->projector = new Metadata_Projector(
			Test_Service_Factory::modes(),
			$languages->catalog,
			$this->context,
			new Language_Tag_Parser(),
			new Projection_Context()
		);
		add_filter( 'get_post_metadata', array( $this->projector, 'project_post_metadata' ), 1, 5 );
		add_filter( 'get_term_metadata', array( $this->projector, 'project_term_metadata' ), 1, 5 );
	}

	public function tear_down(): void {
		remove_filter( 'get_post_metadata', array( $this->projector, 'project_post_metadata' ), 1 );
		remove_filter( 'get_term_metadata', array( $this->projector, 'project_term_metadata' ), 1 );
		foreach ( $this->removed_projectors as $callback ) {
			add_filter(
				$callback['hook'],
				$callback['function'],
				$callback['priority'],
				$callback['accepted_args']
			);
		}
		unregister_meta_key( 'post', self::REST_META_KEY, 'post' );
		unregister_meta_key( 'post', self::REST_META_KEY, 'attachment' );
		unregister_meta_key( 'term', self::REST_META_KEY, 'category' );
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_projects_post_term_and_attachment_metadata_with_core_shapes(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );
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

		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		add_term_meta( $term->term_id, 'label', '[de]Kategorie[/de][en]Category[/en]' );

		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', '[de]Alternativtext[/de][en]Alt text[/en]' );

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
		self::assertSame( '', get_post_meta( $post_id, 'missing', true ) );
		self::assertSame( array(), get_post_meta( $post_id, 'missing', false ) );
	}

	public function test_deliberately_serialized_strings_keep_their_wrapper_in_every_core_shape(): void {
		$post_id    = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$serialized = $this->serialized( '[de]Deutsch[/de][en]English[/en]' );
		add_post_meta( $post_id, 'serialized_single', $serialized );
		add_post_meta( $post_id, 'serialized_multiple', $serialized );
		add_post_meta( $post_id, 'serialized_multiple', $serialized );

		$single   = get_post_meta( $post_id, 'serialized_single', true );
		$multiple = get_post_meta( $post_id, 'serialized_multiple', false );
		$all      = get_post_meta( $post_id );

		self::assertSame( $this->serialized( 'Deutsch' ), $single );
		self::assertSame( array( $this->serialized( 'Deutsch' ), $this->serialized( 'Deutsch' ) ), $multiple );
		self::assertSame( $this->serialized( $this->serialized( 'Deutsch' ) ), $all['serialized_single'][0] );
		self::assertSame( $this->serialized( $this->serialized( 'Deutsch' ) ), $all['serialized_multiple'][0] );
		self::assertSame( $this->serialized( $this->serialized( 'Deutsch' ) ), $all['serialized_multiple'][1] );
	}

	public function test_get_term_callback_may_read_projected_meta_without_recursive_owner_detection(): void {
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		add_term_meta( $term->term_id, 'label', '[de]Kategorie[/de][en]Category[/en]' );
		get_term_meta( $term->term_id );
		$cache_before = wp_cache_get( $term->term_id, 'term_meta' );
		$calls        = 0;
		$observed     = array();

		$callback = static function ( WP_Term $filtered ) use ( &$calls, &$observed ): WP_Term {
			++$calls;
			if ( 2 < $calls ) {
				throw new RuntimeException( 'Recursive term owner detection.' );
			}
			$observed[] = get_term_meta( $filtered->term_id, 'label', true );

			return $filtered;
		};
		add_filter( 'get_term', $callback, 20, 1 );
		try {
			$result = get_term( $term->term_id, 'category' );
		} finally {
			remove_filter( 'get_term', $callback, 20 );
		}

		self::assertInstanceOf( WP_Term::class, $result );
		self::assertSame( 1, $calls );
		self::assertSame( array( 'Kategorie' ), $observed );
		self::assertSame( $cache_before, wp_cache_get( $term->term_id, 'term_meta' ) );
		self::assertSame( '[de]Kategorie[/de][en]Category[/en]', $cache_before['label'][0] );
	}

	public function test_all_meta_projection_preserves_multiplicity_serialization_cache_and_query_budget(): void {
		global $wpdb;

		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );
		add_post_meta(
			$post_id,
			'nested',
			array( 'label' => '[de]Deutsch[/de][en]English[/en]' )
		);
		add_post_meta( $post_id, 'multiple', '[de]Eins[/de][en]One[/en]' );
		add_post_meta( $post_id, 'multiple', '[de]Zwei[/de][en]Two[/en]' );

		get_post_meta( $post_id, 'nested', true );
		$cache_before   = wp_cache_get( $post_id, 'post_meta' );
		$queries_before = $wpdb->num_queries;
		$all            = get_post_meta( $post_id );

		self::assertLessThanOrEqual(
			1,
			$wpdb->num_queries - $queries_before,
			'One authoritative mode lookup may run, but nested values must not create per-value queries.'
		);
		self::assertSame( $cache_before, wp_cache_get( $post_id, 'post_meta' ) );
		self::assertCount( 2, $all['multiple'] );
		self::assertSame( 'Eins', $all['multiple'][0] );
		self::assertSame(
			array( 'label' => 'Deutsch' ),
			maybe_unserialize( $all['nested'][0] )
		);
	}

	public function test_admin_linked_and_off_owners_remain_raw(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		add_post_meta( $post_id, 'label', '[de]Deutsch[/de][en]English[/en]' );
		add_post_meta( $page_id, 'label', '[de]Deutsch[/de][en]English[/en]' );

		self::assertSame( '[de]Deutsch[/de][en]English[/en]', get_post_meta( $page_id, 'label', true ) );

		set_current_screen( 'edit-post' );
		self::assertSame( '[de]Deutsch[/de][en]English[/en]', get_post_meta( $post_id, 'label', true ) );
	}

	public function test_public_persistence_hooks_observe_raw_metadata_and_storage_remains_raw(): void {
		$post_id        = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment_id  = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$term           = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$raw_post       = '[de]Beitrag[/de][en]Post[/en]';
		$raw_term       = '[de]Begriff[/de][en]Term[/en]';
		$raw_attachment = '[de]Anhang[/de][en]Attachment[/en]';
		update_post_meta( $post_id, 'persisted', $raw_post );
		update_term_meta( $term->term_id, 'persisted', $raw_term );
		update_post_meta( $attachment_id, 'persisted', $raw_attachment );
		$observed = array();

		$post_observer = static function ( int $saved_id ) use ( $post_id, $raw_post, &$observed ): void {
			if ( $post_id === $saved_id ) {
				$observed['post'] = get_post_meta( $saved_id, 'persisted', true );
			}
		};
		$attachment_observer = static function ( int $saved_id ) use ( $attachment_id, $raw_attachment, &$observed ): void {
			if ( $attachment_id === $saved_id ) {
				$observed['attachment'] = get_post_meta( $saved_id, 'persisted', true );
			}
		};
		$term_observer = static function ( int $term_id ) use ( $term, $raw_term, &$observed ): void {
			if ( $term->term_id === $term_id ) {
				$observed['term'] = get_term_meta( $term_id, 'persisted', true );
			}
		};
		add_action( 'save_post_post', $post_observer );
		add_action( 'edit_attachment', $attachment_observer );
		add_action( 'edited_category', $term_observer );
		try {
			wp_update_post( array( 'ID' => $post_id, 'post_title' => 'Persistence probe' ) );
			wp_update_post( array( 'ID' => $attachment_id, 'post_title' => 'Attachment persistence probe' ) );
			wp_update_term( $term->term_id, 'category', array( 'description' => 'Persistence probe' ) );
		} finally {
			remove_action( 'save_post_post', $post_observer );
			remove_action( 'edit_attachment', $attachment_observer );
			remove_action( 'edited_category', $term_observer );
		}

		self::assertSame(
			array(
				'post'       => $raw_post,
				'attachment' => $raw_attachment,
				'term'       => $raw_term,
			),
			$observed
		);
		self::assertSame( 'Beitrag', get_post_meta( $post_id, 'persisted', true ) );
		self::assertSame( 'Anhang', get_post_meta( $attachment_id, 'persisted', true ) );
		self::assertSame( 'Begriff', get_term_meta( $term->term_id, 'persisted', true ) );
		set_current_screen( 'edit-post' );
		self::assertSame( $raw_post, get_post_meta( $post_id, 'persisted', true ) );
		self::assertSame( $raw_attachment, get_post_meta( $attachment_id, 'persisted', true ) );
		self::assertSame( $raw_term, get_term_meta( $term->term_id, 'persisted', true ) );
		set_current_screen( 'front' );
	}

	public function test_all_language_scope_returns_raw_post_term_and_attachment_metadata(): void {
		$post_id       = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$term          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$raw           = '[de]Deutsch[/de][en]English[/en]';
		update_post_meta( $post_id, 'all_languages', $raw );
		update_post_meta( $attachment_id, 'all_languages', $raw );
		update_term_meta( $term->term_id, 'all_languages', $raw );

		$values = $this->context->with_all_languages(
			static fn(): array => array(
				get_post_meta( $post_id, 'all_languages', true ),
				get_post_meta( $attachment_id, 'all_languages', true ),
				get_term_meta( $term->term_id, 'all_languages', true ),
			)
		);

		self::assertSame( array( $raw, $raw, $raw ), $values );
	}

	public function test_native_rest_contexts_keep_post_term_and_attachment_metadata_raw(): void {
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

		$post_id       = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish' ) );
		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
		$term          = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$raw           = '[de]Roh[/de][en]Raw[/en]';
		update_post_meta( $post_id, self::REST_META_KEY, $raw );
		update_post_meta( $attachment_id, self::REST_META_KEY, $raw );
		update_term_meta( $term->term_id, self::REST_META_KEY, $raw );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$routes = array(
			'post'       => '/wp/v2/posts/' . $post_id,
			'term'       => '/wp/v2/categories/' . $term->term_id,
			'attachment' => '/wp/v2/media/' . $attachment_id,
		);
		foreach ( $routes as $kind => $route ) {
			foreach ( array( 'view', 'embed', 'edit' ) as $context ) {
				$request = new WP_REST_Request( 'GET', $route );
				$request->set_param( 'context', $context );
				$response = rest_do_request( $request );
				self::assertSame( 200, $response->get_status(), $kind . ':' . $context );
				$data = $response->get_data();
				if ( 'embed' === $context ) {
					self::assertArrayNotHasKey( 'meta', $data, $kind . ':embed follows native REST field contexts.' );
					continue;
				}
				self::assertSame( $raw, $data['meta'][ self::REST_META_KEY ] ?? null, $kind . ':' . $context );
			}
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function language( string $code, int $position, bool $active = true ): array {
		return array(
			'code'        => $code,
			'locale'      => 'de' === $code ? 'de_DE' : 'en_US',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		);
	}

	private function serialized( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The test deliberately verifies a serialized-string metadata contract.
		return serialize( $value );
	}

	private function remove_registered_projectors(): void {
		global $wp_filter;

		foreach ( array( 'get_post_metadata', 'get_term_metadata' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if ( is_array( $function ) && $function[0] instanceof Metadata_Projector ) {
						$this->removed_projectors[] = array(
							'hook'          => $hook,
							'function'      => $function,
							'priority'      => $priority,
							'accepted_args' => (int) ( $callback['accepted_args'] ?? 1 ),
						);
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}
}
