<?php
/**
 * Term list translation action tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Term_List;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use PressWOW\MultiLanguage\Terms\Term_Language_Hooks;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Translations\Term_Translations;

final class Term_List_Integration_Test extends Integration_Test_Case {

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $types;
	private Term_Translations $translations;
	private Term_Language_Hooks $language_hooks;
	private Term_Translation_Creation_Service $creator;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de', array( 'post' => Content_Mode::LINKED ), array_fill_keys( array( 'category', 'post_tag' ), Content_Mode::LINKED ), array( 'term' => array( 'category' => array_combine( array( 'copy', 'link' ), array( array( 'name', 'slug', 'description', 'parent' ), array() ) ) ) ) );

		$this->languages      = Test_Service_Factory::languages();
		$this->types          = Test_Service_Factory::modes( $wpdb );
		$term_repository      = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$this->translations   = Translation_Service_Test_Factory::terms( $term_repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$assignment_lock      = new Term_Assignment_Lock( $wpdb );
		$term_transaction     = new Transaction( $wpdb, array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->prefix . 'pwmlang_term_translations' ) );
		$assignments          = new Term_Assignment_Coordinator( $this->types, new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability ), $this->languages->catalog, $this->languages->availability, new Scoped_Context( new Language_Context( null, false, 'test' ) ), $wpdb, $term_transaction, $assignment_lock, new Authoritative_Relationship_Query_Authorization() );
		$this->language_hooks = new Term_Language_Hooks( $this->types, $this->languages->catalog, $this->languages->availability, new Language_Mutation_Barrier( $wpdb ), $this->translations, $term_transaction, $assignment_lock, $assignments, $wpdb );
		$sync                 = new Sync_Engine( new Sync_Plan( new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ) ), Explicit_Dependency_Test_Factory::settings( $wpdb ) ), Explicit_Dependency_Test_Factory::posts( $wpdb ), $term_repository, $this->languages->catalog, $this->languages->availability, new Group_Lock( $wpdb ), $wpdb );
		$this->creator        = new Term_Translation_Creation_Service( $this->types, $this->translations, $sync, $this->language_hooks, $assignment_lock );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_creator_taxonomy_id_is_resolved_to_public_term_id(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (term_id, taxonomy, description, parent, count) VALUES (%d, %s, %s, 0, 0)', $wpdb->term_taxonomy, 999999, 'category', '' ) );
		$source      = $this->insert_term( 'List source', 'category', 'de' );
		$table       = $this->term_list();
		$source_term = get_term( $source['term_id'], 'category' );
		self::assertInstanceOf( WP_Term::class, $source_term );
		set_current_screen( 'edit-category' );
		$_GET['taxonomy'] = 'category';
		$table->prefetch( array( $source_term ), array( 'category' ), array(), null );
		$html = $table->render_column( '', 'pwmlang_en', $source['term_id'] );
		foreach ( array( 'pwmlang-list-action--create', 'pwmlang_create_term_translation', 'language=en', '_wpnonce=' ) as $needle ) {
			self::assertStringContainsString( $needle, $html );
		}
		$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
		self::assertIsInt( $target_tt );
		$target_term_id = ( new Term_Identity_Reader( $wpdb ) )->term_id( $target_tt, 'category' );
		self::assertGreaterThan( 0, $target_term_id );
		self::assertNotSame( $target_tt, $target_term_id );
	}

	public function test_prefetch_and_every_sibling_edit_link_use_bounded_total_queries(): void {
		$reader  = new Term_Identity_Reader( Test_Service_Factory::database() );
		$sources = array();
		foreach ( range( 1, 8 ) as $index ) {
			$source    = $this->insert_term( 'Bounded source ' . $index, 'category', 'de' );
			$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
			self::assertIsInt( $target_tt );
			$sources[] = get_term( $source['term_id'], 'category' );
			clean_term_cache( array( $reader->term_id( $target_tt, 'category' ) ), 'category' );
		}
		set_current_screen( 'edit-category' );
		$_GET['taxonomy'] = 'category';
		$table            = $this->term_list();
		$measured         = $this->count_queries(
			static function () use ( $table, $sources ): void {
				$table->prefetch( $sources, array( 'category' ), array(), null );
				foreach ( $sources as $source ) {
					$table->render_column( '', 'pwmlang_de', $source->term_id );
					$table->render_column( '', 'pwmlang_en', $source->term_id );
				}
			}
		);
		self::assertLessThanOrEqual( 4, $measured['count'], 'Prefetch plus every rendered term link must remain bounded.' );
	}

	public function test_staged_term_aliases_are_canonical_and_nested_queries_preserve_maps(): void {
		global $wpdb;
		$source = $this->insert_term( 'Alias source', 'category', 'de' );
		self::assertIsInt( $this->creator->create( $source['term_taxonomy_id'], 'en' ) );
		$this->languages->mutations->plan_code_change( 'de', 'it', 'term-list-alias' );
		$this->set_term_language( $source['term_id'], 'category', 'it' );
		$wpdb->update( $wpdb->prefix . 'pwmlang_term_translations', array( 'language' => 'it' ), array( 'term_taxonomy_id' => $source['term_taxonomy_id'] ) );
		set_current_screen( 'edit-category' );
		$_GET['taxonomy'] = 'category';
		$table            = $this->term_list();
		$term             = get_term( $source['term_id'], 'category' );
		$table->prefetch( array( $term ), array( 'category' ), array(), null );
		$measured = $this->count_queries(
			static function () use ( $table, $term ): void {
				$table->prefetch( array( $term ), array( 'category' ), array( 'pwmlang_admin_list' => false ), new WP_Term_Query() );
				set_current_screen( 'dashboard' );
				$table->prefetch( array( $term ), array( 'category' ), array(), new WP_Term_Query() );
			}
		);
		self::assertSame( array(), array_filter( $measured['queries'], static fn( string $sql ): bool => str_contains( $sql, 'pwmlang_term_translations' ) ) );
		set_current_screen( 'edit-category' );
		$html = $table->render_column( '', 'pwmlang_de', $source['term_id'] );
		self::assertStringContainsString( 'pwmlang-list-action--edit', $html );
		self::assertStringContainsString( 'tag_ID=' . $source['term_id'], $html );
	}

	public function test_term_actions_require_manage_and_edit_capabilities_and_hide_uneditable_siblings(): void {
		$caps = array( 'manage_secure_topics', 'edit_secure_topics', 'delete_secure_topics', 'assign_secure_topics' );
		register_taxonomy( 'secure_topic', 'post', array_combine( array( 'show_ui', 'capabilities' ), array( true, array_combine( array( 'manage_terms', 'edit_terms', 'delete_terms', 'assign_terms' ), $caps ) ) ) );
		$this->types->set_taxonomy_mode( 'secure_topic', Content_Mode::LINKED );
		$role       = add_role( 'pwmlang_topic_editor', 'Topic editor', array_fill_keys( array( 'read', 'edit_secure_topics' ), true ) );
		$admin_role = get_role( 'administrator' );
		foreach ( $caps as $capability ) {
			$admin_role?->add_cap( $capability );
		}
		try {
			$source           = $this->insert_term( 'Secure source', 'secure_topic', 'de' );
			$table            = $this->term_list();
			$action           = Explicit_Dependency_Test_Factory::term_creation_action( $this->types, $this->creator );
			$prefetch         = static fn() => $table->prefetch( array( get_term( $source['term_id'], 'secure_topic' ) ), array( 'secure_topic' ), array(), null );
			set_current_screen( 'edit-secure_topic' );
			$_GET['taxonomy'] = 'secure_topic';
			$prefetch();
			$user_id = self::factory()->user->create( array( 'role' => $role?->name ?? 'pwmlang_topic_editor' ) );
			wp_set_current_user( $user_id );
			self::assertStringNotContainsString( '<a', $table->render_column( '', 'pwmlang_en', $source['term_id'] ) );

			$_GET = array_combine( array( 'taxonomy', 'term_id', 'language' ), array( 'secure_topic', (string) $source['term_id'], 'en' ) );
			$this->assert_wp_die( static fn() => $action->handle(), 'A user without the taxonomy manage capability reached translation creation.' );
			$_GET = array( 'taxonomy' => 'secure_topic' );
			self::assertNull( $this->translations->get_translation( $source['term_taxonomy_id'], 'en' ) );

			$role?->add_cap( 'manage_secure_topics' );
			$this->switch_user( $user_id );
			$with_manage = $table->render_column( '', 'pwmlang_en', $source['term_id'] );
			self::assertStringContainsString( 'pwmlang-list-action--create', $with_manage );
			self::assertStringContainsString( 'pwmlang_create_term_translation', $with_manage );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			self::assertIsInt( $this->creator->create( $source['term_taxonomy_id'], 'en' ) );
			$prefetch();
			$role?->remove_cap( 'edit_secure_topics' );
			$this->switch_user( $user_id );
			$uneditable = $table->render_column( '', 'pwmlang_en', $source['term_id'] );
			self::assertStringNotContainsString( '<a', $uneditable );
			self::assertStringContainsString( 'pwmlang-list-action--unavailable', $uneditable );
		} finally {
			foreach ( $caps as $capability ) {
				$admin_role?->remove_cap( $capability );
			}
			remove_role( 'pwmlang_topic_editor' );
			unregister_taxonomy( 'secure_topic' );
		}
	}

	public function test_term_list_rejects_array_request_strings_without_creating_a_translation(): void {
		$source           = $this->insert_term( 'Malformed term action', 'category', 'de' );
		$_GET['taxonomy'] = array( 'category' );
		self::assertSame( 'unchanged', $this->term_list()->render_column( 'unchanged', 'pwmlang_en', $source['term_id'] ) );
		$_GET     = array_combine( array( 'term_id', 'taxonomy', 'language' ), array( (string) $source['term_id'], 'category', array( 'en' ) ) );
		$_REQUEST = array( '_wpnonce' => array( 'invalid' ) );
		$this->assert_wp_die( fn() => Explicit_Dependency_Test_Factory::term_creation_action( $this->types, $this->creator )->handle(), 'An array-shaped language reached term translation creation.' );
		self::assertNull( $this->translations->get_translation( $source['term_taxonomy_id'], 'en' ) );
	}

	private function term_list(): Term_List {
		return Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator );
	}

	private function switch_user( int $user_id ): void {
		wp_set_current_user( 0 );
		wp_set_current_user( $user_id );
	}

	private function insert_term( string $name, string $taxonomy, string $language ): array {
		$result = $this->language_hooks->with_language( $language, static fn(): array|WP_Error => wp_insert_term( $name, $taxonomy, array( 'pwmlang_language' => $language ) ) );
		self::assertIsArray( $result );
		$ids = array_map( 'intval', $result );
		$this->set_term_language( $ids['term_id'], $taxonomy, $language );
		return $ids;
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
