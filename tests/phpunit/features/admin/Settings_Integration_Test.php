<?php
/**
 * Native multilingual settings integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Admin_Assets;
use PressWOW\MultiLanguage\Admin\Language_Deletion_Page;
use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Admin\Settings\Fields_Tab;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Settings\Settings_Commands;

final class Settings_Integration_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $_GET['tab'], $_GET['language'] );
		$_POST    = array();
		$_REQUEST = array();
		$this->reset_assets();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_settings_page_has_four_native_tabs_and_no_wizard(): void {
		$html = $this->render_settings( Settings_Page_Factory::create( Test_Service_Factory::languages() ) );
		$this->assert_contains_all( $html, array( 'data-pwmlang-settings', 'data-pwmlang-tabs', 'role="tablist"', '_wpnonce', 'tab=languages', 'tab=content', 'tab=fields', 'tab=operations' ) );
		self::assertStringNotContainsStringIgnoringCase( 'wizard', $html );
	}

	public function test_language_tab_renders_inline_editors_controls_and_add_form(): void {
		$html = $this->render_settings( Settings_Page_Factory::create( $this->seed_language_runtime( 'de' ) ), 'languages' );
		$this->assert_contains_all( $html, array( 'data-pwmlang-language-settings', 'data-pwmlang-language-order', 'data-pwmlang-language-row="de"', 'data-pwmlang-language-editor="de"', 'data-pwmlang-drag-handle', 'data-pwmlang-save-language="de"', 'data-pwmlang-delete-language="en"' ) );
		self::assertMatchesRegularExpression( '/data-pwmlang-delete-language="de"[^>]*hidden/', $html );
		self::assertMatchesRegularExpression( '/data-pwmlang-default-delete-note="en"[^>]*hidden/', $html );
		self::assertDoesNotMatchRegularExpression( '/data-pwmlang-default-delete-note="de"[^>]*hidden/', $html );
		self::assertMatchesRegularExpression( '/name="languages\[de\]\[flag\]" value="de"\s+checked/', $html );
		self::assertStringNotContainsString( '<select name="languages[de][flag]"', $html );
	}

	public function test_empty_language_page_offers_presets_without_an_empty_table(): void {
		$languages = Test_Service_Factory::languages();
		$page      = Settings_Page_Factory::create( $languages );
		$html      = $this->render_settings( $page );
		self::assertStringNotContainsString( 'class="wp-list-table', $html );
		$this->assert_contains_all( $html, array( 'data-pwmlang-language-preset', 'value="de_de_ch"', 'type="radio" name="language[flag]"', '/assets/flags/de.svg' ) );
		self::assertStringNotContainsString( '<select name="language[flag]"', $html );

		$_POST['language'] = array_combine( array( 'preset', 'active' ), array( 'de_de_ch', '1' ) );
		$page->process_action( 'languages', 'add_language' );
		self::assertSame( 'de_CH', $languages->catalog->get( 'de' )?->locale );
		self::assertSame( 'Deutsch', $languages->catalog->get( 'de' )?->native_name );
	}

	public function test_language_deletion_page_renders_confirmation_stages_job_and_rejects_invalid_targets(): void {
		[ $page, $languages, $jobs ] = $this->language_deletion_fixture();
		$_GET['language']            = 'de';
		$html                        = $this->capture( static fn() => $page->render() );
		$this->assert_contains_all( $html, array( 'data-pwmlang-language-deletion-page', 'data-pwmlang-confirm-language-deletion', 'name="replacement"' ) );
		self::assertMatchesRegularExpression( '/<option value="en">/', $html );
		self::assertStringNotContainsString( '<option value="de">', $html );

		$this->assert_throws( DomainException::class, static fn() => $page->process_deletion( 'de', '' ) );
		$page->process_deletion( 'de', 'en' );
		self::assertSame( 'deleting', $languages->mutations->mutation( 'de' )['state'] ?? null );
		self::assertFalse( $languages->catalog->get( 'de' )?->active ?? true );
		self::assertTrue( array_reduce( $jobs->all(), static fn( bool $found, Job $job ): bool => $found || 'language-delete' === $job->type(), false ) );

		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		[ $page, $languages ] = $this->language_deletion_fixture();
		$languages->commands->add( self::language( 'it', position: 2 ) );
		$assert_rejected = function ( string $code ) use ( $page ): void {
			$_GET['language'] = $code;
			$err_html         = $this->capture( static fn() => $page->render() );
			self::assertStringNotContainsString( 'data-pwmlang-confirm-language-deletion', $err_html );
			self::assertStringContainsString( 'data-pwmlang-error="1"', $err_html );
		};
		$assert_rejected( 'en' );
		$assert_rejected( 'zz' );
		$languages->mutations->plan_delete( 'de', 'it', 'reserved-delete' );
		$assert_rejected( 'it' );
	}

	public function test_field_page_displays_effective_defaults_target_order_and_preserves_other_types(): void {
		[ $page, $types, , , , $commands ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_post_type( 'attachment' );
		$types->activator->activate_taxonomy( 'category' );

		$targets = ( new Fields_Tab( $types->modes, Explicit_Dependency_Test_Factory::fields(), Explicit_Dependency_Test_Factory::settings(), $commands ) )->enabled_targets();
		self::assertSame( array( array( 'attachment', 'attachment' ), array( 'post', 'post' ), array( 'term', 'category' ) ), array_map( static fn( array $t ): array => array( $t['kind'], $t['type'] ), $targets ) );
		self::assertArrayHasKey( 'attached_file', $targets[0]['definitions'] );
		self::assertArrayHasKey( 'title', $targets[1]['definitions'] );
		self::assertArrayHasKey( 'name', $targets[2]['definitions'] );

		$html = $this->render_settings( $page, 'fields' );
		foreach ( array( array( 'post', 'post', 'copy', 'title', true, false ), array( 'post', 'post', 'copy', 'author', true, false ), array( 'post', 'post', 'link', 'author', true, false ), array( 'post', 'post', 'copy', 'status', false, null ), array( 'post', 'post', 'link', 'status', false, null ), array( 'attachment', 'attachment', 'link', 'attached_file', true, true ) ) as [ $kind, $type, $mode, $field, $checked, $disabled ] ) {
			$c = $checked ? '(?=[^>]*checked)' : '(?![^>]*checked)';
			$d = null === $disabled ? '' : ( $disabled ? '(?=[^>]*disabled)' : '(?![^>]*disabled)' );
			self::assertMatchesRegularExpression( sprintf( '/<input type="checkbox" name="fields\\[%s\\]\\[%s\\]\\[%s\\]\\[\\]" value="%s"%s%s[^>]*>/', $kind, $type, $mode, $field, $c, $d ), $html );
		}

		$settings                                     = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections']['post']['page'] = array_combine( array( 'copy', 'link' ), array( array( 'title', 'content', 'excerpt' ), array( 'status' ) ) );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$_POST['fields'] = array( 'post' => array( 'post' => array_combine( array( 'copy', 'link' ), array( array( 'title', 'content', 'excerpt' ), array() ) ) ) );
		$page->process_action( 'fields', 'save_fields' );
		$saved = get_option( Test_Language_Runtime::OPTION, array() );
		self::assertSame( array( 'title', 'content', 'excerpt' ), $saved['field_selections']['post']['post']['copy'] ?? null );
		self::assertSame( array( 'status' ), $saved['field_selections']['post']['page']['link'] ?? null );
	}

	public function test_fields_tab_preserves_colon_and_dot_keys_and_ignores_hostile_nested_arrays(): void {
		[ $page, $types ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_taxonomy( 'category' );

		$taxonomy_filter = static fn( array $registrations ): array => array_merge(
			$registrations,
			array( 'category' => array_combine( array( 'copy', 'link' ), array( true, true ) ) )
		);
		$field_filter    = static fn( array $fields ): array => array_merge(
			$fields,
			array(
				'acme.summary:v1' => array(
					'key'      => 'acme.summary:v1',
					'label'    => 'Summary',
					'storage'  => 'post_meta',
					'meta_key' => 'acme_summary',
					'copy'     => true,
					'link'     => true,
				),
			)
		);

		add_filter( 'pwmlang_post_taxonomy_assignments', $taxonomy_filter );
		add_filter( 'pwmlang_post_fields', $field_filter );
		try {
			$_POST['fields'] = array(
				'post' => array(
					'post' => array(
						'copy' => array( 'title', 'taxonomy_assignment:category', 'acme.summary:v1' ),
						'link' => array( 'taxonomy_assignment:category', 'acme.summary:v1' ),
					),
				),
			);
			$page->process_action( 'fields', 'save_fields' );
			$saved = get_option( Test_Language_Runtime::OPTION, array() );
			self::assertSame( array( 'title', 'taxonomy_assignment:category', 'acme.summary:v1' ), $saved['field_selections']['post']['post']['copy'] ?? null );
			self::assertSame( array( 'taxonomy_assignment:category', 'acme.summary:v1' ), $saved['field_selections']['post']['post']['link'] ?? null );

			$_POST['fields'] = array(
				'post' => array(
					'post' => array(
						'copy' => array( array( 'nested' ), 'title' ),
						'link' => array( array( 'deep' => array( 'bad' ) ), 'author' ),
					),
				),
				array( 'nested' ),
			);
			$page->process_action( 'fields', 'save_fields' );
			$saved = get_option( Test_Language_Runtime::OPTION, array() );
			self::assertSame( array( 'title' ), $saved['field_selections']['post']['post']['copy'] ?? null );
			self::assertSame( array( 'author' ), $saved['field_selections']['post']['post']['link'] ?? null );

			$_POST['fields'] = array( array( 'nested' ) );
			$page->process_action( 'fields', 'save_fields' );
			$saved = get_option( Test_Language_Runtime::OPTION, array() );
			self::assertSame( array(), $saved['field_selections']['post']['post']['copy'] ?? null );
			self::assertSame( array(), $saved['field_selections']['post']['post']['link'] ?? null );
		} finally {
			remove_filter( 'pwmlang_post_fields', $field_filter );
			remove_filter( 'pwmlang_post_taxonomy_assignments', $taxonomy_filter );
		}
	}

	public function test_settings_actions_cover_language_commands_content_toggles_and_operation_controls(): void {
		[ $page, $types, $jobs, , $operations, $commands ] = $this->page();
		foreach ( array( 'de', 'en', 'it' ) as $position => $code ) {
			$_POST['language'] = self::language( $code, position: $position );
			$page->process_action( 'languages', 'add_language' );
		}
		$commands->update_language( 'de', array( 'locale' => 'de_DE' ) );
		$commands->set_default_language( 'en' );
		$commands->reorder_languages( array( 'en', 'de', 'it' ) );
		$commands->activate_language( 'it', false );

		$fresh = Test_Service_Factory::languages();
		self::assertSame( array( 'de_DE', 'en', array( 'en', 'de', 'it' ), false ), array( $fresh->catalog->get( 'de' )?->locale, $fresh->catalog->default()?->code, array_keys( $fresh->catalog->all() ), $fresh->catalog->get( 'it' )?->active ?? true ) );

		[ $post_modes, $term_modes ] = $this->content_mode_maps( array( 'post', 'page' ), array( 'category', 'post_tag' ) );
		$this->submit_content_modes( $page, $post_modes, $term_modes );
		self::assertTrue( $types->modes->is_linked_post_type( 'post' ) && $types->modes->is_linked_post_type( 'page' ) );
		self::assertTrue( $types->modes->is_linked_taxonomy( 'category' ) && $types->modes->is_linked_taxonomy( 'post_tag' ) );

		$failed = Job::create( 'synthetic', array(), 'failed-admin-job' )->start()->record_error( 'failed', true );
		$jobs->save( $failed );
		$this->assert_contains_all( $this->capture( static fn() => $operations->render() ), array( 'name="job_id" value="' . $failed->id() . '"', 'name="pwmlang_action" value="retry_job"' ) );
		self::assertTrue( $operations->retry( $failed->id() ) );

		$change_id = $commands->change_language_code( 'de', 'fr' );
		$this->assert_contains_all( $this->capture( static fn() => $operations->render() ), array( 'name="job_id" value="' . $change_id . '"', 'name="pwmlang_action" value="cancel_job"', '_wpnonce' ) );

		$payload = array_combine( array( 'language', 'replacement', 'phase', 'phase_cursor' ), array( 'it', 'en', 0, 0 ) );
		$jobs->save( Job::create( 'language-delete', $payload, 'started-language-delete' )->start()->advance_with_payload( array_merge( $payload, array_combine( array( 'phase', 'phase_cursor' ), array( 1, 1 ) ) ), 1, 1, array(), false, 1 ) );
		preg_match( '/<tr[^>]+data-pwmlang-job-id="started-language-delete"[^>]*>(.*?)<\/tr>/s', $this->capture( static fn() => $operations->render() ), $started_job );
		self::assertNotEmpty( $started_job );
		self::assertStringNotContainsString( 'value="cancel_job"', $started_job[1] );

		$_POST = array_combine( array( 'job_id', 'language_code' ), array( $change_id, 'de' ) );
		$page->process_action( 'operations', 'cancel_job' );
		self::assertSame( 'cancelling', Test_Service_Factory::languages()->mutations->mutation( 'de' )['state'] ?? null );

		$commands->delete_language( 'it', 'en' );
		$this->clear_settings_caches();
		self::assertSame( 'deleting', Test_Service_Factory::languages()->mutations->mutation( 'it' )['state'] ?? null );
	}

	public function test_content_mode_form_rejects_incomplete_and_extra_maps_atomically(): void {
		[ $page, $types ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_taxonomy( 'category' );
		[ $post_modes, $term_modes ] = $this->content_mode_maps( array( 'post' ), array( 'category' ) );
		$before                      = get_option( Test_Language_Runtime::OPTION );

		foreach ( array( array( array_slice( $post_modes, 1, null, true ), $term_modes ), array( $post_modes, array_slice( $term_modes, 1, null, true ) ), array( array_merge( $post_modes, array( 'pwmlang_unknown' => 'linked' ) ), $term_modes ), array( $post_modes, array_merge( $term_modes, array( 'pwmlang_unknown' => 'linked' ) ) ) ) as [ $posts, $terms ] ) {
			$this->assert_throws( DomainException::class, fn() => $this->submit_content_modes( $page, $posts, $terms ) );
			self::assertSame( $before, get_option( Test_Language_Runtime::OPTION ) );
		}
	}

	public function test_content_mode_batch_prevalidates_every_transition_before_writing(): void {
		register_post_type( 'pwml_classic', array_combine( array( 'show_ui', 'show_in_rest', 'supports' ), array( true, false, array( 'editor' ) ) ) );
		try {
			[ $page, $types ]            = $this->page( true );
			[ $post_modes, $term_modes ] = $this->content_mode_maps( array( 'post', 'pwml_classic' ), array() );
			$before                      = get_option( Test_Language_Runtime::OPTION );
			$this->assert_throws( DomainException::class, fn() => $this->submit_content_modes( $page, $post_modes, $term_modes ) );
			self::assertSame( $before, get_option( Test_Language_Runtime::OPTION ) );
			self::assertFalse( $types->modes->is_linked_post_type( 'post' ) );
		} finally {
			unregister_post_type( 'pwml_classic' );
		}
	}

	public function test_content_mode_batch_reports_exact_completed_identifiers_on_apply_failure(): void {
		$languages = Test_Service_Factory::languages();
		$languages->commands->add( self::language( 'de', position: 0 ) );
		$languages->commands->set_default( 'de' );
		$jobs     = Job_Store_Test_Factory::create();
		$settings = Explicit_Dependency_Test_Factory::settings();
		$modes    = Test_Service_Factory::modes( settings_repository: $settings );
		$linked   = Test_Service_Factory::linked_activator( $languages, $jobs, after_type_lock: static fn( string $kind, string $id ) => 'term' === $kind && 'category' === $id ? throw new RuntimeException( 'Injected taxonomy transition failure.' ) : null, settings_repository: $settings, modes: $modes );
		$commands = new Settings_Commands( $languages->commands, Job_Runtime_Factory::create( $languages, $jobs, $modes )->controller, $linked->transitioner(), $settings, static fn(): bool => true );

		$error = $this->assert_throws( DomainException::class, static fn() => $commands->transition_content_modes( array( 'post' => Content_Mode::LINKED ), array( 'category' => Content_Mode::LINKED ) ) );
		self::assertStringContainsString( 'post:post', $error->getMessage() );
		self::assertTrue( $modes->is_linked_post_type( 'post' ) );
		self::assertFalse( $modes->is_linked_taxonomy( 'category' ) );
	}

	/** @dataProvider job_capacity_rollback_cases */
	public function test_job_store_capacity_exhaustion_rolls_back_atomically( string $scenario, int $reserve_slots ): void {
		$this->with_attachment_fixture(
			function ( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs, Job_Test_Runtime $controller ) use ( $scenario, $reserve_slots ): void {
				$this->fill_job_store( $jobs, Job_Store::JOB_LIMIT - $reserve_slots );
				if ( 'admin_add_active' === $scenario ) {
					$_POST = array( 'language' => self::language( 'fr', position: 2 ) );
					$this->expect_runtime_rollback( fn() => $this->settings_page( $languages, $types, $jobs, $controller )->process_action( 'languages', 'add_language' ) );
					self::assertNull( $languages->catalog->get( 'fr' ) );
				} elseif ( 'code_change' === $scenario ) {
					$this->expect_runtime_rollback( static fn() => $controller->controller->change_code( 'de', 'fr' ) );
					self::assertNull( $languages->mutations->mutation( 'de' ) );
				} elseif ( 'enable_attachment' === $scenario ) {
					$this->expect_runtime_rollback( static fn() => $types->activator->activate_post_type( 'attachment' ) );
					self::assertFalse( $types->modes->is_linked_post_type( 'attachment' ) );
				} elseif ( 'rest_activate' === $scenario ) {
					self::assertSame( 500, $this->rest_settings( array_combine( array( 'action', 'code', 'active' ), array( 'activate_language', 'en', true ) ) )->get_status() );
					self::assertFalse( $languages->catalog->get( 'en' )?->active ?? true );
					self::assertCount( Job_Store::JOB_LIMIT, $jobs->all() );
				}
			},
			'enable_attachment' !== $scenario
		);
	}

	/** @return array<int, array{string, int}> */
	public function job_capacity_rollback_cases(): array {
		return array( array( 'admin_add_active', 0 ), array( 'code_change', 0 ), array( 'rest_activate', 0 ), array( 'enable_attachment', 1 ) );
	}

	public function test_inactive_admin_add_uses_no_attachment_capacity(): void {
		$this->with_attachment_fixture(
			function ( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs, Job_Test_Runtime $controller ): void {
				$this->fill_job_store( $jobs, Job_Store::JOB_LIMIT );
				$_POST = array( 'language' => self::language( 'fr', position: 2, active: false ) );
				$this->settings_page( $languages, $types, $jobs, $controller )->process_action( 'languages', 'add_language' );
				self::assertFalse( $languages->catalog->get( 'fr' )?->active ?? true );
				self::assertCount( Job_Store::JOB_LIMIT, $jobs->all() );
				self::assertSame( array(), array_values( array_filter( $jobs->all(), static fn( Job $job ): bool => ! $job->is_terminal() && 'new-language-attachment' === $job->type() && 'fr' === ( $job->payload()['language'] ?? null ) ) ) );
			}
		);
	}

	public function test_admin_and_rest_active_language_mutations_each_reserve_exactly_one_job(): void {
		$this->with_attachment_fixture(
			function ( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs, Job_Test_Runtime $controller ): void {
				$_POST = array( 'language' => self::language( 'fr', position: 2 ) );
				$this->settings_page( $languages, $types, $jobs, $controller )->process_action( 'languages', 'add_language' );
				self::assertSame( 200, $this->rest_settings( array_combine( array( 'action', 'language' ), array( 'add_language', self::language( 'it', position: 3, flag: 'it' ) ) ) )->get_status() );
				self::assertSame( 200, $this->rest_settings( array_combine( array( 'action', 'code', 'active' ), array( 'activate_language', 'en', true ) ) )->get_status() );
				foreach ( array( 'fr', 'it', 'en' ) as $code ) {
					self::assertSame( 1, count( array_filter( $jobs->all(), static fn( Job $job ): bool => 'new-language-attachment' === $job->type() && ( $job->payload()['language'] ?? '' ) === $code ) ), $code );
				}
			}
		);
	}

	/** @dataProvider concurrent_cas_cases */
	public function test_concurrent_registry_change_aborts_without_orphaning_jobs( string $scenario ): void {
		$this->with_second_connection(
			function ( wpdb $other_database ) use ( $scenario ): void {
				global $wpdb;
				$seed = Test_Service_Factory::languages();
				$seed->commands->add( self::language( 'de', position: 0 ) );
				$seed->commands->set_default( 'de' );
				$jobs  = Job_Store_Test_Factory::create();
				$types = Test_Service_Factory::mode_runtime( $seed, $jobs );
				if ( 'active_add' !== $scenario ) {
					$seed->commands->add( self::language( 'en', position: 1 ) );
				}
				if ( 'activate_with_attachments' === $scenario ) {
					$seed->commands->activate( 'en', false );
				}
				if ( 'code_change' !== $scenario ) {
					$types->activator->activate_post_type( 'attachment' );
				}
				delete_option( Job_Store::OPTION );

				$interleaved = false;
				$concurrent  = Test_Service_Factory::languages( $other_database );
				$writer      = Test_Service_Factory::languages(
					$wpdb,
					static function () use ( &$interleaved, $concurrent, $scenario ): void {
						if ( $interleaved ) {
							return;
						}
						$interleaved = true;
						if ( 'active_add' === $scenario ) {
							$concurrent->commands->add( self::language( 'en', position: 1 ) );
						} elseif ( 'code_change' === $scenario ) {
							$concurrent->mutations->plan_code_change( 'de', 'es', 'concurrent-code-change' );
						} else {
							$concurrent->commands->add( self::language( 'fr', position: 2 ) );
							$concurrent->mutations->plan_delete( 'en', 'de', 'concurrent-delete' );
						}
					}
				);
				$controller  = $this->attachment_controller( $writer, Test_Service_Factory::mode_runtime( $writer, $jobs ), $jobs );
				$before_jobs = get_option( Job_Store::OPTION, array() );
				$trigger     = static fn() => match ( $scenario ) {
					'active_add'  => $controller->controller->add_language( self::language( 'en', position: 1 ) ),
					'code_change' => $controller->controller->change_code( 'de', 'fr' ),
					default       => $controller->controller->activate_language( 'en', true ),
				};
				$this->assert_throws( DomainException::class, $trigger );
				$this->clear_settings_caches();
				$fresh = Test_Service_Factory::languages();
				self::assertTrue( $interleaved );
				self::assertSame( $before_jobs, get_option( Job_Store::OPTION, array() ) );
				if ( 'active_add' === $scenario ) {
					self::assertNotNull( $fresh->catalog->get( 'en' ) );
				} elseif ( 'code_change' === $scenario ) {
					self::assertSame( 'es', $fresh->mutations->mutation( 'de' )['target_code'] ?? null );
				} else {
					self::assertNotNull( $fresh->catalog->get( 'fr' ) );
					self::assertFalse( $fresh->catalog->get( 'en' )?->active ?? true );
				}
			}
		);
	}

	/** @return array<int, array{string}> */
	public function concurrent_cas_cases(): array {
		return array( array( 'active_add' ), array( 'code_change' ), array( 'activate_with_attachments' ) );
	}

	/** @dataProvider invalid_save_requests */
	public function test_settings_save_rejects_unauthorized_or_invalid_nonce_requests( string $role, string $nonce ): void {
		[ $page ] = $this->page( true );
		// phpcs:disable WordPress.Security.NonceVerification -- Deliberately exercises missing and invalid nonce branches.
		$_POST = array_combine( array( 'tab', 'pwmlang_action' ), array( 'content', 'save_content_types' ) );
		if ( '' !== $nonce ) {
			$_POST['_wpnonce'] = $nonce;
		}
		$_REQUEST = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$this->expectException( WPDieException::class );
		$page->handle_save();
	}

	/** @return array<int, array{string, string}> */
	public function invalid_save_requests(): array {
		return array( array( 'subscriber', '' ), array( 'administrator', 'invalid' ) );
	}

	public function test_settings_assets_use_vanilla_bundle_and_are_scoped_to_plugin_pages(): void {
		$assets = new Admin_Assets( Test_Service_Factory::modes() );
		$assets->enqueue( 'settings_page_other' );
		$this->assert_assets( 'pwmlang-settings', false );

		$manifest = require PWMLANG_PATH . 'build/settings.asset.php';
		$assets->enqueue( 'settings_page_pwmlang-settings' );
		$this->assert_assets( 'pwmlang-settings', true );
		$deps = wp_scripts()->registered['pwmlang-settings']->deps;
		self::assertSame( $manifest['dependencies'], $deps );
		self::assertNotContains( 'jquery', $deps );
		self::assertNotContains( 'jquery-ui-sortable', $deps );
		$this->assert_contains_all( implode( "\n", wp_scripts()->registered['pwmlang-settings']->extra['before'] ?? array() ), array( 'window.pwmlangSettings', 'settingsPath', 'nonce' ) );

		$this->reset_assets();
		$assets->enqueue( 'admin_page_pwmlang-delete-language' );
		$this->assert_assets( 'pwmlang-settings', true );
	}

	public function test_list_assets_are_scoped_to_enabled_post_term_and_media_screens(): void {
		[ , $types ] = $this->page( true );
		$assets      = new Admin_Assets( $types->modes );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_taxonomy( 'category' );
		set_current_screen( 'edit-post' );
		$assets->enqueue( 'edit.php' );
		$this->assert_assets( 'pwmlang-admin-list', true );
		$deps = wp_scripts()->registered['pwmlang-admin-list']->deps;
		self::assertContains( 'inline-edit-post', $deps );
		self::assertNotContains( 'jquery', $deps );
		$this->assert_contains_all( implode( "\n", wp_scripts()->registered['pwmlang-admin-list']->extra['before'] ?? array() ), array( 'window.pwmlangAdminList', 'linkedTaxonomies', 'category' ) );
		self::assertStringContainsString( 'pwmlang-list-screen', $assets->admin_body_class( 'wp-admin' ) );

		$types->activator->activate_post_type( 'attachment' );
		foreach ( array( array( 'edit-category', 'edit-tags.php', true ), array( 'upload', 'upload.php', true ), array( 'dashboard', 'index.php', false ) ) as [ $screen, $hook, $expected ] ) {
			$this->reset_assets();
			set_current_screen( $screen );
			$assets->enqueue( $hook );
			$this->assert_assets( 'pwmlang-admin-list', $expected, $screen );
		}
	}

	private function reset_assets(): void {
		wp_dequeue_style( 'pwmlang-admin' );
		wp_dequeue_script( 'pwmlang-settings' );
		wp_dequeue_script( 'pwmlang-admin-list' );
	}

	private function render_settings( Settings_Page $page, ?string $tab = null ): string {
		if ( null !== $tab ) {
			$_GET['tab'] = $tab;
		}
		return $this->capture( static fn() => $page->render_page() );
	}

	private function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	private function assert_contains_all( string $haystack, array $needles ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack );
		}
	}

	private function assert_assets( string $script, bool $expected, string $label = '' ): void {
		self::assertSame( $expected, wp_style_is( 'pwmlang-admin', 'enqueued' ), $label );
		self::assertSame( $expected, wp_script_is( $script, 'enqueued' ), $label );
	}

	private function assert_throws( string $expected, callable $operation ): Throwable {
		try {
			$operation();
		} catch ( Throwable $error ) {
			self::assertInstanceOf( $expected, $error );
			return $error;
		}
		self::fail( 'Expected exception ' . $expected . ' was not thrown.' );
	}

	private function submit_content_modes( Settings_Page $page, array $post_modes, array $term_modes ): void {
		$_POST = array_combine( array( 'post_type_modes', 'taxonomy_modes' ), array( $post_modes, $term_modes ) );
		$page->process_action( 'content', 'save_content_types' );
	}

	private function rest_settings( array $payload ): WP_REST_Response {
		return $this->rest_json( 'POST', '/pwmlang/v1/settings', $payload );
	}

	private function seed_language_runtime( string $default_code ): Test_Language_Runtime {
		$languages = Test_Service_Factory::languages();
		$languages->commands->add( self::language( 'de', position: 0 ) );
		$languages->commands->add( self::language( 'en', position: 1 ) );
		$languages->commands->set_default( $default_code );
		return $languages;
	}

	private function page( bool $seed_languages = false ): array {
		$languages                        = $seed_languages ? $this->seed_language_runtime( 'de' ) : Test_Service_Factory::languages();
		$jobs                             = Job_Store_Test_Factory::create();
		$types                            = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$controller                       = Job_Runtime_Factory::create( $languages, $jobs, $types->modes, null, new Job_Runner( $jobs, Test_Service_Factory::database() ) );
		[ $page, $operations, $commands ] = $this->assemble_page( $languages, $types, $jobs, $controller );
		return array( $page, $types, $jobs, $controller, $operations, $commands );
	}

	private function settings_page( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs, Job_Test_Runtime $controller ): Settings_Page {
		return $this->assemble_page( $languages, $types, $jobs, $controller )[0];
	}

	private function assemble_page( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs, Job_Test_Runtime $controller ): array {
		$settings   = Explicit_Dependency_Test_Factory::settings();
		$operations = new Operations_Status( $jobs, $controller->runner );
		$commands   = new Settings_Commands( $languages->commands, $controller->controller, $types->activator->transitioner(), $settings, static fn(): bool => true );
		$page       = Settings_Page_Factory::assemble( $languages->catalog, $types->modes, $commands, new Type_Registry(), new Taxonomy_Registry(), Explicit_Dependency_Test_Factory::fields(), $operations, $controller->controller, $settings );
		return array( $page, $operations, $commands );
	}

	private function language_deletion_fixture(): array {
		$languages  = $this->seed_language_runtime( 'en' );
		$jobs       = Job_Store_Test_Factory::create();
		$types      = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$controller = Job_Runtime_Factory::create( $languages, $jobs, $types->modes, null, new Job_Runner( $jobs, Test_Service_Factory::database() ) );
		$commands   = new Settings_Commands( $languages->commands, $controller->controller, $types->activator->transitioner(), $languages->settings, static fn(): bool => true );
		return array( new Language_Deletion_Page( $languages->catalog, $languages->mutations, $commands ), $languages, $jobs );
	}

	private function with_attachment_fixture( callable $callback, bool $enable_attachment = true ): void {
		$languages = $this->seed_language_runtime( 'de' );
		$jobs      = Job_Store_Test_Factory::create();
		$types     = Test_Service_Factory::mode_runtime( $languages, $jobs );
		if ( $enable_attachment ) {
			$languages->commands->activate( 'en', false );
			$types->activator->activate_post_type( 'attachment' );
			delete_option( Job_Store::OPTION );
		}
		$controller = $this->attachment_controller( $languages, $types, $jobs );
		$controller->controller->register_hooks();
		$controller->scheduler->register_hooks();
		try {
			$callback( $languages, $types, $jobs, $controller );
		} finally {
			remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
			remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
		}
	}

	private function attachment_controller( Test_Language_Runtime $languages, Test_Mode_Runtime $types, Job_Store $jobs ): Job_Test_Runtime {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$lifecycle    = new Post_Language_Lifecycle( $types->modes, $languages->catalog, $languages->availability, Test_Service_Factory::database(), new Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$attachments  = Explicit_Dependency_Test_Factory::attachment_translator( $types->modes, $languages->catalog, $languages->availability, $translations, $lifecycle, Explicit_Dependency_Test_Factory::attachment_metadata( $translations ) );
		return Job_Runtime_Factory::create( $languages, $jobs, $types->modes, $attachments );
	}

	private function fill_job_store( Job_Store $jobs, int $count ): void {
		for ( $index = 1; $index <= $count; ++$index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
	}

	private function expect_runtime_rollback( callable $operation ): void {
		$before_settings = get_option( Test_Language_Runtime::OPTION );
		$before_jobs     = get_option( Job_Store::OPTION );
		$this->assert_throws( RuntimeException::class, $operation );
		self::assertSame( $before_settings, get_option( Test_Language_Runtime::OPTION ) );
		self::assertSame( $before_jobs, get_option( Job_Store::OPTION ) );
	}

	private function with_second_connection( callable $callback ): void {
		global $wpdb;
		$other_database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other_database->set_prefix( $wpdb->prefix );
		try {
			$this->without_test_transaction(
				static fn() => $callback( $other_database ),
				function (): void {
					delete_option( Test_Language_Runtime::OPTION );
					delete_option( Job_Store::OPTION );
					$this->clear_settings_caches();
				}
			);
		} finally {
			$other_database->close();
		}
	}

	private function clear_settings_caches(): void {
		foreach ( array( array( Test_Language_Runtime::OPTION, 'options' ), array( 'alloptions', 'options' ), array( 'notoptions', 'options' ), array( 'registry', Test_Language_Runtime::CACHE_GROUP ) ) as [ $key, $group ] ) {
			wp_cache_delete( $key, $group );
		}
	}

	private function content_mode_maps( array $linked_posts, array $linked_terms ): array {
		$post_registry = new Type_Registry();
		$term_registry = new Taxonomy_Registry();
		$post_modes    = array_fill_keys( array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'names' ), static fn( string $type ): bool => $post_registry->can_enable( $type ) ) ), 'off' );
		$term_modes    = array_fill_keys( array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'names' ), static fn( string $taxonomy ): bool => $term_registry->can_configure( $taxonomy ) ) ), 'off' );
		foreach ( $linked_posts as $type ) {
			$post_modes[ $type ] = 'linked';
		}
		foreach ( $linked_terms as $taxonomy ) {
			$term_modes[ $taxonomy ] = 'linked';
		}
		return array( $post_modes, $term_modes );
	}
}
