<?php
/**
 * Term language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

use PressWOW\MultiLanguage\Admin\Term_Parent_Dropdown;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use PressWOW\MultiLanguage\Terms\Term_Collision_Filter;
use PressWOW\MultiLanguage\Terms\Term_Language_Hooks;

/**
 * Verifies direct term language writes, membership, and deletion.
 */
final class Term_Lifecycle_Integration_Test extends Term_Test_Case {

	public function test_core_parent_language_rules_on_insert_and_update(): void {
		$first_en  = $this->insert_term( 'First parent EN', 'category', 'en' );
		$second_en = $this->insert_term( 'Second parent EN', 'category', 'en' );
		$german    = $this->insert_term( 'Parent DE', 'category', 'de' );

		$this->assert_wp_error_code( wp_insert_term( 'Default-language child', 'category', array( 'parent' => $first_en['term_id'] ) ), 'pwmlang_term_parent_language_mismatch' );
		self::assertNull( term_exists( 'Default-language child', 'category' ) );

		$child = $this->lifecycle->with_language( 'en', fn(): array|WP_Error => wp_insert_term( 'Same-language child', 'category', $this->term_args( parent_id: $first_en['term_id'], language: 'en' ) ) );
		self::assertIsArray( $child );
		self::assertSame( $first_en['term_id'], get_term( $child['term_id'], 'category' )->parent );

		self::assertIsArray( wp_update_term( $child['term_id'], 'category', array( 'parent' => $german['term_id'] ) ) );
		self::assertSame( $first_en['term_id'], get_term( $child['term_id'], 'category' )->parent );

		self::assertIsArray( wp_update_term( $child['term_id'], 'category', array( 'parent' => $second_en['term_id'] ) ) );
		self::assertSame( $second_en['term_id'], get_term( $child['term_id'], 'category' )->parent );
	}

