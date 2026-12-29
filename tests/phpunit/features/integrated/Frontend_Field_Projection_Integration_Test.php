<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

require_once __DIR__ . '/Integrated_Projection_Test_Case.php';

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

final class Frontend_Field_Projection_Integration_Test extends Integrated_Projection_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private const TITLE = '[de]Deutscher Titel[/de][en]English title[/en]';
	private Frontend_Field_Projector $projector;
	private Scoped_Context $scoped_context;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages(
			array( 'en', 'de' ),
			default: 'en',
			post_type_modes: array(
				'post' => 'integrated',
				'page' => 'linked',
			),
			taxonomy_modes: array(
				'category' => 'integrated',
				'post_tag' => 'linked',
			)
		);
		wp_cache_flush();
		set_current_screen( 'front' );
		register_post_type( 'pwmlang_off', array( 'public' => true ) );

		$this->remove_registered_projectors( Frontend_Field_Projector::class, array( 'the_title', 'the_content', 'get_the_excerpt', 'wp_get_attachment_caption', 'get_term' ) );
		$this->scoped_context = new Scoped_Context( new Language_Context( 'de', false, 'folder' ) );
		$this->projector      = new Frontend_Field_Projector( Test_Service_Factory::modes(), Test_Service_Factory::languages()->catalog, $this->scoped_context, new Language_Tag_Parser(), new Projection_Context() );
		$this->projector->register_hooks();
		$post          = $this->make_post( 'post', '[de]<!-- wp:paragraph --><p>Deutscher Block [sample]</p><!-- /wp:paragraph -->[/de][en]English body[/en]', '[de]Deutscher Auszug[/de][en]English excerpt[/en]' );
		$this->post_id = $post->ID;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test establishes current global post.
		$GLOBALS['post'] = $post;
	}

	public function tear_down(): void {
		foreach ( array( array( 'the_title', 'project_title', 8 ), array( 'the_content', 'project_content', 8 ), array( 'get_the_excerpt', 'project_excerpt', 8 ), array( 'get_the_excerpt', 'trim_excerpt', 10 ), array( 'wp_get_attachment_caption', 'project_attachment_caption', 8 ), array( 'get_term', 'project_term', 8 ) ) as $h ) {
			remove_filter( $h[0], array( $this->projector, $h[1] ), $h[2] );
		}
		remove_shortcode( 'sample' );
		unset( $GLOBALS['post'] );
		unregister_post_type( 'pwmlang_off' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_projects_integrated_fields_terms_captions_and_fallbacks(): void {
		add_shortcode( 'sample', static fn(): string => '<strong>shortcode output</strong>' );
		self::assertSame( array( 'Deutscher Titel', 'Deutscher Auszug' ), array( get_the_title( $this->post_id ), get_the_excerpt( $this->post_id ) ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
		$content = apply_filters( 'the_content', get_post( $this->post_id )->post_content );
		self::assertStringContainsString( 'class="wp-block-paragraph"', $content );
		self::assertStringContainsString( 'Deutscher Block <strong>shortcode output</strong>', $content );
		self::assertStringNotContainsString( '[de]', $content );
		self::assertStringNotContainsString( 'English body', $content );

		foreach ( array( 'page', 'pwmlang_off' ) as $type ) {
			self::assertSame( self::TITLE, get_the_title( $this->make_post( $type )->ID ) );
		}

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
		self::assertInstanceOf( WP_Term::class, $integrated );
		self::assertInstanceOf( WP_Term::class, $linked );
		$cached    = WP_Term::get_instance( $integrated->term_id, 'category' );
		$projected = get_term( $integrated->term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $projected );
		self::assertNotSame( $cached, $projected );
		self::assertSame( array( 'Nachrichten', 'Deutsche Beschreibung' ), array( $projected->name, $projected->description ) );
		self::assertSame( array( '[de]Nachrichten[/de][en]News[/en]', '[de]Deutsche Beschreibung[/de][en]English description[/en]' ), array( $cached->name, $cached->description ) );
		self::assertSame( '[de]Thema[/de][en]Topic[/en]', get_term( $linked->term_id, 'post_tag' )->name );

		$raw_cap       = '[de]Deutsche Bildunterschrift[/de][en]English caption[/en]';
		$attachment_id = $this->make_post( 'attachment', '', $raw_cap, self::TITLE, 'inherit' )->ID;
		self::assertSame( $raw_cap, wp_get_attachment_caption( $attachment_id ) );
		$this->set_attachment_mode( 'integrated' );
		self::assertSame( 'Deutsche Bildunterschrift', wp_get_attachment_caption( $attachment_id ) );
		self::assertSame( $raw_cap, $this->scoped_context->with_all_languages( static fn(): string|false => wp_get_attachment_caption( $attachment_id ) ) );
		set_current_screen( 'upload' );
		self::assertSame( $raw_cap, wp_get_attachment_caption( $attachment_id ) );
		set_current_screen( 'front' );
		$this->set_attachment_mode( 'linked' );
		self::assertSame( $raw_cap, wp_get_attachment_caption( $attachment_id ) );

		$this->scoped_context->replace( new Language_Context( 'fr', false, 'test' ) );
		self::assertSame( 'English', $this->projector->project_title( '[de]Deutsch[/de][en]English[/en]', $this->post_id ) );
		$this->seed_languages( array( 'de', 'en' ), default: '', post_type_modes: array( 'post' => 'integrated' ) );
		wp_cache_flush();
		self::assertSame( 'Deutsch', $this->projector->project_title( '[de]Deutsch[/de][en]English[/en]', $this->post_id ) );
	}

	public function test_generated_excerpt_owner_nesting_exception_and_empty_scope_isolation(): void {
		$global_int = $this->make_post( 'post', '[de]Global Deutsch[/de][en]Global English[/en]' );
		$target     = $this->make_post( 'post', '[de]Ziel Deutsch[/de][en]Target English[/en]' );
		$outer      = $this->make_post( 'post', '[de]Aussen Deutsch[/de][en]Outer English[/en]' );
		$inner      = $this->make_post( 'post', '[de]Innen Deutsch[/de][en]Inner English[/en]' );
		$throwing   = $this->make_post( 'post', '[de]Fehler Deutsch[/de][en]Failure English[/en]' );
		$linked     = $this->make_post( 'page', '[de]Verknüpft Deutsch[/de][en]Linked English[/en]' );
		$off        = $this->make_post( 'pwmlang_off', '[de]Aus Deutsch[/de][en]Off English[/en]' );

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests explicit post owner vs global post.
		$GLOBALS['post'] = $linked;
		self::assertSame( 'Ziel Deutsch', get_the_excerpt( $target ) );
		self::assertSame( '', $this->projector->project_excerpt( '', $target ) );
		self::assertSame( $linked->post_content, $this->projector->project_content( $linked->post_content ) );

		$GLOBALS['post'] = $global_int;
		self::assertSame( array( $linked->post_content, $off->post_content ), array( get_the_excerpt( $linked ), get_the_excerpt( $off ) ) );

		$GLOBALS['post'] = $linked;
		$inner_excerpt   = '';
		$inside_nested   = false;
		$nested_results  = $this->with_filter(
			'the_content',
			static function ( string $content ) use ( $inner, &$inner_excerpt, &$inside_nested ): string {
				if ( ! $inside_nested && str_contains( $content, 'Aussen Deutsch' ) ) {
					$inside_nested = true;
					$inner_excerpt = get_the_excerpt( $inner );
					$inside_nested = false;
				}
				return $content;
			},
			static fn(): array => array( get_the_excerpt( $outer ), get_the_excerpt( $outer ) ),
			9
		);
		self::assertSame( array( 'Aussen Deutsch', 'Aussen Deutsch', 'Innen Deutsch', $linked->post_content ), array( $nested_results[0], $nested_results[1], $inner_excerpt, get_the_excerpt( $linked ) ) );

		$GLOBALS['post'] = $global_int;
		try {
			$this->with_filter(
				'the_content',
				static function ( string $content ): string {
					if ( str_contains( $content, 'Fehler Deutsch' ) ) {
						throw new RuntimeException( 'Generated excerpt failure.' );
					}
					return $content;
				},
				static fn(): string => get_the_excerpt( $throwing ),
				9
			);
			self::fail( 'The generated excerpt callback should throw.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Generated excerpt failure.', $exception->getMessage() );
		}

		$GLOBALS['post'] = $linked;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
		self::assertStringContainsString( $linked->post_content, apply_filters( 'the_content', $linked->post_content ) );
		self::assertSame( $linked->post_content, get_the_excerpt( $linked ) );
	}

	public function test_frontend_feed_preview_and_empty_rest_route_contexts_remain_projected(): void {
		global $wp_query;

		$old_wp_query = $wp_query;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Restores query superglobal after test.
		$old_get = $_GET;
		try {
			foreach ( array( array( false, true, false, null ), array( false, false, true, null ), array( true, false, false, null ), array( false, false, false, '' ) ) as $c ) {
				if ( $c[0] ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests null main query state.
					$wp_query = null;
				} else {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates main query flags.
					$wp_query             = new WP_Query();
					$wp_query->is_feed    = $c[1];
					$wp_query->is_preview = $c[2];
				}
				$_GET = null !== $c[3] ? array( 'rest_route' => $c[3] ) : $old_get;
				self::assertTrue( ( new Projection_Context() )->is_frontend() );
				self::assertSame( 'Deutscher Titel', get_the_title( $this->post_id ) );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test main query.
			$wp_query = $old_wp_query;
			$_GET     = $old_get;
		}
	}

	public function test_admin_rest_lifecycle_and_all_language_contexts_keep_fields_raw(): void {
		global $wp_query;

		$post = get_post( $this->post_id );
		$term = $this->raw_integrated_term();
		self::assertInstanceOf( WP_Post::class, $post );

		set_current_screen( 'edit-post' );
		$this->assert_raw_fields( $post, $term );
		set_current_screen( 'front' );

		$old_wp_query = $wp_query;
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test simulates REST main query.
			$wp_query = new WP_Query();
			$wp_query->set( 'rest_route', '/wp/v2/posts/' . $post->ID );
			foreach ( array( 'view', 'embed', 'edit' ) as $rest_context ) {
				$wp_query->set( 'context', $rest_context );
				$this->assert_raw_fields( $post, $term );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test main query.
			$wp_query = $old_wp_query;
		}

		$values = $this->scoped_context->with_all_languages(
			function () use ( $post, $term ): array {
				$t = get_term( $term->term_id, $term->taxonomy );
				return array( get_the_title( $post ), $this->projector->project_content( $post->post_content ), get_the_excerpt( $post ), $t instanceof WP_Term ? $t->name : '', $t instanceof WP_Term ? $t->description : '' );
			}
		);
		self::assertSame( array( $post->post_title, $post->post_content, $post->post_excerpt, $term->name, $term->description ), $values );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core lifecycle hooks tested in loop.
		foreach ( array( array( 'wp_insert_post_data', true ), array( 'save_post', false ), array( 'wp_after_insert_post', false ), array( 'pre_insert_term', true ) ) as $case ) {
			$hook     = $case[0];
			$observed = false;
			$callback = function ( mixed $first = null ) use ( $post, $term, &$observed ): mixed {
				if ( ! $observed ) {
					$observed = true;
					$this->assert_raw_fields( $post, $term );
				}
				return $first;
			};
			if ( $case[1] ) {
				$this->with_filter(
					$hook,
					$callback,
					static function () use ( $hook ): void {
						'wp_insert_post_data' === $hook ? apply_filters( $hook, array(), array(), array(), false ) : apply_filters( $hook, 'Candidate', 'category', array() );
					}
				);
			} else {
				add_action( $hook, $callback );
				try {
					'save_post' === $hook ? do_action( $hook, $post->ID, $post, true ) : do_action( $hook, $post->ID, $post, true, null );
				} finally {
					remove_action( $hook, $callback );
				}
			}
			self::assertTrue( $observed, $hook . ' callback did not execute.' );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	public function test_internal_rest_dispatch_and_cli_cron_workers_keep_fields_and_meta_raw(): void {
		$post          = get_post( $this->post_id );
		$term          = $this->raw_integrated_term();
		$attachment_id = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		self::assertInstanceOf( WP_Post::class, $post );
		self::assertTrue( function_exists( 'proc_open' ), 'The integration image must allow bounded worker processes.' );
		$this->set_attachment_mode( 'integrated' );
		update_post_meta( $post->ID, 'integrated_label', '[de]Metadaten[/de][en]Metadata[/en]' );
		update_term_meta( $term->term_id, 'integrated_label', '[de]Kategorie[/de][en]Category[/en]' );
		update_post_meta( $post->ID, 'integrated_worker_meta', '[de]Beitrag[/de][en]Post[/en]' );
		update_term_meta( $term->term_id, 'integrated_worker_meta', '[de]Begriff[/de][en]Term[/en]' );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', '[de]Anhang[/de][en]Attachment[/en]' );

		$register = static function () use ( $post, $term, $attachment_id ): void {
			register_rest_route(
				'pwmlang-test/v1',
				'/internal-projection',
				array(
					'methods'             => 'GET',
					'permission_callback' => '__return_true',
					'callback'            => static function () use ( $post, $term, $attachment_id ): array {
						$t = get_term( $term->term_id, $term->taxonomy );
						return array( get_the_title( $post ), $post->post_content, get_the_excerpt( $post ), $t instanceof WP_Term ? $t->name : '', $t instanceof WP_Term ? $t->description : '', get_post_meta( $post->ID, 'integrated_label', true ), get_term_meta( $term->term_id, 'integrated_label', true ), get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
					},
				)
			);
		};
		add_action( 'rest_api_init', $register );
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
			do_action( 'rest_api_init' );
			$data = rest_do_request( new WP_REST_Request( 'GET', '/pwmlang-test/v1/internal-projection' ) )->get_data();
		} finally {
			remove_action( 'rest_api_init', $register );
		}
		self::assertSame( array( $post->post_title, $post->post_content, $post->post_excerpt, $term->name, $term->description, '[de]Metadaten[/de][en]Metadata[/en]', '[de]Kategorie[/de][en]Category[/en]', '[de]Anhang[/de][en]Attachment[/en]' ), $data );

		$this->without_test_transaction(
			function () use ( $post, $term, $attachment_id ): void {
				foreach ( array( 'cli', 'cron' ) as $runtime ) {
					$r = $this->run_projection_context_worker( $runtime, $post, $term, $attachment_id );
					self::assertFalse( $r['is_frontend'], $runtime . ' was treated as frontend.' );
					self::assertSame(
						array( $post->post_title, $post->post_content, $post->post_excerpt, $term->name, $term->description, '[de]Beitrag[/de][en]Post[/en]', '[de]Begriff[/de][en]Term[/en]', '[de]Anhang[/de][en]Attachment[/en]' ),
						array( $r['title'], $r['content'], $r['excerpt'], $r['term_name'], $r['term_description'], $r['post_meta'], $r['term_meta'], $r['attachment_meta'] )
					);
				}
			},
			static function () use ( $post, $term, $attachment_id ): void {
				wp_delete_post( $post->ID, true );
				wp_delete_post( $attachment_id, true );
				wp_delete_term( $term->term_id, $term->taxonomy );
				delete_option( Test_Language_Runtime::OPTION );
				wp_cache_flush();
			}
		);
	}

	private function make_post( string $type = 'post', string $content = '', string $excerpt = '', string $title = self::TITLE, string $status = 'publish' ): WP_Post {
		$post = self::factory()->post->create_and_get(
			array(
				'post_type'    => $type,
				'post_status'  => $status,
				'post_title'   => $title,
				'post_content' => $content,
				'post_excerpt' => $excerpt,
			)
		);
		self::assertInstanceOf( WP_Post::class, $post );
		return $post;
	}

	private function set_attachment_mode( string $mode ): void {
		$settings                                  = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['attachment'] = $mode;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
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
		self::assertSame( array( $post->post_title, $post->post_content, $post->post_excerpt, $term ), array( $this->projector->project_title( $post->post_title, $post->ID ), $this->projector->project_content( $post->post_content, $post->ID ), $this->projector->project_excerpt( $post->post_excerpt, $post ), $this->projector->project_term( $term, $term->taxonomy ) ) );
	}

	/** @return array{is_frontend: bool, title: string, content: string, excerpt: string, term_name: string, term_description: string, post_meta: string, term_meta: string, attachment_meta: string} */
	private function run_projection_context_worker( string $runtime, WP_Post $post, WP_Term $term, int $attachment_id ): array {
		global $wpdb;

		$worker = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/integrated-projection-context-worker.php', array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix, $runtime, $post->ID, $term->term_id, $attachment_id ) );
		try {
			$finished = $this->finish_worker( $worker, 15.0 );
			$worker   = null;
		} finally {
			if ( null !== $worker ) {
				$this->terminate_worker( $worker );
			}
		}
		self::assertSame( 0, $finished['exit_code'], $finished['stderr'] );
		$result = json_decode( $finished['stdout'], true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		return $result;
	}
}
