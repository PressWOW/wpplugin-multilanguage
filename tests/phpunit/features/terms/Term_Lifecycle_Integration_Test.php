<?php
/**
 * Term language lifecycle integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/Term_Test_Case.php';

/**
 * Verifies direct term language writes, membership, and deletion.
 */
final class Term_Lifecycle_Integration_Test extends Term_Test_Case {

	public function test_core_insert_rejects_a_parent_from_another_language(): void {
		$english_parent = $this->insert_term( 'English parent', 'category', 'en' );

		$result = wp_insert_term(
			'Default-language child',
			'category',
			array( 'parent' => $english_parent['term_id'] )
		);

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_parent_language_mismatch', $result->get_error_code() );
		self::assertNull( term_exists( 'Default-language child', 'category' ) );
	}

	public function test_core_update_preserves_the_existing_parent_when_the_requested_parent_uses_another_language(): void {
		$english_parent = $this->insert_term( 'Update parent EN', 'category', 'en' );
		$german_parent  = $this->insert_term( 'Update parent DE', 'category', 'de' );
		$child          = $this->insert_term(
			'Update child EN',
			'category',
			'en',
			array( 'parent' => $english_parent['term_id'] )
		);

		$result = wp_update_term(
			$child['term_id'],
			'category',
			array( 'parent' => $german_parent['term_id'] )
		);

		self::assertIsArray( $result );
		self::assertSame(
			$english_parent['term_id'],
			get_term( $child['term_id'], 'category' )->parent
		);
	}

	public function test_core_insert_and_update_preserve_same_language_hierarchies(): void {
		$first_parent  = $this->insert_term( 'First parent EN', 'category', 'en' );
		$second_parent = $this->insert_term( 'Second parent EN', 'category', 'en' );

		$child = $this->lifecycle->with_language(
			'en',
			static fn(): array|WP_Error => wp_insert_term(
				'Same-language child',
				'category',
				array(
					'parent'           => $first_parent['term_id'],
					'pwmlang_language' => 'en',
				)
			)
		);

		self::assertIsArray( $child );
		self::assertSame( $first_parent['term_id'], get_term( $child['term_id'], 'category' )->parent );
		$updated = wp_update_term(
			$child['term_id'],
			'category',
			array( 'parent' => $second_parent['term_id'] )
		);
		self::assertIsArray( $updated );
		self::assertSame( $second_parent['term_id'], get_term( $child['term_id'], 'category' )->parent );
	}

