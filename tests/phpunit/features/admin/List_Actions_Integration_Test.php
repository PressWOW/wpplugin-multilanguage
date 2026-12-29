<?php
/**
 * Multilingual admin list actions integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Comment_List;
use PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Taxonomies;
use PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Term_Walker;
use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class List_Actions_Integration_Test extends Integration_Test_Case {

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $modes;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'de', 'en' ), 'de', array( 'post' => Content_Mode::LINKED ) );
		$this->languages = Test_Service_Factory::languages();
		$this->modes     = Test_Service_Factory::modes();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-post' );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_post_list_adds_columns_signed_create_actions_and_ignores_unrelated_screens(): void {
		$translations = $this->post_translations();
		$table        = $this->post_list();
		self::assertSame( array( 'pwmlang_de', 'pwmlang_en' ), array_values( array_filter( array_keys( $table->columns( array( 'title' => 'Title' ) ) ), static fn( string $key ): bool => str_starts_with( $key, 'pwmlang_' ) ) ) );

		$post_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$this->set_post_language( $post_id, 'de' );
		$grouped_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $grouped_id, 'en' );
		$table->prefetch( array( get_post( $post_id ), get_post( $grouped_id ) ) );

		$source_html = $this->render_col( $table, 'pwmlang_de', $post_id );
		$this->assert_contains_all( $source_html, array( 'pwmlang-list-action--edit', 'post=' . $post_id ) );
		self::assertStringNotContainsString( 'pwmlang-list-action--create', $source_html );
		$this->assert_contains_all( $this->render_col( $table, 'pwmlang_en', $post_id ), array( 'pwmlang-list-action--create', 'pwmlang_create_post_translation', 'language=en', '_wpnonce=' ) );

		set_current_screen( 'dashboard' );
		self::assertSame( array(), $table->prefetch( array(), new WP_Query() ), 'An unrelated screen/query must remain untouched.' );
	}

	public function test_post_list_renders_a_trashed_translation_as_unavailable_without_offering_a_duplicate(): void {
		$translations        = $this->post_translations();
		[ $source, $target ] = $this->linked_post_pair( $translations );
		wp_trash_post( $target );

		$table = $this->post_list();
		$table->prefetch( array( get_post( $source ) ) );
		$html = $this->render_col( $table, 'pwmlang_en', $source );
		self::assertStringContainsString( 'pwmlang-list-action--unavailable', $html );
		self::assertStringNotContainsString( '<a', $html );
		self::assertStringNotContainsString( 'pwmlang-list-action--create', $html );
		self::assertSame( array_combine( array( 'de', 'en' ), array( $source, $target ) ), $translations->get_map( $source )->translations() );

		wp_delete_post( $target, true );
		$fresh_table = $this->post_list();
		$fresh_table->prefetch( array( get_post( $source ) ) );
		$this->assert_contains_all( $this->render_col( $fresh_table, 'pwmlang_en', $source ), array( 'pwmlang-list-action--create', 'pwmlang_create_post_translation' ) );
		self::assertSame( array( 'de' => $source ), $this->post_translations()->get_map( $source )->translations() );
	}

	/** @dataProvider native_inline_edit_cases */
	public function test_native_inline_edit_exposes_canonical_post_and_term_languages( bool $staged_alias ): void {
		global $wpdb;
		$this->modes->set_taxonomy_mode( 'category', Content_Mode::LINKED );
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$stored  = 'de';
		if ( $staged_alias ) {
			$this->languages->mutations->plan_code_change( 'de', 'fr', 'native-inline-edit-alias' );
			$stored = 'fr';
		}
		$this->set_post_language( $post_id, $stored );
		$this->set_term_language( $term_id, 'category', $stored );
		$service = new Native_Inline_Edit_Taxonomies( $this->modes, new Post_Language_Reader( $wpdb ), $this->languages->availability );
		$this->assert_contains_all( $this->capture( static fn() => $service->render_post_language( get_post( $post_id ) ) ), array( 'class="pwmlang_post_language"', '>de<' ) );

		$args = $service->checklist_args( array( 'taxonomy' => 'category' ), 0 );
		self::assertInstanceOf( Native_Inline_Edit_Term_Walker::class, $args['walker'] );
		$output = '';
		$args['walker']->start_el( $output, get_term( $term_id, 'category' ), 0, array( 'taxonomy' => 'category' ) );
		self::assertStringContainsString( 'data-pwmlang-language="de"', $output );

		$custom_walker = new class() extends \Walker_Category_Checklist {};
		self::assertSame( $custom_walker, $service->checklist_args( array_combine( array( 'taxonomy', 'walker' ), array( 'category', $custom_walker ) ), 0 )['walker'] );
		self::assertSame( array( 'taxonomy' => 'post_tag' ), $service->checklist_args( array( 'taxonomy' => 'post_tag' ), 0 ) );
	}

	/** @return array<int, array{bool}> */
	public function native_inline_edit_cases(): array {
		return array( array( false ), array( true ) );
	}

	public function test_prefetch_is_bounded_for_many_rows(): void {
		$translations = $this->post_translations();
		$table        = $this->post_list();
		$posts        = array();
		foreach ( range( 1, 12 ) as $_index ) {
			[ $source_id, $target_id ] = $this->linked_post_pair( $translations );
			$posts[]                   = get_post( $source_id );
			clean_post_cache( $target_id );
		}
		get_theme_roots();

		$measured = $this->count_queries(
			function () use ( $table, $posts ): void {
				$table->prefetch( $posts );
				foreach ( $posts as $post ) {
					$this->render_col( $table, 'pwmlang_de', $post->ID );
					$this->render_col( $table, 'pwmlang_en', $post->ID );
				}
			}
		);
		self::assertLessThanOrEqual( 4, $measured['count'], "Prefetch plus every rendered sibling link must remain bounded.\n" . implode( "\n", $measured['queries'] ) );
	}

	public function test_staged_aliases_render_canonically_and_unrelated_queries_preserve_post_maps(): void {
		global $wpdb;
		[ $source, $target ] = $this->linked_post_pair( $this->post_translations() );
		$this->languages->mutations->plan_code_change( 'de', 'fr', 'admin-list-alias' );
		$this->set_post_language( $source, 'fr' );
		$wpdb->update( $wpdb->prefix . 'pwmlang_post_translations', array( 'language' => 'fr' ), array( 'post_id' => $source ) );

		$table = $this->post_list();
		$table->prefetch( array( get_post( $source ) ) );
		$de_html = $this->render_col( $table, 'pwmlang_de', $source );
		$this->assert_contains_all( $de_html, array( 'pwmlang-list-action--edit', 'post=' . $source ) );
		self::assertStringNotContainsString( 'pwmlang-list-action--create', $de_html );

		$measured = $this->count_queries(
			static function () use ( $table, $source ): void {
				$table->prefetch( array( get_post( $source ) ), new WP_Query() );
				set_current_screen( 'dashboard' );
				$table->prefetch( array( get_post( $source ) ), new WP_Query() );
			}
		);
		self::assertSame( array(), array_filter( $measured['queries'], static fn( string $sql ): bool => str_contains( $sql, 'pwmlang_post_translations' ) ) );
		set_current_screen( 'edit-post' );
		$this->assert_contains_all( $this->render_col( $table, 'pwmlang_en', $source ), array( 'pwmlang-list-action--edit', 'post=' . $target ) );
	}

	public function test_post_actions_require_target_create_capability_and_hide_unreadable_siblings(): void {
		$role = add_role( 'pwmlang_document_editor', 'Document editor', array_fill_keys( array( 'read', 'edit_secure_documents' ), true ) );
		register_post_type( 'secure_document', array_combine( array( 'public', 'show_ui', 'map_meta_cap', 'capability_type', 'capabilities' ), array( false, true, true, array( 'secure_document', 'secure_documents' ), array( 'create_posts' => 'create_secure_documents' ) ) ) );
		try {
			$user_id = self::factory()->user->create( array( 'role' => $role?->name ?? 'pwmlang_document_editor' ) );
			$source  = self::factory()->post->create( array_combine( array( 'post_type', 'post_author', 'post_status' ), array( 'secure_document', $user_id, 'draft' ) ) );
			$this->set_post_language( $source, 'de' );
			wp_set_current_user( $user_id );
			set_current_screen( 'edit-secure_document' );
			$this->modes->set_post_mode( 'secure_document', Content_Mode::LINKED );
			$translations = $this->post_translations();
			$table        = $this->post_list();
			$action       = Explicit_Dependency_Test_Factory::post_creation_action( $this->modes );
			$table->prefetch( array( get_post( $source ) ) );
			self::assertStringNotContainsString( '<a', $this->render_col( $table, 'pwmlang_en', $source ) );

			$_GET = array_combine( array( 'post_id', 'language' ), array( (string) $source, 'en' ) );
			$this->assert_wp_die( static fn() => $action->handle(), 'A user without the post type create capability reached translation creation.' );
			$_GET = array();
			self::assertSame( array(), $translations->get_map( $source )->translations() );

			$role?->add_cap( 'create_secure_documents' );
			wp_set_current_user( 0 );
			wp_set_current_user( $user_id );
			$this->assert_contains_all( $this->render_col( $table, 'pwmlang_en', $source ), array( 'pwmlang-list-action--create', 'pwmlang_create_post_translation' ) );

			$target = self::factory()->post->create( array_combine( array( 'post_type', 'post_author', 'post_status' ), array( 'secure_document', self::factory()->user->create( array( 'role' => 'administrator' ) ), 'draft' ) ) );
			$translations->attach( $source, 'de' );
			$translations->attach( $target, 'en', $source );
			$table->prefetch( array( get_post( $source ) ) );
			$unreadable = $this->render_col( $table, 'pwmlang_en', $source );
			self::assertStringNotContainsString( '<a', $unreadable );
			self::assertStringNotContainsString( 'href="#"', $unreadable );
			self::assertStringContainsString( 'pwmlang-list-action--unavailable', $unreadable );
		} finally {
			unregister_post_type( 'secure_document' );
			remove_role( 'pwmlang_document_editor' );
		}
	}

	public function test_post_create_handler_rejects_array_language_without_creating_a_translation(): void {
		$post_id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$this->set_post_language( $post_id, 'de' );
		$_GET     = array_combine( array( 'post_id', 'language' ), array( (string) $post_id, array( 'en' ) ) );
		$_REQUEST = array( '_wpnonce' => array( 'invalid' ) );
		$this->assert_wp_die( fn() => Explicit_Dependency_Test_Factory::post_creation_action( $this->modes )->handle(), 'An array-shaped language reached post translation creation.' );
		self::assertSame( array(), $this->post_translations()->get_map( $post_id )->translations() );
	}

	public function test_comment_languages_are_prefetched_in_one_bounded_query(): void {
		$post_id  = self::factory()->post->create();
		$comments = array_map( fn( string $code ): WP_Comment => $this->comment( $post_id, $code ), array( 'de', 'en', 'de' ) );
		$table    = $this->comment_list();
		set_current_screen( 'edit-comments' );

		$measured = $this->count_queries(
			function () use ( $table, $comments ): void {
				$table->prefetch( $comments );
				foreach ( $comments as $comment ) {
					self::assertNotSame( '', $this->render_col( $table, 'pwmlang_language', (int) $comment->comment_ID ) );
				}
			}
		);
		self::assertCount( 1, array_filter( $measured['queries'], static fn( string $sql ): bool => str_contains( $sql, 'SELECT comments.comment_ID' ) ) );
	}

	public function test_comment_list_keeps_linked_language_and_renders_integrated_and_off_comments_neutral(): void {
		register_post_type( 'pwml_comment_off', array( 'public' => true ) );
		try {
			$this->seed_languages( array( 'de', 'en' ), 'de', array_combine( array( 'post', 'page' ), array( Content_Mode::LINKED, Content_Mode::INTEGRATED ) ) );
			$comments = array( $this->comment( self::factory()->post->create( array( 'post_type' => 'post' ) ), 'de' ), $this->comment( self::factory()->post->create( array( 'post_type' => 'page' ) ), null ), $this->comment( self::factory()->post->create( array( 'post_type' => 'pwml_comment_off' ) ), null ) );
			$table    = $this->comment_list();
			set_current_screen( 'edit-comments' );
			$table->prefetch( $comments );
			self::assertStringContainsString( 'Deutsch', $this->render_col( $table, 'pwmlang_language', (int) $comments[0]->comment_ID ) );
			self::assertSame( array( '—', '—' ), array( $this->render_col( $table, 'pwmlang_language', (int) $comments[1]->comment_ID ), $this->render_col( $table, 'pwmlang_language', (int) $comments[2]->comment_ID ) ) );
		} finally {
			unregister_post_type( 'pwml_comment_off' );
		}
	}

	public function test_comment_aliases_are_canonical_and_unrelated_queries_preserve_the_list_cache(): void {
		$this->languages->mutations->plan_code_change( 'de', 'fr', 'comment-list-alias' );
		$comment = $this->comment( self::factory()->post->create(), 'fr' );
		$table   = $this->comment_list();
		set_current_screen( 'edit-comments' );
		$table->prefetch( array( $comment ) );
		$measured = $this->count_queries(
			static function () use ( $table, $comment ): void {
				set_current_screen( 'dashboard' );
				$table->prefetch( array( $comment ) );
			}
		);
		self::assertSame( array(), array_filter( $measured['queries'], static fn( string $sql ): bool => str_contains( $sql, 'SELECT comments.comment_ID' ) ) );
		set_current_screen( 'edit-comments' );
		self::assertSame( 'Deutsch', $this->render_col( $table, 'pwmlang_language', (int) $comment->comment_ID ) );
	}

	private function assert_contains_all( string $haystack, array $needles ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack );
		}
	}

	private function post_translations(): Post_Translations {
		return Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
	}

	private function post_list(): Post_List {
		return Explicit_Dependency_Test_Factory::post_list( $this->languages->catalog, $this->languages->availability, $this->modes );
	}

	private function comment_list(): Comment_List {
		return Explicit_Dependency_Test_Factory::comment_list( $this->languages->catalog, $this->languages->availability, Test_Service_Factory::modes() );
	}

	private function linked_post_pair( Post_Translations $translations ): array {
		$source = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$target = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$translations->attach( $source, 'de' );
		$translations->attach( $target, 'en', $source );
		return array( $source, $target );
	}

	private function comment( int $post_id, ?string $language ): WP_Comment {
		global $wpdb;
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$wpdb->update( $wpdb->comments, array( 'language' => $language ), array( 'comment_ID' => $comment_id ) );
		$comment = get_comment( $comment_id );
		self::assertInstanceOf( WP_Comment::class, $comment );
		return $comment;
	}

	private function render_col( Post_List|Comment_List $table, string $column, int $id ): string {
		return $this->capture( static fn() => $table->render_column( $column, $id ) );
	}

	private function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	private function assert_wp_die( callable $operation, string $message ): void {
		try {
			$operation();
		} catch ( WPDieException ) {
			return;
		}
		self::fail( $message );
	}
}