	public function test_admin_parent_dropdown_uses_default_selected_and_edited_term_languages(): void {
		$english  = $this->insert_term( 'Dropdown EN', 'category', 'en' );
		$all      = new Scoped_Context( new Language_Context( null, true, 'test' ) );
		$dropdown = new Term_Parent_Dropdown( $this->types, $this->languages->catalog, $all, new Term_Language_Reader( $this->db ) );

		self::assertSame( 'de', $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'new' )['language'] );
		$all->replace( new Language_Context( 'en', false, 'test' ) );
		self::assertSame( 'en', $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'new' )['language'] );
		$all->replace( new Language_Context( null, true, 'test' ) );

		$_REQUEST['tag_ID'] = (string) $english['term_id'];
		try {
			$edit_args = $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'edit' );
		} finally {
			unset( $_REQUEST['tag_ID'] );
		}
		self::assertSame( 'en', $edit_args['language'] );
		self::assertFalse( $edit_args['suppress_filter'] );
		self::assertSame( array( 'taxonomy' => 'nav_menu' ), $dropdown->scope( array( 'taxonomy' => 'nav_menu' ), 'nav_menu', 'new' ) );
	}

	public function test_write_contexts_nest_and_clean_up_after_exceptions(): void {
		$observed = $this->lifecycle->with_language(
			'en',
			function (): array {
				$outer = $this->lifecycle->current_language();
				$inner = $this->lifecycle->with_language( 'fr', fn(): ?string => $this->lifecycle->current_language() );
				return array( $outer, $inner, $this->lifecycle->current_language() );
			}
		);
		self::assertSame( array( 'en', 'fr', 'en' ), $observed );
		self::assertNull( $this->lifecycle->current_language() );

		$this->assert_throws_runtime(
			'Injected scoped failure.',
			fn(): mixed => $this->lifecycle->with_language(
				'en',
				static function (): never {
					throw new RuntimeException( 'Injected scoped failure.' );
				}
			)
		);
		self::assertNull( $this->lifecycle->current_language() );
		self::assertSame( 'de', $this->lifecycle->with_language( 'de', fn(): ?string => $this->lifecycle->current_language() ) );
		self::assertNull( $this->lifecycle->current_language() );

		$this->assert_throws_runtime(
			'Injected later pre-insert failure.',
			fn(): mixed => $this->with_filter(
				'pre_insert_term',
				static function (): never {
					throw new RuntimeException( 'Injected later pre-insert failure.' );
				},
				static fn(): array|WP_Error => wp_insert_term( 'Implicit scope failure', 'category', array( 'pwmlang_language' => 'en' ) ),
				PHP_INT_MIN,
				0
			)
		);
		self::assertNull( $this->lifecycle->current_language() );
		self::assertNull( $this->lifecycle->current_parent() );
	}

	public function test_managed_update_restores_snapshot_on_single_and_nested_failures(): void {
		$term   = $this->insert_term( 'Snapshot before', 'category', 'en', 'snapshot-before', description: 'Before snapshot description' );
		$result = $this->with_prepare_update_hook(
			$this->lifecycle,
			static function (): never {
				throw new RuntimeException( 'Injected edited-term observer failure.' );
			},
			fn(): mixed => $this->lifecycle->update_term( $term['term_id'], 'category', $this->term_args( 'Snapshot after', 'snapshot-after', 'After snapshot description' ), 'de' )
		);
		$this->assert_wp_error_code( $result, 'pwmlang_term_update_failed' );
		$fresh = get_term( $term['term_id'], 'category' );
		self::assertSame( array( 'Snapshot before', 'snapshot-before', 'Before snapshot description' ), array( $fresh->name, $fresh->slug, $fresh->description ) );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );

		$outer       = $this->insert_term( 'Outer before', 'category', 'en' );
		$inner       = $this->insert_term( 'Inner before', 'category', 'en' );
		$coordinator = $this->build_language_hooks( transaction: $this->term_transaction( null, static fn(): bool => false ) );
		$handling    = false;
		$nested      = $this->with_prepare_update_hook(
			$coordinator,
			static function ( int $term_id ) use ( &$handling, $coordinator, $outer, $inner ): void {
				if ( $inner['term_id'] === $term_id ) {
					throw new RuntimeException( 'Injected inner managed failure.' );
				}
				if ( $outer['term_id'] !== $term_id || $handling ) {
					return;
				}
				$handling = true;
				self::assertWPError( $coordinator->update_term( $inner['term_id'], 'category', array( 'name' => 'Inner after' ), 'en' ) );
				throw new RuntimeException( 'Injected outer managed failure.' );
			},
			static fn(): mixed => $coordinator->update_term( $outer['term_id'], 'category', array( 'name' => 'Outer after' ), 'en' )
		);
		self::assertWPError( $nested );
		self::assertSame( array( 'Outer before', 'Inner before' ), array( get_term( $outer['term_id'], 'category' )->name, get_term( $inner['term_id'], 'category' )->name ) );
	}

	public function test_created_hook_rejects_an_identity_mismatch_without_writing_language(): void {
		$term = wp_insert_term( 'Identity mismatch', 'post_tag' );
		self::assertIsArray( $term );
		$this->expectException( RuntimeException::class );
		$this->lifecycle->with_language( 'en', fn(): mixed => $this->lifecycle->term_created( (int) $term['term_id'], (int) $term['term_taxonomy_id'], 'category', array() ) );
	}

	/** @dataProvider update_lock_failure_provider */
	public function test_update_lock_failure_maps_error_preserves_snapshot_and_cleans_up( string $lock_type, string $expected_code ): void {
		$term            = $this->insert_term( $lock_type . ' lock before', 'category', 'en' );
		$locker          = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$assignment_name = $this->assignment_lock_name( Term_Assignment_Lock::term_key( $term['term_id'] ) );
		$held_lock       = 'assignment' === $lock_type ? $assignment_name : Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );

		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $held_lock, 0 ) ) );
		try {
			$result = $this->lifecycle->update_term( $term['term_id'], 'category', array( 'name' => $lock_type . ' lock after' ), 'en' );
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $held_lock ) );
		}
		$this->assert_wp_error_code( $result, $expected_code );
		self::assertSame( $lock_type . ' lock before', get_term( $term['term_id'], 'category' )->name );
		if ( 'collision' === $lock_type ) {
			$this->assert_lock_free( $assignment_name, $locker );
		}
	}

	/** @return array<string, array{string, string}> */
	public static function update_lock_failure_provider(): array {
		return array(
			'assignment lock busy' => array( 'assignment', 'pwmlang_assignment_busy' ),
			'collision lock busy'  => array( 'collision', 'pwmlang_term_collision_busy' ),
		);
	}

	public function test_new_term_language_filter_and_scoped_add_edit_delete_lifecycle(): void {
		$received = array();
		$filtered = $this->with_filter(
			'pwmlang_new_term_language',
			static function ( string $language, string $taxonomy, array $args ) use ( &$received ): string {
				$received = array_combine( array( 'language', 'taxonomy', 'args' ), array( $language, $taxonomy, $args ) );
				return 'en';
			},
			fn(): array|WP_Error => wp_insert_term( 'Filtered language', 'category', $this->term_args( slug: 'filtered-language', description: 'Filter context', parent_id: 0 ) ),
			10,
			3
		);
		self::assertIsArray( $filtered );
		self::assertSame( array( 'de', 'category', 'filtered-language', 'Filter context' ), array( $received['language'], $received['taxonomy'], $received['args']['slug'], $received['args']['description'] ) );
		self::assertSame( 'en', $this->term_language( (int) $filtered['term_id'] ) );

		$term = $this->insert_term( 'Services', 'category', 'en', 'services' );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
		self::assertSame( $term['term_taxonomy_id'], $this->translations->get_translation( $term['term_taxonomy_id'], 'en' ) );

		$updated = $this->lifecycle->with_language( 'fr', fn(): array|WP_Error => wp_update_term( $term['term_id'], 'category', $this->term_args( name: 'Services FR', language: 'fr' ) ) );
		self::assertIsArray( $updated );
		self::assertSame( 'fr', $this->term_language( $term['term_id'] ) );
		$fresh = Translation_Service_Test_Factory::terms( Explicit_Dependency_Test_Factory::terms( $this->db ), $this->languages->catalog, $this->languages->availability, new Cache_Versions() );
		self::assertSame( $term['term_taxonomy_id'], $fresh->get_translation( $term['term_taxonomy_id'], 'fr' ) );

		$second = $this->insert_term( 'Second', 'category', 'de' );
		$this->link_terms( $term, $second, 'de' );
		self::assertNotWPError( $this->lifecycle->with_language( 'fr', static fn(): int|bool|WP_Error => wp_delete_term( $term['term_id'], 'category' ) ) );
		self::assertNull( $this->translations->get_translation( $second['term_taxonomy_id'], 'fr' ) );
		self::assertSame( $second['term_taxonomy_id'], $this->translations->get_translation( $second['term_taxonomy_id'], 'de' ) );
	}

	public function test_update_preflight_enforces_assignments_capabilities_and_exact_taxonomy(): void {
		$post_id = $this->create_post_in_language( 'en' );
		$parent  = $this->insert_term( 'Parent update', 'category', 'en' );
		$term    = $this->insert_term( 'Before', 'category', 'en', 'before', $parent['term_id'], 'Before description' );
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );

		$blocked = $this->lifecycle->update_term( $term['term_id'], 'category', $this->term_args( 'After', 'after', 'After description', 0 ), 'de' );
		$this->assert_wp_error_code( $blocked, 'pwmlang_term_language_in_use' );
		$stored = get_term( $term['term_id'], 'category' );
		self::assertSame( array( 'Before', 'before', 'Before description', $parent['term_id'] ), array( $stored->name, $stored->slug, $stored->description, $stored->parent ) );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );

		$source  = $this->insert_term( 'Protected source', 'category', 'en' );
		$sibling = $this->insert_term( 'Protected sibling', 'category', 'de' );
		$this->link_terms( $source, $sibling, 'de' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_wp_error_code( $this->lifecycle->update_term( $source['term_id'], 'category', array( 'name' => 'Forbidden mutation' ), 'en' ), 'pwmlang_cannot_edit_affected_term' );
		self::assertSame( 'Protected source', get_term( $source['term_id'], 'category' )->name );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assert_wp_error_code( $this->lifecycle->update_term( $source['term_id'], 'post_tag', array( 'name' => 'Wrong taxonomy' ), 'en' ), 'pwmlang_term_taxonomy_mismatch' );
		self::assertSame( 'Protected source', get_term( $source['term_id'], 'category' )->name );
	}

	public function test_membership_failure_removes_incomplete_insert_for_safe_retry(): void {
		$raw          = $this->insert_raw_term( 'Incomplete', 'incomplete' );
		$repository   = Explicit_Dependency_Test_Factory::terms(
			$this->db,
			null,
			static function ( string $stage ): void {
				if ( 'membership_inserted' === $stage ) {
					throw new RuntimeException( 'Injected membership failure.' );
				}
			}
		);
		$translations = Translation_Service_Test_Factory::terms( $repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $this->db );
		$hooks        = $this->build_language_hooks( translations: $translations );
		$thrown       = $this->assert_throws_runtime(
			'The term initialization failed; the incomplete term was removed and may be retried.',
			static fn(): mixed => $hooks->with_language(
				'en',
				static function () use ( $hooks, $raw ): void {
					$hooks->term_created( $raw['term_id'], $raw['term_taxonomy_id'], 'category', array() );
				}
			)
		);
		self::assertSame( 'Injected membership failure.', $thrown->getPrevious()?->getMessage() );
		self::assertNull( $this->db->get_var( $this->db->prepare( 'SELECT term_id FROM %i WHERE term_id = %d', $this->db->terms, $raw['term_id'] ) ) );
		self::assertNull( $repository->find_by_object( $raw['term_taxonomy_id'] ) );
	}

	public function test_insert_reservation_is_held_from_confidence_check_through_created_initialization(): void {
		$observer   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name  = Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
		$blocked    = null;
		$hooks      = $this->build_language_hooks(
			before_created_initialization: static function () use ( &$blocked, $observer, $lock_name ): void {
				$blocked = (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) );
			}
		);
		$collisions = new Term_Collision_Filter( $this->types, $hooks );

		$hooks->with_language(
			'en',
			function () use ( $collisions, $hooks, $observer, &$blocked ): void {
				self::assertSame( 'Reservation seam', $collisions->reject_direct_collision( 'Reservation seam', 'category', array( 'pwmlang_language' => 'en' ) ) );
				$raw = $this->insert_raw_term( 'Reservation seam', 'reservation-seam' );
				self::assertNull( $collisions->filter_confidence_check( null, 'Reservation seam', 'category', array(), $raw['term_taxonomy_id'] ) );
				$hooks->term_created( $raw['term_id'], $raw['term_taxonomy_id'], 'category', array() );
				self::assertSame( 0, $blocked );
				$this->assert_collision_lock_free( 'category', 0, 'en', $observer );
			}
		);
	}

	public function test_nested_unlinked_term_update_preserves_outer_collision_lock_and_session_until_php_int_max(): void {
		register_taxonomy( 'pwmlang_unlinked_tax', 'post', array( 'public' => true ) );
		$observer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			$linked   = $this->insert_term( 'Outer original', 'category', 'en' );
			$unlinked = wp_insert_term( 'Unlinked original', 'pwmlang_unlinked_tax' );
			self::assertIsArray( $unlinked );

			$collision_lock  = Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
			$assignment_lock = $this->assignment_lock_name( Term_Assignment_Lock::term_key( $linked['term_id'] ) );
			$is_lock_held    = static function ( string $lock_name ) use ( $observer ): bool {
				$acquired = (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) );
				if ( 1 === $acquired ) {
					$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
				}
				return 0 === $acquired;
			};

			$collision_before_nested  = false;
			$assignment_before_nested = false;
			$collision_after_nested   = false;
			$assignment_after_nested  = false;
			$collision_before_finish  = false;
			$nested_result            = null;

			$nested_trigger = static function ( mixed $term_id, mixed $tt_id, mixed $taxonomy ) use ( $linked, $unlinked, $collision_lock, $assignment_lock, $is_lock_held, &$collision_before_nested, &$assignment_before_nested, &$collision_after_nested, &$assignment_after_nested, &$nested_result ): void {
				unset( $tt_id );
				if ( 'category' !== $taxonomy || (int) $term_id !== $linked['term_id'] ) {
					return;
				}
				$collision_before_nested  = $is_lock_held( $collision_lock );
				$assignment_before_nested = $is_lock_held( $assignment_lock );
				$nested_result            = wp_update_term( (int) $unlinked['term_id'], 'pwmlang_unlinked_tax', array( 'name' => 'Unlinked updated' ) );
				$collision_after_nested   = $is_lock_held( $collision_lock );
				$assignment_after_nested  = $is_lock_held( $assignment_lock );
			};
			$before_finish  = static function ( mixed $term_id, mixed $tt_id, mixed $taxonomy ) use ( $linked, $collision_lock, $is_lock_held, &$collision_before_finish ): void {
				unset( $tt_id );
				if ( 'category' === $taxonomy && (int) $term_id === $linked['term_id'] ) {
					$collision_before_finish = $is_lock_held( $collision_lock );
				}
			};

			add_action( 'edited_term', $nested_trigger, 10, 3 );
			add_action( 'edited_term', $before_finish, PHP_INT_MAX - 1, 3 );
			try {
				$updated = wp_update_term( $linked['term_id'], 'category', array( 'name' => 'Outer updated' ) );
			} finally {
				remove_action( 'edited_term', $before_finish, PHP_INT_MAX - 1 );
				remove_action( 'edited_term', $nested_trigger, 10 );
			}

			self::assertIsArray( $updated );
			self::assertIsArray( $nested_result );
			self::assertTrue( $collision_before_nested );
			self::assertTrue( $assignment_before_nested );
			self::assertTrue( $collision_after_nested );
			self::assertTrue( $assignment_after_nested );
			self::assertTrue( $collision_before_finish );
			self::assertSame( 'Outer updated', get_term( $linked['term_id'], 'category' )->name );
			self::assertSame( 'en', $this->term_language( $linked['term_id'] ) );
			self::assertSame( 'Unlinked updated', get_term( (int) $unlinked['term_id'], 'pwmlang_unlinked_tax' )->name );
			$this->assert_lock_free( $collision_lock, $observer );
			$this->assert_lock_free( $assignment_lock, $observer );
		} finally {
			$observer->close();
			unregister_taxonomy( 'pwmlang_unlinked_tax' );
		}
	}

	private function with_prepare_update_hook( Term_Language_Hooks $hooks, callable $edited_failure, callable $callback ): mixed {
		$runtime_hooks = $this->runtime_service( Term_Language_Hooks::class );
		remove_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN );
		add_filter( 'wp_update_term_parent', array( $hooks, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		add_action( 'edited_term', $edited_failure, 2, 1 );
		try {
			return $callback();
		} finally {
			remove_action( 'edited_term', $edited_failure, 2 );
			remove_filter( 'wp_update_term_parent', array( $hooks, 'prepare_term_update' ), PHP_INT_MIN );
			add_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		}
	}

	/** @return array{term_id:int,term_taxonomy_id:int} */
	private function insert_raw_term( string $name, string $slug ): array {
		$this->db->query( $this->db->prepare( 'INSERT INTO %i (name, slug, term_group, language) VALUES (%s, %s, 0, NULL)', $this->db->terms, $name, $slug ) );
		$term_id = (int) $this->db->insert_id;
		$this->db->query( $this->db->prepare( "INSERT INTO %i (term_id, taxonomy, description, parent, count) VALUES (%d, 'category', '', 0, 0)", $this->db->term_taxonomy, $term_id ) );
		return array_combine( array( 'term_id', 'term_taxonomy_id' ), array( $term_id, (int) $this->db->insert_id ) );
	}
}