	public function test_admin_parent_dropdown_uses_default_selected_and_edited_term_languages(): void {
		global $wpdb;

		$english = $this->insert_term( 'Dropdown EN', 'category', 'en' );
		$all     = new \PressWOW\MultiLanguage\Context\Scoped_Context(
			new \PressWOW\MultiLanguage\Context\Language_Context( null, true, 'test' )
		);
		$dropdown = new \PressWOW\MultiLanguage\Admin\Term_Parent_Dropdown(
			$this->types,
			$this->languages->catalog,
			$all,
			new \PressWOW\MultiLanguage\Database\Term_Language_Reader( $wpdb )
		);

		self::assertSame( 'de', $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'new' )['language'] );
		$all->replace( new \PressWOW\MultiLanguage\Context\Language_Context( 'en', false, 'test' ) );
		self::assertSame( 'en', $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'new' )['language'] );
		$all->replace( new \PressWOW\MultiLanguage\Context\Language_Context( null, true, 'test' ) );
		$_REQUEST['tag_ID'] = (string) $english['term_id'];
		try {
			$edit_args = $dropdown->scope( array( 'taxonomy' => 'category' ), 'category', 'edit' );
		} finally {
			unset( $_REQUEST['tag_ID'] );
		}
		self::assertSame( 'en', $edit_args['language'] );
		self::assertFalse( $edit_args['suppress_filter'] );
		self::assertSame(
			array( 'taxonomy' => 'nav_menu' ),
			$dropdown->scope( array( 'taxonomy' => 'nav_menu' ), 'nav_menu', 'new' )
		);
	}

	public function test_nested_write_contexts_restore_the_outer_language(): void {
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
	}

	public function test_write_context_cleans_up_after_an_exception(): void {
		try {
			$this->lifecycle->with_language(
				'en',
				static function (): never {
					throw new RuntimeException( 'Injected scoped failure.' );
				}
			);
			self::fail( 'Expected the scoped operation to fail.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected scoped failure.', $error->getMessage() );
		}

		self::assertNull( $this->lifecycle->current_language() );
		self::assertSame( 'de', $this->lifecycle->with_language( 'de', fn(): ?string => $this->lifecycle->current_language() ) );
		self::assertNull( $this->lifecycle->current_language() );
	}

	public function test_implicit_insert_scope_cleans_up_when_a_later_pre_insert_hook_throws(): void {
		$failure = static function (): never {
			throw new RuntimeException( 'Injected later pre-insert failure.' );
		};
		add_filter( 'pre_insert_term', $failure, PHP_INT_MIN, 0 );
		try {
			wp_insert_term(
				'Implicit scope failure',
				'category',
				array( 'pwmlang_language' => 'en' )
			);
			self::fail( 'Expected the later pre-insert hook to fail.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected later pre-insert failure.', $error->getMessage() );
		} finally {
			remove_filter( 'pre_insert_term', $failure, PHP_INT_MIN );
		}

		self::assertNull( $this->lifecycle->current_language() );
		self::assertNull( $this->lifecycle->current_parent() );
	}

	public function test_managed_update_restores_snapshot_when_an_update_hook_throws(): void {
		$term    = $this->insert_term(
			'Snapshot before',
			'category',
			'en',
			array(
				'slug'        => 'snapshot-before',
				'description' => 'Before snapshot description',
			)
		);
		$failure = static function (): never {
			throw new RuntimeException( 'Injected edited-term observer failure.' );
		};
		$runtime_hooks = null;
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof \PressWOW\MultiLanguage\Terms\Term_Language_Hooks ) {
				$runtime_hooks = $service;
				break;
			}
		}
		self::assertInstanceOf( \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::class, $runtime_hooks );
		remove_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN );
		add_filter( 'wp_update_term_parent', array( $this->language_hooks, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		add_action( 'edited_term', $failure, 2 );
		try {
			$result = $this->language_hooks->update_term(
				$term['term_id'],
				'category',
				array(
					'name'        => 'Snapshot after',
					'slug'        => 'snapshot-after',
					'description' => 'After snapshot description',
				),
				'de'
			);
		} finally {
			remove_action( 'edited_term', $failure, 2 );
			remove_filter( 'wp_update_term_parent', array( $this->language_hooks, 'prepare_term_update' ), PHP_INT_MIN );
			add_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		}

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_update_failed', $result->get_error_code() );
		$fresh = get_term( $term['term_id'], 'category' );
		self::assertSame( 'Snapshot before', $fresh->name );
		self::assertSame( 'snapshot-before', $fresh->slug );
		self::assertSame( 'Before snapshot description', $fresh->description );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
	}

	public function test_nested_managed_update_failures_restore_each_matching_snapshot(): void {
		global $wpdb;

		$outer       = $this->insert_term( 'Outer before', 'category', 'en' );
		$inner       = $this->insert_term( 'Inner before', 'category', 'en' );
		$transaction = new \PressWOW\MultiLanguage\Database\Transaction(
			$wpdb,
			array(
				$wpdb->terms,
				$wpdb->term_taxonomy,
				$wpdb->term_relationships,
				$wpdb->prefix . 'pwmlang_term_translations',
			),
			null,
			static fn(): bool => false
		);
		$coordinator = new \PressWOW\MultiLanguage\Terms\Term_Language_Hooks(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $wpdb ),
			$this->translations,
			$transaction,
			new \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb ),
			$this->assignments,
			$wpdb
		);
		$runtime_hooks = null;
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof \PressWOW\MultiLanguage\Terms\Term_Language_Hooks ) {
				$runtime_hooks = $service;
				break;
			}
		}
		self::assertInstanceOf( \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::class, $runtime_hooks );
		remove_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN );
		add_filter( 'wp_update_term_parent', array( $coordinator, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		$handling = false;
		$failure  = function ( int $term_id ) use ( &$handling, $coordinator, $outer, $inner ): void {
			if ( $inner['term_id'] === $term_id ) {
				throw new RuntimeException( 'Injected inner managed failure.' );
			}
			if ( $outer['term_id'] !== $term_id || $handling ) {
				return;
			}
			$handling = true;
			$result   = $coordinator->update_term(
				$inner['term_id'],
				'category',
				array( 'name' => 'Inner after' ),
				'en'
			);
			self::assertWPError( $result );
			throw new RuntimeException( 'Injected outer managed failure.' );
		};
		add_action( 'edited_term', $failure, 2, 1 );
		try {
			$result = $coordinator->update_term(
				$outer['term_id'],
				'category',
				array( 'name' => 'Outer after' ),
				'en'
			);
		} finally {
			remove_action( 'edited_term', $failure, 2 );
			remove_filter( 'wp_update_term_parent', array( $coordinator, 'prepare_term_update' ), PHP_INT_MIN );
			add_filter( 'wp_update_term_parent', array( $runtime_hooks, 'prepare_term_update' ), PHP_INT_MIN, 5 );
		}

		self::assertWPError( $result );
		self::assertSame( 'Outer before', get_term( $outer['term_id'], 'category' )->name );
		self::assertSame( 'Inner before', get_term( $inner['term_id'], 'category' )->name );
	}

	public function test_created_hook_rejects_an_identity_mismatch_without_writing_language(): void {
		$term = wp_insert_term( 'Identity mismatch', 'post_tag' );
		self::assertIsArray( $term );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'identity does not match' );
		$this->lifecycle->with_language(
			'en',
			fn(): mixed => $this->language_hooks->term_created(
				(int) $term['term_id'],
				(int) $term['term_taxonomy_id'],
				'category',
				array()
			)
		);
	}

	public function test_assignment_lock_failure_maps_error_without_mutating_the_term(): void {
		$term      = $this->insert_term( 'Assignment lock before', 'category', 'en' );
		$locker    = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name = 'pwmlang-assign-' . substr(
			hash( 'sha256', \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock::term_key( $term['term_id'] ) ),
			0,
			48
		);
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) ) );
		try {
			$result = $this->language_hooks->update_term(
				$term['term_id'],
				'category',
				array( 'name' => 'Assignment lock after' ),
				'en'
			);
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_assignment_busy', $result->get_error_code() );
		self::assertSame( 'Assignment lock before', get_term( $term['term_id'], 'category' )->name );
	}

	public function test_collision_lock_failure_releases_the_assignment_lock_and_preserves_snapshot(): void {
		$term            = $this->insert_term( 'Collision lock before', 'category', 'en' );
		$locker          = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$collision_name  = \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
		$assignment_name = 'pwmlang-assign-' . substr(
			hash( 'sha256', \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock::term_key( $term['term_id'] ) ),
			0,
			48
		);
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $collision_name, 0 ) ) );
		try {
			$result = $this->language_hooks->update_term(
				$term['term_id'],
				'category',
				array( 'name' => 'Collision lock after' ),
				'en'
			);
		} finally {
			$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $collision_name ) );
		}

		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_collision_busy', $result->get_error_code() );
		self::assertSame( 'Collision lock before', get_term( $term['term_id'], 'category' )->name );
		self::assertSame( 1, (int) $locker->get_var( $locker->prepare( 'SELECT GET_LOCK(%s, %d)', $assignment_name, 0 ) ) );
		$locker->get_var( $locker->prepare( 'SELECT RELEASE_LOCK(%s)', $assignment_name ) );
	}

	public function test_new_term_language_filter_receives_actual_taxonomy_and_insert_arguments(): void {
		$received = array();
		$filter   = static function ( string $language, string $taxonomy, array $args ) use ( &$received ): string {
			$received = array(
				'language' => $language,
				'taxonomy' => $taxonomy,
				'args'     => $args,
			);

			return 'en';
		};
		add_filter( 'pwmlang_new_term_language', $filter, 10, 3 );
		try {
			$result = wp_insert_term(
				'Filtered language',
				'category',
				array(
					'slug'        => 'filtered-language',
					'description' => 'Filter context',
					'parent'      => 0,
				)
			);
		} finally {
			remove_filter( 'pwmlang_new_term_language', $filter, 10 );
		}

		self::assertIsArray( $result );
		self::assertSame( 'de', $received['language'] );
		self::assertSame( 'category', $received['taxonomy'] );
		self::assertSame( 'filtered-language', $received['args']['slug'] );
		self::assertSame( 'Filter context', $received['args']['description'] );
		self::assertSame( 'en', $this->term_language( (int) $result['term_id'] ) );
	}

	public function test_scoped_add_and_edit_persist_language_and_membership(): void {
		global $wpdb;

		$term = $this->insert_term( 'Services', 'category', 'en', array( 'slug' => 'services' ) );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
		self::assertSame( $term['term_taxonomy_id'], $this->translations->get_translation( $term['term_taxonomy_id'], 'en' ) );

		$result = $this->lifecycle->with_language(
			'fr',
			static fn(): array|WP_Error => wp_update_term(
				$term['term_id'],
				'category',
				array(
					'name'             => 'Services FR',
					'pwmlang_language' => 'fr',
				)
			)
		);
		self::assertIsArray( $result );
		self::assertSame( 'fr', $this->term_language( $term['term_id'] ) );
		$fresh = Translation_Service_Test_Factory::terms(
			Explicit_Dependency_Test_Factory::terms( $wpdb ),
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Database\Cache_Versions()
		);
		self::assertSame( $term['term_taxonomy_id'], $fresh->get_translation( $term['term_taxonomy_id'], 'fr' ) );
	}

	public function test_permanent_delete_removes_only_membership(): void {
		$first  = $this->insert_term( 'First', 'category', 'en' );
		$second = $this->insert_term( 'Second', 'category', 'de' );
		$this->translations->replace(
			$first['term_taxonomy_id'],
			$second['term_taxonomy_id'],
			$second['term_id'],
			'category',
			'de'
		);
		$deleted = $this->lifecycle->with_language(
			'en',
			static fn(): int|bool|WP_Error => wp_delete_term( $first['term_id'], 'category' )
		);
		self::assertNotWPError( $deleted );
		self::assertNull( $this->translations->get_translation( $second['term_taxonomy_id'], 'en' ) );
		self::assertSame( $second['term_taxonomy_id'], $this->translations->get_translation( $second['term_taxonomy_id'], 'de' ) );
	}

	public function test_legacy_shared_term_id_is_split_before_taxonomy_specific_language_assignment(): void {
		global $wpdb;

		register_taxonomy( 'pwml_shared', 'post', array( 'show_ui' => true ) );
		$settings                                  = get_option( \Test_Language_Runtime::OPTION, array() );
		$settings['taxonomy_modes']['pwml_shared'] = 'linked';
		update_option( \Test_Language_Runtime::OPTION, $settings, false );
		$source = $this->insert_term( 'Legacy shared', 'category', 'en' );
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => $source['term_id'],
				'taxonomy'    => 'pwml_shared',
				'description' => '',
				'parent'      => 0,
				'count'       => 0,
			)
		);
		$shared_tt = (int) $wpdb->insert_id;

		$this->lifecycle->with_language(
			'de',
			function () use ( $source, $shared_tt ): void {
				$this->language_hooks->term_created( $source['term_id'], $shared_tt, 'pwml_shared', array() );
			}
		);
		$new_term_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $shared_tt )
		);
		self::assertNotSame( $source['term_id'], $new_term_id );
		self::assertSame( 'en', $this->term_language( $source['term_id'] ) );
		self::assertSame( 'de', $this->term_language( $new_term_id ) );

		unregister_taxonomy( 'pwml_shared' );
	}

	public function test_normal_update_preflight_blocks_incompatible_language_without_partial_field_writes(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$parent = $this->insert_term( 'Parent update', 'category', 'en' );
		$term   = $this->insert_term(
			'Before',
			'category',
			'en',
			array(
				'slug'        => 'before',
				'description' => 'Before description',
				'parent'      => $parent['term_id'],
			)
		);
		self::assertIsArray( $this->assignments->assign( $post_id, array( $term['term_id'] ), 'category' ) );

		$result = $this->language_hooks->update_term(
			$term['term_id'],
			'category',
			array(
				'name'        => 'After',
				'slug'        => 'after',
				'description' => 'After description',
				'parent'      => 0,
			),
			'de'
		);
		self::assertWPError( $result );
		self::assertSame( 'pwmlang_term_language_in_use', $result->get_error_code() );
		$stored = get_term( $term['term_id'], 'category' );
		self::assertSame( 'Before', $stored->name );
		self::assertSame( 'before', $stored->slug );
		self::assertSame( 'Before description', $stored->description );
		self::assertSame( $parent['term_id'], $stored->parent );
		self::assertSame( 'en', $this->term_language( $term['term_id'] ) );
	}

	public function test_normal_update_requires_every_group_members_edit_capability_and_exact_taxonomy(): void {
		$source  = $this->insert_term( 'Protected source', 'category', 'en' );
		$sibling = $this->insert_term( 'Protected sibling', 'category', 'de' );
		$this->translations->replace(
			$source['term_taxonomy_id'],
			$sibling['term_taxonomy_id'],
			$sibling['term_id'],
			'category',
			'de'
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$denied = $this->language_hooks->update_term(
			$source['term_id'],
			'category',
			array( 'name' => 'Forbidden mutation' ),
			'en'
		);
		self::assertWPError( $denied );
		self::assertSame( 'pwmlang_cannot_edit_affected_term', $denied->get_error_code() );
		self::assertSame( 'Protected source', get_term( $source['term_id'], 'category' )->name );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$mismatch = $this->language_hooks->update_term(
			$source['term_id'],
			'post_tag',
			array( 'name' => 'Wrong taxonomy' ),
			'en'
		);
		self::assertWPError( $mismatch );
		self::assertSame( 'pwmlang_term_taxonomy_mismatch', $mismatch->get_error_code() );
		self::assertSame( 'Protected source', get_term( $source['term_id'], 'category' )->name );
	}

	public function test_membership_failure_removes_incomplete_insert_for_safe_retry(): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->terms,
			array(
				'name'       => 'Incomplete',
				'slug'       => 'incomplete',
				'term_group' => 0,
				'language'   => null,
			)
		);
		$term_id = (int) $wpdb->insert_id;
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => $term_id,
				'taxonomy'    => 'category',
				'description' => '',
				'parent'      => 0,
				'count'       => 0,
			)
		);
		$term_taxonomy_id = (int) $wpdb->insert_id;
		$repository       = Explicit_Dependency_Test_Factory::terms(
			$wpdb,
			null,
			static function ( string $stage ): void {
				if ( 'membership_inserted' === $stage ) {
					throw new RuntimeException( 'Injected membership failure.' );
				}
			}
		);
		$translations     = Translation_Service_Test_Factory::terms(
			$repository,
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Database\Cache_Versions(),
			$wpdb
		);
		$hooks = new \PressWOW\MultiLanguage\Terms\Term_Language_Hooks(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $wpdb ),
			$translations,
			new \PressWOW\MultiLanguage\Database\Transaction(
				$wpdb,
				array(
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$wpdb->term_relationships,
					$wpdb->prefix . 'pwmlang_term_translations',
				)
			),
			new \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb ),
			$this->assignments,
			$wpdb
		);

		try {
			$hooks->with_language(
				'en',
				static function () use ( $hooks, $term_id, $term_taxonomy_id ): void {
					$hooks->term_created( $term_id, $term_taxonomy_id, 'category', array() );
				}
			);
			self::fail( 'Expected membership persistence failure.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'may be retried', $error->getMessage() );
		}
		self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_id = %d', $wpdb->terms, $term_id ) ) );
		self::assertNull( $repository->find_by_object( $term_taxonomy_id ) );
	}

	public function test_language_write_failure_after_shared_term_split_removes_the_split_incomplete_term(): void {
		global $wpdb;

		register_taxonomy( 'pwml_failed_split', 'post', array( 'show_ui' => true ) );
		$settings                                        = get_option( \Test_Language_Runtime::OPTION, array() );
		$settings['taxonomy_modes']['pwml_failed_split'] = 'linked';
		update_option( \Test_Language_Runtime::OPTION, $settings, false );
		$source = $this->insert_term( 'Split compensation source', 'category', 'en' );
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => $source['term_id'],
				'taxonomy'    => 'pwml_failed_split',
				'description' => '',
				'parent'      => 0,
				'count'       => 0,
			)
		);
		$shared_tt = (int) $wpdb->insert_id;
		$failed    = false;
		$failure   = static function ( string $query ) use ( &$failed, $wpdb ): string {
			if ( ! $failed && str_contains( $query, $wpdb->terms ) && 1 === preg_match( '/SET\s+`?language`?\s*=/i', $query ) ) {
				$failed = true;
				return 'INVALID TERM LANGUAGE UPDATE';
			}

			return $query;
		};
		add_filter( 'query', $failure );
		$previous = $wpdb->suppress_errors( true );
		try {
			$this->lifecycle->with_language(
				'de',
				fn(): mixed => $this->language_hooks->term_created( $source['term_id'], $shared_tt, 'pwml_failed_split', array() )
			);
			self::fail( 'Expected the language write to fail.' );
		} catch ( RuntimeException $error ) {
			self::assertStringContainsString( 'may be retried', $error->getMessage() );
		} finally {
			$wpdb->suppress_errors( $previous );
			remove_filter( 'query', $failure );
			unregister_taxonomy( 'pwml_failed_split' );
		}

		self::assertTrue( $failed );
		self::assertSame( 'en', $this->term_language( $source['term_id'] ) );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $shared_tt ) ) );
	}

	public function test_insert_reservation_is_held_from_confidence_check_through_created_initialization(): void {
		global $wpdb;

		$observer   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock_name  = \PressWOW\MultiLanguage\Terms\Term_Language_Hooks::collision_lock_name( 'category', 0, 'en' );
		$blocked    = null;
		$hooks      = new \PressWOW\MultiLanguage\Terms\Term_Language_Hooks(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $wpdb ),
			$this->translations,
			new \PressWOW\MultiLanguage\Database\Transaction(
				$wpdb,
				array(
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$wpdb->term_relationships,
					$wpdb->prefix . 'pwmlang_term_translations',
				)
			),
			new \PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb ),
			$this->assignments,
			$wpdb,
			before_created_initialization: static function () use ( &$blocked, $observer, $lock_name ): void {
				$blocked = (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) );
			}
		);
		$collisions = new \PressWOW\MultiLanguage\Terms\Term_Collision_Filter( $this->types, $hooks );

		$hooks->with_language(
			'en',
			function () use ( $wpdb, $collisions, $hooks, $observer, $lock_name, &$blocked ): void {
				$result = $collisions->reject_direct_collision(
					'Reservation seam',
					'category',
					array( 'pwmlang_language' => 'en' )
				);
				self::assertSame( 'Reservation seam', $result );
				$wpdb->insert(
					$wpdb->terms,
					array(
						'name'       => 'Reservation seam',
						'slug'       => 'reservation-seam',
						'term_group' => 0,
						'language'   => null,
					)
				);
				$term_id = (int) $wpdb->insert_id;
				$wpdb->insert(
					$wpdb->term_taxonomy,
					array(
						'term_id'     => $term_id,
						'taxonomy'    => 'category',
						'description' => '',
						'parent'      => 0,
						'count'       => 0,
					)
				);
				$term_taxonomy_id = (int) $wpdb->insert_id;
				self::assertNull(
					$collisions->filter_confidence_check( null, 'Reservation seam', 'category', array(), $term_taxonomy_id )
				);
				$hooks->term_created( $term_id, $term_taxonomy_id, 'category', array() );
				self::assertSame( 0, $blocked );
				self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) ) );
				$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		);
	}
}
