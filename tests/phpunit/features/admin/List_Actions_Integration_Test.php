<?php
/**
 * Multilingual admin list actions integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Admin\Comment_List;
use PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Taxonomies;
use PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Term_Walker;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class List_Actions_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $modes;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language( 'de', 0 ) );
		$this->languages->add( $this->language( 'en', 1 ) );
		$this->languages->set_default( 'de' );
		$this->modes = Test_Service_Factory::modes();
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-post' );
	}

	public function test_post_list_adds_one_column_per_active_language_and_signed_create_actions(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$list         = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$columns      = $list->columns( array( 'title' => 'Title' ) );

		self::assertSame( array( 'pwmlang_de', 'pwmlang_en' ), array_values( array_filter( array_keys( $columns ), static fn( string $key ): bool => str_starts_with( $key, 'pwmlang_' ) ) ) );

		$post_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$grouped_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $grouped_id, 'en' );
		$list->prefetch( array( get_post( $post_id ), get_post( $grouped_id ) ) );
		ob_start();
		$list->render_column( 'pwmlang_de', $post_id );
		$source_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Edit German translation', $source_html );
		self::assertStringNotContainsString( 'Create German translation', $source_html );

		ob_start();
		$list->render_column( 'pwmlang_en', $post_id );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Create English translation', $html );
		self::assertStringContainsString( '_wpnonce=', $html );
		self::assertStringContainsString( 'pwmlang_create_post_translation', $html );
	}

	public function test_post_list_renders_a_trashed_translation_as_unavailable_without_offering_a_duplicate(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$source       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$target       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $source, 'de' );
		$translations->attach( $target, 'en', $source );
		wp_trash_post( $target );

		$list = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$list->prefetch( array( get_post( $source ) ) );
		ob_start();
		$list->render_column( 'pwmlang_en', $source );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'English translation is unavailable', $html );
		self::assertStringNotContainsString( '<a', $html );
		self::assertStringNotContainsString( 'Create English translation', $html );
		self::assertSame( array( 'de' => $source, 'en' => $target ), $translations->get_map( $source )->translations() );

		wp_delete_post( $target, true );
		$list = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$list->prefetch( array( get_post( $source ) ) );
		ob_start();
		$list->render_column( 'pwmlang_en', $source );
		$after_delete = (string) ob_get_clean();

		self::assertStringContainsString( 'Create English translation', $after_delete );
		$fresh_translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		self::assertSame( array( 'de' => $source ), $fresh_translations->get_map( $source )->translations() );
	}

	public function test_post_list_registers_main_query_prefetch_before_rows_render(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$list         = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$screen       = get_current_screen();
		self::assertInstanceOf( WP_Screen::class, $screen );

		$list->register_screen_hooks( $screen );
		try {
			self::assertSame( 20, has_filter( 'the_posts', array( $list, 'prefetch' ) ) );
			set_current_screen( 'dashboard' );
			$nested = new WP_Query();
			self::assertSame(
				array(),
				$list->prefetch( array(), $nested ),
				'An unrelated screen/query must remain untouched.'
			);
		} finally {
			remove_filter( 'the_posts', array( $list, 'prefetch' ), 20 );
			set_current_screen( 'edit-post' );
		}
	}

	public function test_native_inline_edit_exposes_canonical_post_and_term_languages(): void {
		global $wpdb;
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'de' ), array( 'term_id' => $term_id ) );
		$service = new Native_Inline_Edit_Taxonomies(
			$this->modes,
			new Post_Language_Reader( $wpdb ),
			$this->languages->availability
		);

		ob_start();
		$service->render_post_language( get_post( $post_id ) );
		$post_html = (string) ob_get_clean();
		self::assertStringContainsString( 'class="pwmlang_post_language"', $post_html );
		self::assertStringContainsString( '>de<', $post_html );

		$args = $service->checklist_args( array( 'taxonomy' => 'category' ), 0 );
		self::assertInstanceOf( Native_Inline_Edit_Term_Walker::class, $args['walker'] );
		$custom_walker = new class() extends \Walker_Category_Checklist {};
		self::assertSame(
			$custom_walker,
			$service->checklist_args(
				array(
					'taxonomy' => 'category',
					'walker'   => $custom_walker,
				),
				0
			)['walker']
		);
		clean_term_cache( $term_id, 'category' );
		$output = '';
		$args['walker']->start_el( $output, get_term( $term_id, 'category' ), 0, array( 'taxonomy' => 'category' ) );
		self::assertStringContainsString( 'data-pwmlang-language="de"', $output );
	}

	public function test_native_inline_edit_uses_canonical_aliases_and_ignores_unlinked_taxonomies(): void {
		global $wpdb;
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->languages->plan_code_change( 'de', 'fr', 'native-inline-edit-alias' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr' ), array( 'ID' => $post_id ) );
		$wpdb->update( $wpdb->terms, array( 'language' => 'fr' ), array( 'term_id' => $term_id ) );
		$service = new Native_Inline_Edit_Taxonomies(
			$this->modes,
			new Post_Language_Reader( $wpdb ),
			$this->languages->availability
		);

		ob_start();
		$service->render_post_language( get_post( $post_id ) );
		self::assertStringContainsString( '>de<', (string) ob_get_clean() );
		$walker = $service->checklist_args( array( 'taxonomy' => 'category' ), 0 )['walker'];
		clean_term_cache( $term_id, 'category' );
		$output = '';
		$walker->start_el( $output, get_term( $term_id, 'category' ), 0, array( 'taxonomy' => 'category' ) );
		self::assertStringContainsString( 'data-pwmlang-language="de"', $output );

		$unchanged = array( 'taxonomy' => 'post_tag' );
		self::assertSame( $unchanged, $service->checklist_args( $unchanged, 0 ) );
	}

	public function test_native_inline_edit_registers_only_the_native_data_and_checklist_hooks(): void {
		global $wpdb;
		$service = new Native_Inline_Edit_Taxonomies(
			$this->modes,
			new Post_Language_Reader( $wpdb ),
			$this->languages->availability
		);
		$service->register_hooks();
		try {
			self::assertSame( 10, has_action( 'add_inline_data', array( $service, 'render_post_language' ) ) );
			self::assertSame( 10, has_filter( 'wp_terms_checklist_args', array( $service, 'checklist_args' ) ) );
		} finally {
			remove_action( 'add_inline_data', array( $service, 'render_post_language' ), 10 );
			remove_filter( 'wp_terms_checklist_args', array( $service, 'checklist_args' ), 10 );
		}
	}

	public function test_prefetch_is_bounded_for_many_rows(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$list         = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$posts        = array();
		$targets      = array();
		foreach ( range( 1, 12 ) as $_index ) {
			$source_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
			$target_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
			$translations->attach( $source_id, 'de' );
			$translations->attach( $target_id, 'en', $source_id );
			$posts[]   = get_post( $source_id );
			$targets[] = $target_id;
		}
		foreach ( $targets as $target_id ) {
			clean_post_cache( $target_id );
		}
		// A real list screen has already resolved theme roots before row links render.
		get_theme_roots();
		$count   = 0;
		$queries = array();
		$watch   = static function ( string $sql ) use ( &$count, &$queries ): string {
			++$count;
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			$list->prefetch( $posts );
			foreach ( $posts as $post ) {
				foreach ( array( 'pwmlang_de', 'pwmlang_en' ) as $column ) {
					ob_start();
					$list->render_column( $column, $post->ID );
					ob_end_clean();
				}
			}
		} finally {
			remove_filter( 'query', $watch );
		}
		self::assertLessThanOrEqual(
			4,
			$count,
			"Prefetch plus every rendered sibling link must remain bounded.\n" . implode( "\n", $queries )
		);
	}

	public function test_staged_storage_aliases_render_as_the_public_canonical_language(): void {
		global $wpdb;
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$source       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$target       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $source, 'de' );
		$translations->attach( $target, 'en', $source );
		$this->languages->plan_code_change( 'de', 'fr', 'admin-list-alias' );
		$wpdb->update( $wpdb->posts, array( 'language' => 'fr' ), array( 'ID' => $source ) );
		$wpdb->update(
			$wpdb->prefix . 'pwmlang_post_translations',
			array( 'language' => 'fr' ),
			array( 'post_id' => $source )
		);
		clean_post_cache( $source );

		set_current_screen( 'edit-post' );
		$list = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$list->prefetch( array( get_post( $source ) ) );
		ob_start();
		$list->render_column( 'pwmlang_de', $source );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Edit German translation', $html );
		self::assertStringNotContainsString( 'Create German translation', $html );
	}

	public function test_nested_and_unrelated_post_queries_do_not_query_or_destroy_list_maps(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$source       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$target       = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $source, 'de' );
		$translations->attach( $target, 'en', $source );
		set_current_screen( 'edit-post' );
		$list = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$list->prefetch( array( get_post( $source ) ) );

		$count = 0;
		$watch = static function ( string $sql ) use ( &$count ): string {
			if ( str_contains( $sql, 'pwmlang_post_translations' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			$list->prefetch( array( get_post( $source ) ), new WP_Query() );
			set_current_screen( 'dashboard' );
			$list->prefetch( array( get_post( $source ) ), new WP_Query() );
		} finally {
			remove_filter( 'query', $watch );
		}
		self::assertSame( 0, $count );
		set_current_screen( 'edit-post' );
		ob_start();
		$list->render_column( 'pwmlang_en', $source );
		self::assertStringContainsString( 'Edit English translation', (string) ob_get_clean() );
	}

	public function test_post_actions_require_target_create_capability_and_hide_unreadable_siblings(): void {
		$role = add_role(
			'pwmlang_document_editor',
			'Document editor',
			array(
				'read'                  => true,
				'edit_secure_documents' => true,
			)
		);
		register_post_type(
			'secure_document',
			array(
				'public'          => false,
				'show_ui'         => true,
				'map_meta_cap'    => true,
				'capability_type' => array( 'secure_document', 'secure_documents' ),
				'capabilities'    => array( 'create_posts' => 'create_secure_documents' ),
			)
		);
		try {
			$user_id = self::factory()->user->create( array( 'role' => $role?->name ?? 'pwmlang_document_editor' ) );
			$source  = self::factory()->post->create(
				array(
					'post_type'   => 'secure_document',
					'post_author' => $user_id,
					'post_status' => 'draft',
				)
			);
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $source ) );
			wp_set_current_user( $user_id );
			set_current_screen( 'edit-secure_document' );
			$this->modes->set_post_mode( 'secure_document', Content_Mode::LINKED );
			$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
			$list         = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
			$action       = Explicit_Dependency_Test_Factory::post_creation_action( $this->modes );
			$list->prefetch( array( get_post( $source ) ) );
			ob_start();
			$list->render_column( 'pwmlang_en', $source );
			$without_create = (string) ob_get_clean();
			self::assertStringNotContainsString( '<a', $without_create );
			$_GET = array(
				'post_id'  => (string) $source,
				'language' => 'en',
			);
			try {
				$action->handle();
				self::fail( 'A user without the post type create capability reached translation creation.' );
			} catch ( WPDieException ) {
				self::assertTrue( true );
			} finally {
				$_GET = array();
			}

			$role?->add_cap( 'create_secure_documents' );
			wp_set_current_user( 0 );
			wp_set_current_user( $user_id );
			ob_start();
			$list->render_column( 'pwmlang_en', $source );
			self::assertStringContainsString( 'Create English translation', (string) ob_get_clean() );

			$target = self::factory()->post->create(
				array(
					'post_type'   => 'secure_document',
					'post_author' => self::factory()->user->create( array( 'role' => 'administrator' ) ),
					'post_status' => 'draft',
				)
			);
			$translations->attach( $source, 'de' );
			$translations->attach( $target, 'en', $source );
			$list->prefetch( array( get_post( $source ) ) );
			ob_start();
			$list->render_column( 'pwmlang_en', $source );
			$unreadable = (string) ob_get_clean();
			self::assertStringNotContainsString( '<a', $unreadable );
			self::assertStringNotContainsString( 'href="#"', $unreadable );
			self::assertStringContainsString( 'Unavailable', $unreadable );
		} finally {
			unregister_post_type( 'secure_document' );
			remove_role( 'pwmlang_document_editor' );
		}
	}

	public function test_post_create_handler_rejects_array_language_without_creating_a_translation(): void {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		$list         = Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
		$action       = Explicit_Dependency_Test_Factory::post_creation_action( $this->modes );
		$post_id      = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'language' => 'de' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		$_GET = array(
			'post_id'  => (string) $post_id,
			'language' => array( 'en' ),
		);
		$_REQUEST = array( '_wpnonce' => array( 'invalid' ) );
		try {
			$action->handle();
			self::fail( 'An array-shaped language reached post translation creation.' );
		} catch ( WPDieException ) {
			self::assertSame( array(), $translations->get_map( $post_id )->translations() );
		} finally {
			$_GET     = array();
			$_REQUEST = array();
		}
	}

	public function test_comment_languages_are_prefetched_in_one_bounded_query(): void {
		global $wpdb;
		$post_id  = self::factory()->post->create();
		$comments = array();
		foreach ( array( 'de', 'en', 'de' ) as $code ) {
			$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
			$wpdb->update( $wpdb->comments, array( 'language' => $code ), array( 'comment_ID' => $comment_id ) );
			$comments[] = get_comment( $comment_id );
		}
		$list = Explicit_Dependency_Test_Factory::comment_list( $this->languages->catalog, $this->languages->availability, Test_Service_Factory::modes() );
		set_current_screen( 'edit-comments' );
		$count = 0;
		$watch = static function ( string $sql ) use ( &$count ): string {
			if ( str_contains( $sql, 'SELECT comments.comment_ID' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			$list->prefetch( $comments );
			foreach ( $comments as $comment ) {
				ob_start();
				$list->render_column( 'pwmlang_language', $comment->comment_ID );
				self::assertNotSame( '', (string) ob_get_clean() );
			}
		} finally {
			remove_filter( 'query', $watch );
		}
		self::assertSame( 1, $count );
	}

	public function test_comment_list_keeps_linked_language_and_renders_integrated_and_off_comments_neutral(): void {
		global $wpdb;

		register_post_type( 'pwml_comment_off', array( 'public' => true ) );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']['post'] = 'linked';
		$settings['post_type_modes']['page'] = 'integrated';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		$modes = Test_Service_Factory::modes();

		$posts = array(
			'linked'     => self::factory()->post->create( array( 'post_type' => 'post' ) ),
			'integrated' => self::factory()->post->create( array( 'post_type' => 'page' ) ),
			'off'        => self::factory()->post->create( array( 'post_type' => 'pwml_comment_off' ) ),
		);
		$comments = array();
		foreach ( $posts as $mode => $post_id ) {
			$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
			$wpdb->update(
				$wpdb->comments,
				array( 'language' => 'linked' === $mode ? 'de' : null ),
				array( 'comment_ID' => $comment_id )
			);
			$comments[ $mode ] = get_comment( $comment_id );
		}
		$list = Explicit_Dependency_Test_Factory::comment_list( $this->languages->catalog, $this->languages->availability, $modes );
		set_current_screen( 'edit-comments' );
		$list->prefetch( array_values( $comments ) );

		$output = array();
		foreach ( $comments as $mode => $comment ) {
			ob_start();
			$list->render_column( 'pwmlang_language', $comment->comment_ID );
			$output[ $mode ] = (string) ob_get_clean();
		}

		self::assertStringContainsString( 'Deutsch', $output['linked'] );
		self::assertSame( '—', $output['integrated'] );
		self::assertSame( '—', $output['off'] );
		unregister_post_type( 'pwml_comment_off' );
	}

	public function test_comment_aliases_are_canonical_and_unrelated_queries_preserve_the_list_cache(): void {
		global $wpdb;
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->languages->plan_code_change( 'de', 'fr', 'comment-list-alias' );
		$wpdb->update( $wpdb->comments, array( 'language' => 'fr' ), array( 'comment_ID' => $comment_id ) );
		$comment = get_comment( $comment_id );
		$list    = Explicit_Dependency_Test_Factory::comment_list( $this->languages->catalog, $this->languages->availability, Test_Service_Factory::modes() );
		set_current_screen( 'edit-comments' );
		$list->prefetch( array( $comment ) );

		$count = 0;
		$watch = static function ( string $sql ) use ( &$count ): string {
			if ( str_contains( $sql, 'SELECT comments.comment_ID' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			set_current_screen( 'dashboard' );
			$list->prefetch( array( $comment ) );
		} finally {
			remove_filter( 'query', $watch );
		}
		self::assertSame( 0, $count );
		set_current_screen( 'edit-comments' );
		ob_start();
		$list->render_column( 'pwmlang_language', $comment_id );
		self::assertSame( 'Deutsch', (string) ob_get_clean() );
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'de' === $code ? 'de_DE' : 'en_GB',
			'name'        => 'de' === $code ? 'German' : 'English',
			'native_name' => 'de' === $code ? 'Deutsch' : 'English',
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
