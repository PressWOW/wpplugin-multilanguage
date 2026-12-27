<?php
/**
 * Term list translation action tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/terms/Term_Test_Case.php';

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;

final class Term_List_Integration_Test extends Term_Test_Case {

	public function test_creator_taxonomy_id_is_resolved_to_public_term_id(): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => 999999,
				'taxonomy'    => 'category',
				'description' => '',
				'parent'      => 0,
				'count'       => 0,
			)
		);
		$source      = $this->insert_term( 'List source', 'category', 'de' );
		$list        = Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator, $wpdb );
		$source_term = get_term( $source['term_id'], 'category' );
		set_current_screen( 'edit-category' );
		self::assertInstanceOf( WP_Term::class, $source_term );
		$list->prefetch( array( $source_term ), array( 'category' ), array(), null );
		$_GET['taxonomy'] = 'category';
		try {
			$html = $list->render_column( '', 'pwmlang_en', $source['term_id'] );
		} finally {
			unset( $_GET['taxonomy'] );
		}
		self::assertStringContainsString( 'pwmlang_create_term_translation', $html );
		self::assertStringContainsString( '_wpnonce=', $html );

		$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
		self::assertIsInt( $target_tt );
		$target = $this->term_by_taxonomy_id( $target_tt, 'category' );
		self::assertSame( $target->term_id, ( new Term_Identity_Reader( $wpdb ) )->term_id( $target_tt, 'category' ) );
		self::assertNotSame( $target_tt, $target->term_id );
	}

	public function test_prefetch_and_every_sibling_edit_link_use_bounded_total_queries(): void {
		$sources = array();
		$targets = array();
		foreach ( range( 1, 8 ) as $index ) {
			$source    = $this->insert_term( 'Bounded source ' . $index, 'category', 'de' );
			$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
			self::assertIsInt( $target_tt );
			$sources[] = get_term( $source['term_id'], 'category' );
			$targets[] = self::term_id_from_taxonomy_id( $target_tt );
		}
		clean_term_cache( $targets, 'category' );
		set_current_screen( 'edit-category' );
		$_GET['taxonomy'] = 'category';
		$list             = Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator );
		$count            = 0;
		$watch            = static function ( string $sql ) use ( &$count ): string {
			++$count;
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			$list->prefetch( $sources, array( 'category' ), array(), null );
			foreach ( $sources as $source ) {
				$list->render_column( '', 'pwmlang_de', $source->term_id );
				$list->render_column( '', 'pwmlang_en', $source->term_id );
			}
		} finally {
			remove_filter( 'query', $watch );
			unset( $_GET['taxonomy'] );
		}
		self::assertLessThanOrEqual( 4, $count, 'Prefetch plus every rendered term link must remain bounded.' );
	}

	public function test_staged_term_aliases_are_canonical_and_nested_queries_preserve_maps(): void {
		global $wpdb;
		$source    = $this->insert_term( 'Alias source', 'category', 'de' );
		$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
		self::assertIsInt( $target_tt );
		$this->languages->plan_code_change( 'de', 'it', 'term-list-alias' );
		$wpdb->update( $wpdb->terms, array( 'language' => 'it' ), array( 'term_id' => $source['term_id'] ) );
		$wpdb->update(
			$wpdb->prefix . 'pwmlang_term_translations',
			array( 'language' => 'it' ),
			array( 'term_taxonomy_id' => $source['term_taxonomy_id'] )
		);
		clean_term_cache( $source['term_id'], 'category' );
		set_current_screen( 'edit-category' );
		$_GET['taxonomy'] = 'category';
		$list             = Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator );
		$list->prefetch( array( get_term( $source['term_id'], 'category' ) ), array( 'category' ), array(), null );

		$count = 0;
		$watch = static function ( string $sql ) use ( &$count ): string {
			if ( str_contains( $sql, 'pwmlang_term_translations' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		try {
			$list->prefetch(
				array( get_term( $source['term_id'], 'category' ) ),
				array( 'category' ),
				array( 'pwmlang_admin_list' => false ),
				new WP_Term_Query()
			);
			set_current_screen( 'dashboard' );
			$list->prefetch( array( get_term( $source['term_id'], 'category' ) ), array( 'category' ), array(), new WP_Term_Query() );
		} finally {
			remove_filter( 'query', $watch );
		}
		self::assertSame( 0, $count );
		set_current_screen( 'edit-category' );
		$html = $list->render_column( '', 'pwmlang_de', $source['term_id'] );
		self::assertStringContainsString( 'Edit DE translation', $html );
		unset( $_GET['taxonomy'] );
	}

	public function test_term_actions_require_manage_and_edit_capabilities_and_hide_uneditable_siblings(): void {
		register_taxonomy(
			'secure_topic',
			'post',
			array(
				'show_ui'      => true,
				'capabilities' => array(
					'manage_terms' => 'manage_secure_topics',
					'edit_terms'   => 'edit_secure_topics',
					'delete_terms' => 'delete_secure_topics',
					'assign_terms' => 'assign_secure_topics',
				),
			)
		);
		$settings                                      = get_option( \Test_Language_Runtime::OPTION, array() );
		$settings['taxonomy_modes']['secure_topic'] = 'linked';
		update_option( \Test_Language_Runtime::OPTION, $settings, false );
		$role       = add_role(
			'pwmlang_topic_editor',
			'Topic editor',
			array(
				'read'               => true,
				'edit_secure_topics' => true,
			)
		);
		$admin_role = get_role( 'administrator' );
		foreach ( array( 'manage_secure_topics', 'edit_secure_topics', 'delete_secure_topics', 'assign_secure_topics' ) as $capability ) {
			$admin_role?->add_cap( $capability );
		}
		try {
			$source = $this->insert_term( 'Secure source', 'secure_topic', 'de' );
			$list   = Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator );
			$action = Explicit_Dependency_Test_Factory::term_creation_action( $this->types, $this->creator );
			set_current_screen( 'edit-secure_topic' );
			$_GET['taxonomy'] = 'secure_topic';
			$list->prefetch( array( get_term( $source['term_id'], 'secure_topic' ) ), array( 'secure_topic' ), array(), null );
			$user_id = self::factory()->user->create( array( 'role' => $role?->name ?? 'pwmlang_topic_editor' ) );
			wp_set_current_user( $user_id );
			$without_manage = $list->render_column( '', 'pwmlang_en', $source['term_id'] );
			self::assertStringNotContainsString( '<a', $without_manage );
			$_GET['term_id']  = (string) $source['term_id'];
			$_GET['language'] = 'en';
			try {
				$action->handle();
				self::fail( 'A user without the taxonomy manage capability reached translation creation.' );
			} catch ( WPDieException ) {
				self::assertTrue( true );
			} finally {
				unset( $_GET['term_id'], $_GET['language'] );
			}

			$role?->add_cap( 'manage_secure_topics' );
			wp_set_current_user( 0 );
			wp_set_current_user( $user_id );
			$with_manage = $list->render_column( '', 'pwmlang_en', $source['term_id'] );
			self::assertStringContainsString( 'Create EN translation', $with_manage );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$target_tt = $this->creator->create( $source['term_taxonomy_id'], 'en' );
			self::assertIsInt( $target_tt );
			$list->prefetch( array( get_term( $source['term_id'], 'secure_topic' ) ), array( 'secure_topic' ), array(), null );
			$role?->remove_cap( 'edit_secure_topics' );
			wp_set_current_user( 0 );
			wp_set_current_user( $user_id );
			$uneditable = $list->render_column( '', 'pwmlang_en', $source['term_id'] );
			self::assertStringNotContainsString( '<a', $uneditable );
			self::assertStringContainsString( 'Unavailable', $uneditable );
		} finally {
			foreach ( array( 'manage_secure_topics', 'edit_secure_topics', 'delete_secure_topics', 'assign_secure_topics' ) as $capability ) {
				$admin_role?->remove_cap( $capability );
			}
			unset( $_GET['taxonomy'] );
			remove_role( 'pwmlang_topic_editor' );
			unregister_taxonomy( 'secure_topic' );
		}
	}

	public function test_term_list_rejects_array_request_strings_without_creating_a_translation(): void {
		$source = $this->insert_term( 'Malformed term action', 'category', 'de' );
		$list    = Explicit_Dependency_Test_Factory::term_list( $this->languages->catalog, $this->languages->availability, $this->types, $this->creator );
		$action  = Explicit_Dependency_Test_Factory::term_creation_action( $this->types, $this->creator );

		$_GET['taxonomy'] = array( 'category' );
		self::assertSame( 'unchanged', $list->render_column( 'unchanged', 'pwmlang_en', $source['term_id'] ) );

		$_GET = array(
			'term_id'  => (string) $source['term_id'],
			'taxonomy' => 'category',
			'language' => array( 'en' ),
		);
		$_REQUEST = array( '_wpnonce' => array( 'invalid' ) );
		try {
			$action->handle();
			self::fail( 'An array-shaped language reached term translation creation.' );
		} catch ( WPDieException ) {
			self::assertNull( $this->translations->get_translation( $source['term_taxonomy_id'], 'en' ) );
		} finally {
			$_GET     = array();
			$_REQUEST = array();
		}
	}

	private static function term_id_from_taxonomy_id( int $term_taxonomy_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $term_taxonomy_id )
		);
	}
}
