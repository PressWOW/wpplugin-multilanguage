<?php
/**
 * Integrated frontend field projection.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Bootstrap\Runtime_Module;
use PressWOW\MultiLanguage\Bootstrap\Service_Group;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

final class Frontend_Field_Projection_Integration_Test extends WP_UnitTestCase {

	private const TITLE = '[de]Deutscher Titel[/de][en]English title[/en]';

	private Frontend_Field_Projector $projector;

	private Scoped_Context $scoped_context;

	private int $post_id;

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
				),
				'default_language' => 'en',
				'post_type_modes'  => array(
					'post' => 'integrated',
					'page' => 'linked',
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
		register_post_type( 'pwmlang_off', array( 'public' => true ) );

		$languages = Test_Service_Factory::languages();
		$modes     = Test_Service_Factory::modes();
		$this->remove_registered_projectors();
		$this->scoped_context = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->projector      = new Frontend_Field_Projector(
			$modes,
			$languages->catalog,
			$this->scoped_context,
			new Language_Tag_Parser(),
			new Projection_Context()
		);
		$this->projector->register_hooks();
		$this->post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => self::TITLE,
				'post_content' => '[de]<!-- wp:paragraph --><p>Deutscher Block [sample]</p><!-- /wp:paragraph -->[/de][en]English body[/en]',
				'post_excerpt' => '[de]Deutscher Auszug[/de][en]English excerpt[/en]',
			)
		);
		$GLOBALS['post'] = get_post( $this->post_id );
	}

	public function tear_down(): void {
		remove_filter( 'the_title', array( $this->projector, 'project_title' ), 8 );
		remove_filter( 'the_content', array( $this->projector, 'project_content' ), 8 );
		remove_filter( 'get_the_excerpt', array( $this->projector, 'project_excerpt' ), 8 );
		remove_filter( 'get_the_excerpt', array( $this->projector, 'trim_excerpt' ), 10 );
		remove_filter( 'wp_get_attachment_caption', array( $this->projector, 'project_attachment_caption' ), 8 );
		remove_filter( 'get_term', array( $this->projector, 'project_term' ), 8 );
		foreach ( $this->removed_projectors as $callback ) {
			add_filter(
				$callback['hook'],
				$callback['function'],
				$callback['priority'],
				$callback['accepted_args']
			);
		}
		remove_shortcode( 'sample' );
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		unset( $GLOBALS['post'] );
		unregister_post_type( 'pwmlang_off' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_projects_integrated_post_fields_before_blocks_and_shortcodes(): void {
		add_shortcode(
			'sample',
			static fn(): string => '<strong>shortcode output</strong>'
		);

		self::assertSame( 'Deutscher Titel', get_the_title( $this->post_id ) );
		self::assertSame( 'Deutscher Auszug', get_the_excerpt( $this->post_id ) );

		$content = apply_filters( 'the_content', get_post( $this->post_id )->post_content );
		self::assertStringContainsString( 'class="wp-block-paragraph"', $content );
		self::assertStringContainsString( 'Deutscher Block <strong>shortcode output</strong>', $content );
		self::assertStringNotContainsString( '[de]', $content );
		self::assertStringNotContainsString( 'English body', $content );
	}

	public function test_uses_default_then_configured_order_when_the_current_segment_is_missing(): void {
		$this->scoped_context->replace( new Language_Context( 'fr', false, 'test' ) );
		self::assertSame(
			'English',
			$this->projector->project_title( '[de]Deutsch[/de][en]English[/en]', $this->post_id )
		);

		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'de' => $this->language( 'de', 0 ),
					'en' => $this->language( 'en', 1 ),
				),
				'default_language' => '',
				'post_type_modes'  => array( 'post' => 'integrated' ),
				'taxonomy_modes'   => array(),
			),
			false
		);
		wp_cache_flush();

		self::assertSame(
			'Deutsch',
			$this->projector->project_title( '[de]Deutsch[/de][en]English[/en]', $this->post_id )
		);
	}

	public function test_leaves_linked_and_off_post_types_raw(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => self::TITLE,
			)
		);
		$off_id  = self::factory()->post->create(
			array(
				'post_type'  => 'pwmlang_off',
				'post_title' => self::TITLE,
			)
		);

		self::assertSame( self::TITLE, get_the_title( $page_id ) );
		self::assertSame( self::TITLE, get_the_title( $off_id ) );
	}

	public function test_generated_excerpts_use_the_passed_post_when_the_global_owner_differs(): void {
		$global_integrated = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Global Deutsch[/de][en]Global English[/en]',
			)
		);
		$integrated        = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Ziel Deutsch[/de][en]Target English[/en]',
				'post_excerpt' => '',
			)
		);
		$linked            = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'page',
				'post_content' => '[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
				'post_excerpt' => '',
			)
		);
		$off               = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'pwmlang_off',
				'post_content' => '[de]Aus Deutsch[/de][en]Off English[/en]',
				'post_excerpt' => '',
			)
		);
		$GLOBALS['post']   = $linked;
		self::assertSame( 'Ziel Deutsch', get_the_excerpt( $integrated ) );
		$GLOBALS['post'] = $global_integrated;
		self::assertSame(
			'[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
			get_the_excerpt( $linked )
		);
		self::assertSame(
			'[de]Aus Deutsch[/de][en]Off English[/en]',
			get_the_excerpt( $off )
		);
	}

	public function test_projects_cloned_integrated_terms_without_mutating_cached_raw_terms(): void {
		$integrated = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'name'        => '[de]Nachrichten[/de][en]News[/en]',
				'description' => '[de]Deutsche Beschreibung[/de][en]English description[/en]',
			)
		);
		$linked     = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'post_tag',
				'name'     => '[de]Thema[/de][en]Topic[/en]',
			)
		);
		$cached     = WP_Term::get_instance( $integrated->term_id, 'category' );

		$projected = get_term( $integrated->term_id, 'category' );

		self::assertInstanceOf( WP_Term::class, $projected );
		self::assertNotSame( $cached, $projected );
		self::assertSame( 'Nachrichten', $projected->name );
		self::assertSame( 'Deutsche Beschreibung', $projected->description );
		self::assertSame( '[de]Nachrichten[/de][en]News[/en]', $cached->name );
		self::assertSame( '[de]Deutsche Beschreibung[/de][en]English description[/en]', $cached->description );
		self::assertSame( '[de]Thema[/de][en]Topic[/en]', get_term( $linked->term_id, 'post_tag' )->name );
	}

	public function test_admin_keeps_all_integrated_core_fields_raw(): void {
		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );

		set_current_screen( 'edit-post' );
		$this->assert_raw_fields( $post, $term );
	}

	public function test_validation_and_persistence_callbacks_keep_all_integrated_core_fields_raw(): void {
		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );

		$observed   = array();
		$validation = function ( array $data ) use ( $post, $term, &$observed ): array {
			$this->assert_raw_fields( $post, $term );
			$observed[] = 'validation';

			return $data;
		};
		add_filter( 'wp_insert_post_data', $validation );
		apply_filters( 'wp_insert_post_data', array(), array(), array(), false );
		remove_filter( 'wp_insert_post_data', $validation );

		$persistence = function () use ( $post, $term, &$observed ): void {
			$this->assert_raw_fields( $post, $term );
			$observed[] = 'persistence';
		};
		add_action( 'save_post', $persistence );
		do_action( 'save_post', $this->post_id, $post, true );
		remove_action( 'save_post', $persistence );

		self::assertSame( array( 'validation', 'persistence' ), $observed );
	}

	public function test_insert_lifecycle_callbacks_keep_all_integrated_core_fields_raw(): void {
		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );

		$observed         = array();
		$after_post_write = function () use ( $post, $term, &$observed ): void {
			if ( in_array( 'post', $observed, true ) ) {
				return;
			}
			$observed[] = 'post';
			$this->assert_raw_fields( $post, $term );
		};
		add_action( 'wp_after_insert_post', $after_post_write );
		do_action( 'wp_after_insert_post', $post->ID, $post, true, null );
		remove_action( 'wp_after_insert_post', $after_post_write );

		$before_term_write = function ( string $name ) use ( $post, $term, &$observed ): string {
			$this->assert_raw_fields( $post, $term );
			$observed[] = 'term';

			return $name;
		};
		add_filter( 'pre_insert_term', $before_term_write );
		apply_filters( 'pre_insert_term', 'Candidate', 'category', array() );
		remove_filter( 'pre_insert_term', $before_term_write );

		self::assertSame( array( 'post', 'term' ), $observed );
	}

	public function test_feed_and_frontend_preview_contexts_are_projected(): void {
		global $wp_query;

		$wp_query             = new WP_Query();
		$wp_query->is_feed    = true;
		$wp_query->is_preview = false;
		self::assertSame( 'Deutscher Titel', get_the_title( $this->post_id ) );

		$wp_query->is_feed    = false;
		$wp_query->is_preview = true;
		self::assertSame( 'Deutscher Titel', get_the_title( $this->post_id ) );
	}

	public function test_every_rest_context_keeps_all_integrated_core_fields_raw(): void {
		global $wp_query;

		$post         = get_post( $this->post_id );
		$term         = $this->raw_integrated_term();
		$old_wp_query = $wp_query;
		self::assertInstanceOf( WP_Post::class, $post );

		try {
			$wp_query = new WP_Query();
			$wp_query->set( 'rest_route', '/wp/v2/posts/' . $post->ID );
			foreach ( array( 'view', 'embed', 'edit' ) as $rest_context ) {
				$wp_query->set( 'context', $rest_context );
				$this->assert_raw_fields( $post, $term );
			}
		} finally {
			$wp_query = $old_wp_query;
		}
	}

	public function test_internal_rest_dispatch_keeps_post_term_and_metadata_raw(): void {
		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );
		update_post_meta( $post->ID, 'integrated_label', '[de]Metadaten[/de][en]Metadata[/en]' );
		update_term_meta( $term->term_id, 'integrated_label', '[de]Kategorie[/de][en]Category[/en]' );
		$attachment_id                             = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$settings                                  = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['attachment'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', '[de]Alternativ[/de][en]Alternative[/en]' );
		$route = '/pwmlang-test/v1/internal-projection';

		add_action(
			'rest_api_init',
			static function () use ( $post, $term, $attachment_id ): void {
				register_rest_route(
					'pwmlang-test/v1',
					'/internal-projection',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => static function () use ( $post, $term, $attachment_id ): array {
							$projected_term = get_term( $term->term_id, $term->taxonomy );

							return array(
								'title'           => get_the_title( $post ),
								'content'         => $post->post_content,
								'excerpt'         => get_the_excerpt( $post ),
								'term_name'       => $projected_term instanceof WP_Term ? $projected_term->name : '',
								'term_desc'       => $projected_term instanceof WP_Term ? $projected_term->description : '',
								'post_meta'       => get_post_meta( $post->ID, 'integrated_label', true ),
								'term_meta'       => get_term_meta( $term->term_id, 'integrated_label', true ),
								'attachment_meta' => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
							);
						},
					)
				);
			}
		);
		do_action( 'rest_api_init' );

		$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
		$data     = $response->get_data();

		self::assertSame( $post->post_title, $data['title'] );
		self::assertSame( $post->post_content, $data['content'] );
		self::assertSame( $post->post_excerpt, $data['excerpt'] );
		self::assertSame( $term->name, $data['term_name'] );
		self::assertSame( $term->description, $data['term_desc'] );
		self::assertSame( '[de]Metadaten[/de][en]Metadata[/en]', $data['post_meta'] );
		self::assertSame( '[de]Kategorie[/de][en]Category[/en]', $data['term_meta'] );
		self::assertSame( '[de]Alternativ[/de][en]Alternative[/en]', $data['attachment_meta'] );
	}

	public function test_all_language_scope_keeps_integrated_post_and_term_fields_raw(): void {
		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );

		$values = $this->scoped_context->with_all_languages(
			function () use ( $post, $term ): array {
				$projected_term = get_term( $term->term_id, $term->taxonomy );

				return array(
					get_the_title( $post ),
					$this->projector->project_content( $post->post_content ),
					get_the_excerpt( $post ),
					$projected_term instanceof WP_Term ? $projected_term->name : '',
					$projected_term instanceof WP_Term ? $projected_term->description : '',
				);
			}
		);

		self::assertSame(
			array( $post->post_title, $post->post_content, $post->post_excerpt, $term->name, $term->description ),
			$values
		);
	}

	public function test_empty_unparsed_rest_route_query_parameter_remains_frontend(): void {
		global $wp_query;

		$old_wp_query = $wp_query;
		$old_get      = $_GET;

		try {
			$wp_query = null;
			self::assertTrue( ( new Projection_Context() )->is_frontend() );

			$wp_query = new WP_Query();
			$_GET     = array( 'rest_route' => '' );

			self::assertTrue( ( new Projection_Context() )->is_frontend() );
			self::assertSame( 'Deutscher Titel', get_the_title( $this->post_id ) );
		} finally {
			$wp_query = $old_wp_query;
			$_GET     = $old_get;
		}
	}

	public function test_cli_and_cron_workers_keep_all_integrated_core_fields_raw(): void {
		global $wpdb;

		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		self::assertInstanceOf( WP_Post::class, $post );
		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['attachment'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		update_post_meta( $post->ID, 'integrated_worker_meta', '[de]Beitrag[/de][en]Post[/en]' );
		update_term_meta( $term->term_id, 'integrated_worker_meta', '[de]Begriff[/de][en]Term[/en]' );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', '[de]Anhang[/de][en]Attachment[/en]' );
		wp_cache_flush();

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			foreach ( array( 'cli', 'cron' ) as $runtime ) {
				$result = $this->run_projection_context_worker( $runtime, $post, $term, $attachment_id );
				self::assertFalse( $result['is_frontend'], $runtime . ' was treated as frontend.' );
				self::assertSame( $post->post_title, $result['title'] );
				self::assertSame( $post->post_content, $result['content'] );
				self::assertSame( $post->post_excerpt, $result['excerpt'] );
				self::assertSame( $term->name, $result['term_name'] );
				self::assertSame( $term->description, $result['term_description'] );
				self::assertSame( '[de]Beitrag[/de][en]Post[/en]', $result['post_meta'] );
				self::assertSame( '[de]Begriff[/de][en]Term[/en]', $result['term_meta'] );
				self::assertSame( '[de]Anhang[/de][en]Attachment[/en]', $result['attachment_meta'] );
			}
		} finally {
			wp_delete_post( $post->ID, true );
			wp_delete_post( $attachment_id, true );
			wp_delete_term( $term->term_id, $term->taxonomy );
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush();
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_nested_generated_excerpts_restore_the_owner_without_double_projection(): void {
		$outer           = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Aussen Deutsch[/de][en]Outer English[/en]',
				'post_excerpt' => '',
			)
		);
		$inner           = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Innen Deutsch[/de][en]Inner English[/en]',
				'post_excerpt' => '',
			)
		);
		$linked          = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'page',
				'post_content' => '[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
				'post_excerpt' => '',
			)
		);
		$GLOBALS['post'] = $linked;
		$inner_excerpt   = '';
		$inside_nested   = false;
		$nested          = static function ( string $content ) use ( $inner, &$inner_excerpt, &$inside_nested ): string {
			if ( ! $inside_nested && str_contains( $content, 'Aussen Deutsch' ) ) {
				$inside_nested = true;
				$inner_excerpt = get_the_excerpt( $inner );
				$inside_nested = false;
			}

			return $content;
		};
		add_filter( 'the_content', $nested, 9 );
		$first  = get_the_excerpt( $outer );
		$second = get_the_excerpt( $outer );
		remove_filter( 'the_content', $nested, 9 );

		self::assertSame( 'Aussen Deutsch', $first );
		self::assertSame( $first, $second );
		self::assertSame( 'Innen Deutsch', $inner_excerpt );
		self::assertSame(
			'[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
			get_the_excerpt( $linked )
		);
	}

	public function test_projects_integrated_attachment_captions_on_frontend_only(): void {
		$raw_caption   = '[de]Deutsche Bildunterschrift[/de][en]English caption[/en]';
		$attachment_id = self::factory()->post->create(
			array(
				'post_type'    => 'attachment',
				'post_status'  => 'inherit',
				'post_excerpt' => $raw_caption,
			)
		);

		// Attachment is off by default: caption stays raw.
		self::assertSame( $raw_caption, wp_get_attachment_caption( $attachment_id ) );

		// Enable integrated mode for attachments: frontend projects caption.
		$settings                                  = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['attachment'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		self::assertSame( 'Deutsche Bildunterschrift', wp_get_attachment_caption( $attachment_id ) );

		// Admin and all-language scopes keep the caption raw.
		$all_caption = $this->scoped_context->with_all_languages(
			static fn(): string|false => wp_get_attachment_caption( $attachment_id )
		);
		self::assertSame( $raw_caption, $all_caption );
		set_current_screen( 'upload' );
		self::assertSame( $raw_caption, wp_get_attachment_caption( $attachment_id ) );
		set_current_screen( 'front' );

		// Linked attachments stay raw.
		$settings['post_type_modes']['attachment'] = 'linked';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		self::assertSame( $raw_caption, wp_get_attachment_caption( $attachment_id ) );
	}

	public function test_generated_excerpt_exception_does_not_leak_owner_into_the_next_post(): void {
		$throwing          = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Fehler Deutsch[/de][en]Failure English[/en]',
				'post_excerpt' => '',
			)
		);
		$global_integrated = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Global Deutsch[/de][en]Global English[/en]',
			)
		);
		$linked            = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'page',
				'post_content' => '[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
				'post_excerpt' => '',
			)
		);
		$GLOBALS['post']   = $global_integrated;
		$throw             = static function ( string $content ): string {
			if ( str_contains( $content, 'Fehler Deutsch' ) ) {
				throw new RuntimeException( 'Generated excerpt failure.' );
			}

			return $content;
		};
		add_filter( 'the_content', $throw, 9 );
		try {
			get_the_excerpt( $throwing );
			self::fail( 'The generated excerpt callback should throw.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Generated excerpt failure.', $exception->getMessage() );
		} finally {
			remove_filter( 'the_content', $throw, 9 );
		}

		$GLOBALS['post'] = $linked;
		self::assertStringContainsString(
			$linked->post_content,
			apply_filters( 'the_content', $linked->post_content )
		);
		self::assertSame(
			'[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
			get_the_excerpt( $linked )
		);
	}

	public function test_direct_empty_excerpt_projection_does_not_leave_an_owner_scope(): void {
		$integrated      = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'post',
				'post_content' => '[de]Ziel Deutsch[/de][en]Target English[/en]',
				'post_excerpt' => '',
			)
		);
		$linked          = self::factory()->post->create_and_get(
			array(
				'post_type'    => 'page',
				'post_content' => '[de]Verknüpft Deutsch[/de][en]Linked English[/en]',
			)
		);
		$GLOBALS['post'] = $linked;

		self::assertSame( '', $this->projector->project_excerpt( '', $integrated ) );
		self::assertSame(
			$linked->post_content,
			$this->projector->project_content( $linked->post_content )
		);
	}

	public function test_integrated_factory_exposes_only_typed_integrated_services(): void {
		global $wpdb;

		$runtime           = ( new Runtime_Module() )->compose( $wpdb );
		$frontend_services = array();
		foreach ( $runtime->service_groups as $group ) {
			if ( Service_Group::FRONTEND === $group->audience ) {
				$frontend_services = array_merge( $frontend_services, $group->services() );
			}
			foreach ( $group->services() as $service ) {
				self::assertInstanceOf( Hookable::class, $service );
			}
		}

		self::assertNotEmpty( $frontend_services );
		self::assertContains(
			Frontend_Field_Projector::class,
			array_map( 'get_class', $frontend_services )
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'de' === $code ? 'de_DE' : 'en_US',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	private function raw_integrated_term(): WP_Term {
		$result = wp_insert_term(
			'[de]Nachrichten[/de][en]News[/en]',
			'category',
			array(
				'description' => '[de]Deutsche Beschreibung[/de][en]English description[/en]',
				'slug'        => 'projection-context-' . wp_generate_uuid4(),
			)
		);
		self::assertIsArray( $result );
		$term = WP_Term::get_instance( (int) $result['term_id'], 'category' );
		self::assertInstanceOf( WP_Term::class, $term );

		return $term;
	}

	private function assert_raw_fields( WP_Post $post, WP_Term $term ): void {
		self::assertFalse( ( new Projection_Context() )->is_frontend() );
		self::assertSame( $post->post_title, $this->projector->project_title( $post->post_title, $post->ID ) );
		self::assertSame( $post->post_content, $this->projector->project_content( $post->post_content, $post->ID ) );
		self::assertSame( $post->post_excerpt, $this->projector->project_excerpt( $post->post_excerpt, $post ) );
		self::assertSame( $term, $this->projector->project_term( $term, $term->taxonomy ) );
	}

	/**
	 * @return array{is_frontend:bool,title:string,content:string,excerpt:string,term_name:string,term_description:string,post_meta:string,term_meta:string,attachment_meta:string}
	 */
	private function run_projection_context_worker( string $runtime, WP_Post $post, WP_Term $term, int $attachment_id ): array {
		global $wpdb;

		$command = pwmlang_php_worker_command(
			dirname( __DIR__, 3 ) . '/helpers/integrated-projection-context-worker.php',
			array(
				ABSPATH,
				dirname( __DIR__, 4 ),
				DB_HOST,
				DB_USER,
				DB_PASSWORD,
				DB_NAME,
				$wpdb->prefix,
				$runtime,
				(string) $post->ID,
				(string) $term->term_id,
				(string) $attachment_id,
			)
		);
		$pipes   = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Required bounded integration-test worker.
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe, not a WordPress-managed file.
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] );
		$error  = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe, not a WordPress-managed file.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe, not a WordPress-managed file.
		fclose( $pipes[2] );
		$status = proc_close( $process );

		self::assertSame( 0, $status, $error );
		self::assertIsString( $output );
		$result = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );

		return $result;
	}

	/**
	 * Remove the plugin-composed projector before registering the test-local context.
	 */
	private function remove_registered_projectors(): void {
		global $wp_filter;

		foreach ( array( 'the_title', 'the_content', 'get_the_excerpt', 'wp_get_attachment_caption', 'get_term' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;
					if (
						is_array( $function )
						&& $function[0] instanceof Frontend_Field_Projector
					) {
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
