<?php
/**
 * Native multilingual settings integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__, 2 ) . '/support/Settings_Page_Factory.php';

use PressWOW\MultiLanguage\Admin\Admin_Assets;
use PressWOW\MultiLanguage\Admin\Language_Deletion_Page;
use PressWOW\MultiLanguage\Admin\Settings\Field_Target_Catalog;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Admin\Settings_Validator;
use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Settings\Settings_Authorization;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Settings_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_validator_sanitizes_field_selections_against_registered_capabilities(): void {
		$validator = new Settings_Validator();
		$result    = $validator->field_selections(
			array(
				'copy' => array( 'title', 'guid', '<script>' ),
				'link' => array( 'status', 'content' ),
			),
			array(
				'title'  => array(
					'copy' => true,
					'link' => false,
				),
				'status' => array(
					'copy' => true,
					'link' => true,
				),
			)
		);

		self::assertSame( array( 'title' ), $result['copy'] );
		self::assertSame( array( 'status' ), $result['link'] );
	}

	public function test_settings_page_has_four_native_tabs_and_no_wizard(): void {
		$page = Settings_Page_Factory::create(
			Test_Service_Factory::languages()
		);
		$page->register_settings();
		do_action( 'admin_menu' );
		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'pwmlang-settings__tabs', $html );
		foreach ( array( 'Languages', 'Content Types', 'Copy Rules', 'Background Tasks' ) as $label ) {
			self::assertStringContainsString( $label, $html );
		}
		self::assertStringNotContainsStringIgnoringCase( 'wizard', $html );
		self::assertStringContainsString( '_wpnonce', $html );
		self::assertStringContainsString( 'role="tablist"', $html );
		self::assertArrayHasKey( 'pwmlang_languages', $GLOBALS['wp_settings_sections'][ Settings_Page::MENU_SLUG . '-languages' ] ?? array() );
		self::assertNotEmpty( $GLOBALS['wp_settings_fields'][ Settings_Page::MENU_SLUG . '-languages' ]['pwmlang_languages'] ?? array() );
	}

	public function test_language_actions_use_independent_forms_and_non_add_buttons_skip_blank_required_fields(): void {
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->add( $this->language( 'en', 1 ) );
		$languages->set_default( 'de' );
		$page = Settings_Page_Factory::create( $languages );
		$page->register_settings();
		$_GET['tab'] = 'languages';
		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );

		self::assertSame( 1, substr_count( $html, '<form ' ) );
		self::assertStringNotContainsString( 'Save languages', $html );
		self::assertStringNotContainsString( 'language_settings_snapshot', $html );
		self::assertMatchesRegularExpression( '/class="button button-primary"[^>]*data-pwmlang-save-language="de"[^>]*>Done</', $html );
		self::assertStringContainsString( '<summary class="button button-primary">Add language</summary>', $html );
		self::assertStringContainsString( 'data-pwmlang-delete-language="en"', $html );
		self::assertMatchesRegularExpression( '/data-pwmlang-delete-language="de"[^>]*hidden/', $html );
		self::assertStringContainsString( 'Choose another default language before deleting this language.', $html );
		self::assertStringContainsString( 'data-pwmlang-language-order', $html );
		self::assertStringContainsString( 'data-pwmlang-language-settings', $html );
		self::assertStringContainsString( 'data-pwmlang-language-row="de"', $html );
		self::assertStringContainsString( 'data-pwmlang-language-editor="de"', $html );
		self::assertStringContainsString( 'name="language_order[]" value="de"', $html );
		self::assertStringNotContainsString( 'name="positions[de]"', $html );
		self::assertStringNotContainsString( 'aria-label="DE order"', $html );
		self::assertStringContainsString( 'class="pwmlang-flag-picker" aria-label="DE flag"', $html );
		self::assertMatchesRegularExpression( '/name="languages\[de\]\[flag\]" value="de"\s+checked/', $html );
		self::assertStringNotContainsString( '<select name="languages[de][flag]"', $html );
	}

	public function test_empty_language_page_offers_grouped_presets_without_an_empty_table(): void {
		$languages = Test_Service_Factory::languages();
		$page      = Settings_Page_Factory::create( $languages );
		$page->register_settings();
		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Add your first language', $html );
		self::assertStringNotContainsString( 'class="wp-list-table', $html );
		self::assertStringContainsString( '<optgroup label="German">', $html );
		self::assertStringContainsString( 'Switzerland', $html );
		self::assertSame( 12, substr_count( $html, 'type="radio" name="language[flag]"' ) );
		self::assertStringContainsString( 'class="pwmlang-flag-picker" aria-label="Flag"', $html );
		self::assertStringContainsString( '/assets/flags/de.svg', $html );
		self::assertStringNotContainsString( '<select name="language[flag]"', $html );

		$_POST['language'] = array(
			'preset' => 'de_de_ch',
			'active' => '1',
		);
		$page->process_action( 'languages', 'add_language' );

		self::assertSame( 'de_CH', $languages->get( 'de' )?->locale );
		self::assertSame( 'Deutsch', $languages->get( 'de' )?->native_name );
	}

	public function test_language_deletion_page_explains_reassignment_and_stages_the_existing_job(): void {
		[ $page, $languages, $jobs ] = $this->language_deletion_fixture();
		$_GET['language']            = 'de';
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		unset( $_GET['language'] );

		self::assertStringContainsString( 'Delete language', $html );
		self::assertStringContainsString( 'Move existing content to', $html );
		self::assertStringContainsString( 'Posts, pages, media, terms, and comments are preserved.', $html );
		self::assertStringContainsString( 'detached from that group', $html );
		self::assertStringContainsString( 'Language-specific option values are removed.', $html );
		self::assertStringContainsString( 'data-pwmlang-confirm-language-deletion', $html );
		self::assertMatchesRegularExpression( '/<option value="en">EN<\/option>/', $html );
		self::assertStringNotContainsString( '<option value="de">', $html );

		try {
			$page->process_deletion( 'de', '' );
			self::fail( 'Deletion without a replacement was accepted.' );
		} catch ( DomainException $error ) {
			self::assertStringContainsString( 'different active language', $error->getMessage() );
		}

		$page->process_deletion( 'de', 'en' );
		self::assertSame( 'deleting', $languages->mutations->mutation( 'de' )['state'] ?? null );
		self::assertFalse( $languages->catalog->get( 'de' )?->active ?? true );
		self::assertTrue(
			array_reduce(
				$jobs->all(),
				static fn( bool $found, Job $job ): bool => $found || 'language-delete' === $job->type(),
				false
			)
		);
	}

	public function test_language_deletion_page_rejects_default_missing_and_reserved_languages(): void {
		[ $page, $languages ] = $this->language_deletion_fixture();
		foreach ( array( 'en', 'zz' ) as $code ) {
			$_GET['language'] = $code;
			ob_start();
			$page->render();
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'data-pwmlang-confirm-language-deletion', $html );
			self::assertStringContainsString( 'notice-error', $html );
		}

		$languages->add( $this->language( 'it', 2 ) );
		$languages->mutations->plan_delete( 'de', 'it', 'reserved-delete' );
		$_GET['language'] = 'it';
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		unset( $_GET['language'] );

		self::assertStringContainsString( 'background language operation is running', $html );
		self::assertStringNotContainsString( 'data-pwmlang-confirm-language-deletion', $html );
	}

	public function test_field_page_displays_effective_defaults_and_unchanged_save_preserves_them(): void {
		[ $page, $types ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_post_type( 'attachment' );
		$_GET['tab'] = 'fields';
		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );

		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[post\\]\\[post\\]\\[copy\\]\\[\\]" value="title"(?=[^>]*checked)(?![^>]*disabled)[^>]*>/', $html );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[post\\]\\[post\\]\\[copy\\]\\[\\]" value="author"(?=[^>]*checked)(?![^>]*disabled)[^>]*>/', $html );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[post\\]\\[post\\]\\[link\\]\\[\\]" value="author"(?=[^>]*checked)(?![^>]*disabled)[^>]*>/', $html );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[post\\]\\[post\\]\\[copy\\]\\[\\]" value="status"(?![^>]*checked)[^>]*>/', $html );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[post\\]\\[post\\]\\[link\\]\\[\\]" value="status"(?![^>]*checked)[^>]*>/', $html );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="fields\\[attachment\\]\\[attachment\\]\\[link\\]\\[\\]" value="attached_file"(?=[^>]*checked)(?=[^>]*disabled)[^>]*>/', $html );
		$settings                                     = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections']['post']['page'] = array(
			'copy' => array( 'title', 'content', 'excerpt' ),
			'link' => array( 'status' ),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		$_POST['fields'] = array(
			'post' => array(
				'post' => array(
					'copy' => array( 'title', 'content', 'excerpt' ),
					'link' => array(),
				),
			),
		);
		$page->process_action( 'fields', 'save_fields' );
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		self::assertSame( array( 'title', 'content', 'excerpt' ), $settings['field_selections']['post']['post']['copy'] ?? null );
		self::assertSame( array( 'status' ), $settings['field_selections']['post']['page']['link'] ?? null );
	}

	public function test_field_target_catalog_owns_order_labels_and_available_definitions(): void {
		[ , $types ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_post_type( 'attachment' );
		$types->activator->activate_taxonomy( 'category' );

		$targets = ( new Field_Target_Catalog(
			$types->modes,
			Explicit_Dependency_Test_Factory::fields(),
			new Attachment_Field_Registry()
		) )->enabled_targets();

		self::assertSame(
			array(
				array( 'attachment', 'attachment', 'Media' ),
				array( 'post', 'post', 'Posts' ),
				array( 'term', 'category', 'Categories' ),
			),
			array_map(
				static fn( array $target ): array => array( $target['kind'], $target['type'], $target['label'] ),
				$targets
			)
		);
		self::assertArrayHasKey( 'attached_file', $targets[0]['definitions'] );
		self::assertArrayHasKey( 'title', $targets[1]['definitions'] );
		self::assertArrayHasKey( 'name', $targets[2]['definitions'] );
	}

	public function test_settings_actions_cover_language_crud_content_toggles_and_operation_controls(): void {
		[ $page, $types, $jobs, $controller, $operations ] = $this->page();
		$_POST['language']                                 = $this->language( 'de', 0 );
		$page->process_action( 'languages', 'add_language' );
		$_POST['language'] = $this->language( 'en', 1 );
		$page->process_action( 'languages', 'add_language' );
		$_POST['language'] = $this->language( 'it', 2 );
		$page->process_action( 'languages', 'add_language' );
		$_POST = array(
			'languages'                  => array(
				'de' => array_merge( $this->language( 'de', 0 ), array( 'locale' => 'de_DE' ) ),
				'en' => $this->language( 'en', 1 ),
				'it' => $this->language( 'it', 2 ),
			),
			'language_order'             => array( 'en', 'de', 'it' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'en',
			'language_settings_snapshot' => $this->current_language_snapshot(),
		);
		$page->process_action( 'languages', 'save_languages' );
		self::assertSame( 'de_DE', ( Test_Service_Factory::languages() )->get( 'de' )?->locale );
		self::assertSame( 'en', ( Test_Service_Factory::languages() )->default()?->code );
		self::assertSame( array( 'en', 'de', 'it' ), array_keys( ( Test_Service_Factory::languages() )->all() ) );
		self::assertFalse( ( Test_Service_Factory::languages() )->get( 'it' )?->active ?? true );

		[ $post_modes, $term_modes ] = $this->content_mode_maps(
			array( 'post', 'page' ),
			array( 'category', 'post_tag' )
		);
		$_POST                       = array(
			'post_type_modes' => $post_modes,
			'taxonomy_modes'  => $term_modes,
		);
		$page->process_action( 'content', 'save_content_types' );
		self::assertTrue( $types->modes->is_linked_post_type( 'post' ) );
		self::assertTrue( $types->modes->is_linked_post_type( 'page' ) );
		self::assertTrue( $types->modes->is_linked_taxonomy( 'category' ) );
		self::assertTrue( $types->modes->is_linked_taxonomy( 'post_tag' ) );

		$failed = Job::create( 'synthetic', array(), 'failed-admin-job' )->start()->record_error( 'failed', true );
		$jobs->save( $failed );
		ob_start();
		$operations->render();
		$failed_html = (string) ob_get_clean();
		self::assertStringContainsString( 'name="job_id" value="' . $failed->id() . '"', $failed_html );
		self::assertStringContainsString( 'name="pwmlang_action" value="retry_job"', $failed_html );
		self::assertTrue( $operations->retry( $failed->id() ) );
		$_POST = array(
			'languages'                  => array(
				'en' => $this->language( 'en', 0 ),
				'de' => array_merge(
					$this->language( 'de', 1 ),
					array(
						'code'   => 'fr',
						'locale' => 'de_DE',
					)
				),
				'it' => $this->language( 'it', 2 ),
			),
			'language_order'             => array( 'en', 'de', 'it' ),
			'active'                     => array( 'en', 'de' ),
			'default_language'           => 'en',
			'language_settings_snapshot' => $this->current_language_snapshot(),
		);
		$page->process_action( 'languages', 'save_languages' );
		$change = '';
		foreach ( $jobs->all() as $job ) {
			if ( 'language-code-change' === $job->type() ) {
				$change = $job->id();
			}
		}
		self::assertNotSame( '', $change );
		ob_start();
		$operations->render();
		$operation_html = (string) ob_get_clean();
		self::assertStringContainsString( 'name="job_id" value="' . $change . '"', $operation_html );
		self::assertStringContainsString( 'name="pwmlang_action" value="cancel_job"', $operation_html );
		self::assertStringContainsString( '_wpnonce', $operation_html );
		$delete_started = Job::create(
			'language-delete',
			array(
				'language'     => 'it',
				'replacement'  => 'en',
				'phase'        => 0,
				'phase_cursor' => 0,
			),
			'started-language-delete'
		)->start()->advance_with_payload(
			array(
				'language'     => 'it',
				'replacement'  => 'en',
				'phase'        => 1,
				'phase_cursor' => 1,
			),
			1,
			1,
			array(),
			false,
			1
		);
		$jobs->save( $delete_started );
		ob_start();
		$operations->render();
		$started_html = (string) ob_get_clean();
		self::assertStringContainsString( 'started-language-delete', $started_html );
		self::assertMatchesRegularExpression( '/<tr[^>]+data-pwmlang-job-id="started-language-delete"[^>]*>.*?<\/tr>/s', $started_html );
		preg_match( '/<tr[^>]+data-pwmlang-job-id="started-language-delete"[^>]*>(.*?)<\/tr>/s', $started_html, $started_job );
		self::assertStringNotContainsString( 'value="cancel_job"', $started_job[1] ?? '' );
		$_POST = array(
			'job_id'        => $change,
			'language_code' => 'de',
		);
		$page->process_action( 'operations', 'cancel_job' );
		self::assertSame( 'cancelling', ( Test_Service_Factory::languages() )->mutation( 'de' )['state'] ?? null );
		$_POST = array( 'replacement' => array( 'it' => 'en' ) );
		$page->process_action( 'languages', 'delete_it' );
		wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
		self::assertSame( 'deleting', ( Test_Service_Factory::languages() )->mutation( 'it' )['state'] ?? null );
	}

	public function test_content_mode_form_rejects_incomplete_and_extra_maps_atomically(): void {
		[ $page, $types ] = $this->page( true );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_taxonomy( 'category' );
		$post_registry          = new Type_Registry();
		$term_registry          = new Taxonomy_Registry();
		$post_modes             = array_fill_keys(
			array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'names' ), fn( string $type ): bool => $post_registry->can_enable( $type ) ) ),
			'off'
		);
		$term_modes             = array_fill_keys(
			array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'names' ), fn( string $taxonomy ): bool => $term_registry->can_configure( $taxonomy ) ) ),
			'off'
		);
		$post_modes['post']     = 'linked';
		$term_modes['category'] = 'linked';
		$before                 = get_option( Test_Language_Runtime::OPTION );

		$missing_post = $post_modes;
		unset( $missing_post[ array_key_first( $missing_post ) ] );
		$missing_term = $term_modes;
		unset( $missing_term[ array_key_first( $missing_term ) ] );
		$extra_post                    = $post_modes;
		$extra_post['pwmlang_unknown'] = 'linked';
		$extra_term                    = $term_modes;
		$extra_term['pwmlang_unknown'] = 'linked';
		$invalid_maps                  = array(
			array( $missing_post, $term_modes ),
			array( $post_modes, $missing_term ),
			array( $extra_post, $term_modes ),
			array( $post_modes, $extra_term ),
		);

		foreach ( $invalid_maps as [ $posts, $terms ] ) {
			$_POST = array(
				'post_type_modes' => $posts,
				'taxonomy_modes'  => $terms,
			);
			try {
				$page->process_action( 'content', 'save_content_types' );
				self::fail( 'An incomplete or extra content-mode map was accepted.' );
			} catch ( DomainException ) {
				self::assertSame( $before, get_option( Test_Language_Runtime::OPTION ) );
			}
		}
	}

	public function test_content_mode_batch_prevalidates_every_transition_before_writing(): void {
		register_post_type(
			'pwml_classic',
			array(
				'show_ui'      => true,
				'show_in_rest' => false,
				'supports'     => array( 'editor' ),
			)
		);
		try {
			[ $page, $types ]            = $this->page( true );
			[ $post_modes, $term_modes ] = $this->content_mode_maps( array( 'post', 'pwml_classic' ), array() );
			$before                      = get_option( Test_Language_Runtime::OPTION );
			$_POST                       = array(
				'post_type_modes' => $post_modes,
				'taxonomy_modes'  => $term_modes,
			);

			try {
				$page->process_action( 'content', 'save_content_types' );
				self::fail( 'A late invalid content transition was accepted.' );
			} catch ( DomainException ) {
				self::assertSame( $before, get_option( Test_Language_Runtime::OPTION ) );
				self::assertFalse( $types->modes->is_linked_post_type( 'post' ) );
			}
		} finally {
			unregister_post_type( 'pwml_classic' );
		}
	}

	public function test_content_mode_batch_reports_exact_completed_identifiers_on_apply_failure(): void {
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->set_default( 'de' );
		$jobs     = Job_Store_Test_Factory::create();
		$settings = Explicit_Dependency_Test_Factory::settings();
		$modes    = Test_Service_Factory::modes( settings_repository: $settings );
		$linked   = Test_Service_Factory::linked_activator(
			$languages,
			$jobs,
			after_type_lock: static function ( string $kind, string $identifier ): void {
				if ( 'term' === $kind && 'category' === $identifier ) {
					throw new RuntimeException( 'Injected taxonomy transition failure.' );
				}
			},
			settings_repository: $settings,
			modes: $modes
		);
		$runtime  = Job_Runtime_Factory::create( $languages, $jobs, $modes );
		$commands = new Settings_Commands(
			new Settings_Authorization( static fn(): bool => true ),
			$languages->commands,
			$runtime->controller,
			$linked->transitioner(),
			$settings
		);

		try {
			$commands->transition_content_modes(
				array( 'post' => Content_Mode::LINKED ),
				array( 'category' => Content_Mode::LINKED )
			);
			self::fail( 'An injected content transition failure was ignored.' );
		} catch ( DomainException $error ) {
			self::assertStringContainsString( 'Completed: post:post.', $error->getMessage() );
			self::assertTrue( $modes->is_linked_post_type( 'post' ) );
			self::assertFalse( $modes->is_linked_taxonomy( 'category' ) );
		}
	}

	public function test_language_save_is_all_or_nothing_when_late_validation_fails(): void {
		[ $page ] = $this->page( true );
		$before   = get_option( Test_Language_Runtime::OPTION );
		$_POST    = array(
			'languages'                  => array(
				'de' => array_merge( $this->language( 'de', 0 ), array( 'name' => 'Must not persist' ) ),
				'en' => $this->language( 'en', 1 ),
			),
			'language_order'             => array( 'de', 'en' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'xx',
			'language_settings_snapshot' => $this->current_language_snapshot(),
		);

		try {
			$page->process_action( 'languages', 'save_languages' );
			self::fail( 'An invalid default was accepted.' );
		} catch ( DomainException ) {
			self::assertSame( $before, get_option( Test_Language_Runtime::OPTION ) );
		}
	}

	public function test_stale_language_form_rejects_disjoint_field_edit_without_changing_settings_or_jobs(): void {
		[ $page, , $jobs ] = $this->page( true );
		$stale_snapshot    = $this->current_language_snapshot();
		$_POST             = array(
			'languages'                  => array(
				'de' => $this->language( 'de', 0 ),
				'en' => array_merge( $this->language( 'en', 1 ), array( 'name' => 'English Concurrent A' ) ),
			),
			'language_order'             => array( 'de', 'en' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'de',
			'language_settings_snapshot' => $stale_snapshot,
		);
		$page->process_action( 'languages', 'save_languages' );
		$after_first_save = get_option( Test_Language_Runtime::OPTION );
		$jobs_after_first = $jobs->all();

		$_POST = array(
			'languages'                  => array(
				'de' => $this->language( 'de', 0 ),
				'en' => array_merge( $this->language( 'en', 1 ), array( 'native_name' => 'English Concurrent B' ) ),
			),
			'language_order'             => array( 'de', 'en' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'de',
			'language_settings_snapshot' => $stale_snapshot,
		);

		try {
			$page->process_action( 'languages', 'save_languages' );
			self::fail( 'A stale language settings form was accepted.' );
		} catch ( DomainException $error ) {
			self::assertStringContainsString( 'Reload the page', $error->getMessage() );
			self::assertSame( $after_first_save, get_option( Test_Language_Runtime::OPTION ) );
			self::assertSame( $jobs_after_first, $jobs->all() );
			self::assertSame( 'English Concurrent A', $after_first_save['languages']['en']['name'] ?? null );
			self::assertSame( 'EN', $after_first_save['languages']['en']['native_name'] ?? null );
		}
	}

	public function test_language_save_rolls_back_registry_and_jobs_when_job_capacity_fails(): void {
		[ $page, , $jobs ] = $this->page( true );
		foreach ( range( 1, Job_Store::JOB_LIMIT ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$before_settings = get_option( Test_Language_Runtime::OPTION );
		$before_jobs     = get_option( Job_Store::OPTION );
		$_POST           = array(
			'languages'                  => array(
				'de' => array_merge(
					$this->language( 'de', 0 ),
					array(
						'name' => 'Must roll back',
						'code' => 'fr',
					)
				),
				'en' => $this->language( 'en', 1 ),
			),
			'language_order'             => array( 'de', 'en' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'de',
			'language_settings_snapshot' => $this->current_language_snapshot(),
		);

		try {
			$page->process_action( 'languages', 'save_languages' );
			self::fail( 'A full job store accepted a code-change batch.' );
		} catch ( RuntimeException ) {
			self::assertSame( $before_settings, get_option( Test_Language_Runtime::OPTION ) );
			self::assertSame( $before_jobs, get_option( Job_Store::OPTION ) );
		}
	}

	public function test_mixed_code_change_and_activation_reserves_attachment_work_before_committing(): void {
		[ $languages, $types, $jobs, $controller ] = $this->attachment_job_fixture();
		foreach ( range( 1, Job_Store::JOB_LIMIT - 1 ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$before_settings = get_option( Test_Language_Runtime::OPTION );
		$before_jobs     = get_option( Job_Store::OPTION );

		try {
			$controller->controller->apply_language_settings(
				array(
					'de' => array_merge( $this->language( 'de', 0 ), array( 'code' => 'fr' ) ),
					'en' => $this->language( 'en', 1 ),
				),
				array( 'de', 'en' ),
				array( 'de', 'en' ),
				'de',
				array( 'de' => 'fr' ),
				$this->current_language_snapshot()
			);
			self::fail( 'A settings batch committed before reserving all attachment work.' );
		} catch ( RuntimeException ) {
			self::assertSame( $before_settings, get_option( Test_Language_Runtime::OPTION ) );
			self::assertSame( $before_jobs, get_option( Job_Store::OPTION ) );
			self::assertFalse( $languages->get( 'en' )?->active ?? true );
			self::assertNull( $languages->mutation( 'de' ) );
		} finally {
			remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
			remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
			unset( $types );
		}
	}

	public function test_mixed_code_change_and_activation_commits_one_attachment_job(): void {
		[ , $types, $jobs, $controller ] = $this->attachment_job_fixture();

		$controller->controller->apply_language_settings(
			array(
				'de' => array_merge( $this->language( 'de', 0 ), array( 'code' => 'fr' ) ),
				'en' => $this->language( 'en', 1 ),
			),
			array( 'de', 'en' ),
			array( 'de', 'en' ),
			'de',
			array( 'de' => 'fr' ),
			$this->current_language_snapshot()
		);

		$type_counts = array_count_values( array_map( static fn( Job $job ): string => $job->type(), $jobs->all() ) );
		self::assertSame( 1, $type_counts['language-code-change'] ?? 0 );
		self::assertSame( 1, $type_counts['new-language-attachment'] ?? 0 );
		self::assertSame( 'en', $jobs->find_active( 'new-language-attachment', 'language', 'en' )?->payload()['language'] ?? null );
		remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
		remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
		unset( $types );
	}

	public function test_enabling_attachment_preflights_all_active_language_jobs(): void {
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->add( $this->language( 'en', 1 ) );
		$languages->set_default( 'de' );
		$jobs       = Job_Store_Test_Factory::create();
		$types      = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$controller = $this->attachment_controller( $languages, $types, $jobs );
		$controller->controller->register_hooks();
		$controller->scheduler->register_hooks();
		foreach ( range( 1, Job_Store::JOB_LIMIT - 1 ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$before_settings = get_option( Test_Language_Runtime::OPTION );
		$before_jobs     = get_option( Job_Store::OPTION );

		try {
			$types->activator->activate_post_type( 'attachment' );
			self::fail( 'Attachment support committed before reserving every active-language job.' );
		} catch ( RuntimeException ) {
			self::assertSame( $before_settings, get_option( Test_Language_Runtime::OPTION ) );
			self::assertSame( $before_jobs, get_option( Job_Store::OPTION ) );
			self::assertFalse( $types->modes->is_linked_post_type( 'attachment' ) );
		} finally {
			remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
			remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
		}
	}

	public function test_admin_active_language_add_rolls_back_when_attachment_job_store_is_full(): void {
		[ $languages, $types, $jobs, $controller ] = $this->attachment_job_fixture();
		foreach ( range( 1, Job_Store::JOB_LIMIT ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$page            = $this->settings_page( $languages, $types, $jobs, $controller );
		$before_settings = get_option( Test_Language_Runtime::OPTION );
		$before_jobs     = get_option( Job_Store::OPTION );
		$_POST           = array( 'language' => $this->language( 'fr', 2 ) );

		try {
			$page->process_action( 'languages', 'add_language' );
			self::fail( 'An active language committed without its attachment reservation.' );
		} catch ( RuntimeException ) {
			self::assertSame( $before_settings, get_option( Test_Language_Runtime::OPTION ) );
			self::assertSame( $before_jobs, get_option( Job_Store::OPTION ) );
			self::assertNull( $languages->get( 'fr' ) );
		} finally {
			remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
			remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
		}
	}

	public function test_rest_activation_rolls_back_when_attachment_job_store_is_full(): void {
		global $wp_rest_server;
		[ $languages, , $jobs, $controller ] = $this->attachment_job_fixture();
		foreach ( range( 1, Job_Store::JOB_LIMIT ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'action' => 'activate_language',
				'code'   => 'en',
				'active' => true,
			)
		);
		$response = rest_do_request( $request );

		self::assertSame( 500, $response->get_status() );
		self::assertFalse( $languages->get( 'en' )?->active ?? true );
		self::assertCount( Job_Store::JOB_LIMIT, $jobs->all() );
		$wp_rest_server = null;
		remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
		remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
	}

	public function test_inactive_admin_add_uses_no_attachment_capacity(): void {
		[ $languages, $types, $jobs, $controller ] = $this->attachment_job_fixture();
		foreach ( range( 1, Job_Store::JOB_LIMIT ) as $index ) {
			$jobs->save( Job::create( 'capacity', array( 'index' => $index ), 'capacity-' . $index ) );
		}
		$input           = $this->language( 'fr', 2 );
		$input['active'] = false;
		$_POST           = array( 'language' => $input );
		$this->settings_page( $languages, $types, $jobs, $controller )->process_action( 'languages', 'add_language' );

		self::assertFalse( $languages->get( 'fr' )?->active ?? true );
		self::assertCount( Job_Store::JOB_LIMIT, $jobs->all() );
		self::assertNull( $jobs->find_active( 'new-language-attachment', 'language', 'fr' ) );
		remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
		remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
	}

	public function test_admin_and_rest_active_language_mutations_each_reserve_exactly_one_job(): void {
		global $wp_rest_server;
		[ $languages, $types, $jobs, $controller ] = $this->attachment_job_fixture();
		$_POST                                     = array( 'language' => $this->language( 'fr', 2 ) );
		$this->settings_page( $languages, $types, $jobs, $controller )->process_action( 'languages', 'add_language' );

		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
		$add = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$add->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$add->set_body_params(
			array(
				'action'   => 'add_language',
				'language' => $this->language( 'it', 3 ),
			)
		);
		self::assertSame( 200, rest_do_request( $add )->get_status() );

		$activate = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$activate->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$activate->set_body_params(
			array(
				'action' => 'activate_language',
				'code'   => 'en',
				'active' => true,
			)
		);
		self::assertSame( 200, rest_do_request( $activate )->get_status() );

		foreach ( array( 'fr', 'it', 'en' ) as $code ) {
			$count = 0;
			foreach ( $jobs->all() as $job ) {
				if ( 'new-language-attachment' === $job->type() && ( $job->payload()['language'] ?? '' ) === $code ) {
					++$count;
				}
			}
			self::assertSame( 1, $count, $code );
		}
		$wp_rest_server = null;
		remove_action( 'added_option', array( $controller->scheduler, 'option_added' ), 10 );
		remove_action( 'updated_option', array( $controller->scheduler, 'option_updated' ), 10 );
	}

	public function test_concurrent_active_add_rolls_back_its_attachment_reservation(): void {
		global $wpdb;
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->set_default( 'de' );
		$jobs  = Job_Store_Test_Factory::create();
		$types = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$types->activator->activate_post_type( 'attachment' );
		delete_option( Job_Store::OPTION );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$other_database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other_database->set_prefix( $wpdb->prefix );
		$query              = $other_database->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
			$other_database->options,
			Test_Language_Runtime::OPTION
		);
		$concurrent_setting = maybe_unserialize( (string) $other_database->get_var( $query ) );
		self::assertIsArray( $concurrent_setting );
		$concurrent_setting['languages']['en'] = $this->language( 'en', 1 );
		$interleaved                           = false;
		$writer                                = Test_Service_Factory::languages(
			$wpdb,
			function () use ( &$interleaved, $other_database, $concurrent_setting ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				$updated     = $other_database->update(
					$other_database->options,
					array( 'option_value' => maybe_serialize( $concurrent_setting ) ),
					array( 'option_name' => Test_Language_Runtime::OPTION )
				);
				if ( 1 !== $updated ) {
					throw new RuntimeException( 'The concurrent language writer did not commit.' );
				}
			}
		);
		$types                                 = Test_Service_Factory::mode_runtime( $writer, $jobs );
		$controller                            = $this->attachment_controller( $writer, $types, $jobs );

		try {
			try {
				$controller->controller->add_language( $this->language( 'en', 1 ) );
				self::fail( 'A stale active add overwrote the concurrent language.' );
			} catch ( DomainException ) {
				wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
				$fresh = Test_Service_Factory::languages();
				self::assertTrue( $interleaved );
				self::assertNotNull( $fresh->get( 'en' ) );
				self::assertSame( array(), get_option( Job_Store::OPTION, array() ) );
			}
		} finally {
			$other_database->close();
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_concurrent_registry_change_aborts_complete_batch_without_orphaning_jobs(): void {
		global $wpdb;
		$seed = Test_Service_Factory::languages();
		$seed->add( $this->language( 'de', 0 ) );
		$seed->add( $this->language( 'en', 1 ) );
		$seed->set_default( 'de' );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$other_database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other_database->set_prefix( $wpdb->prefix );
		$concurrent  = Test_Service_Factory::languages( $other_database );
		$interleaved = false;
		$writer      = Test_Service_Factory::languages(
			$wpdb,
			function () use ( &$interleaved, $concurrent ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				$concurrent->add( $this->language( 'fr', 2 ) );
			}
		);
		$page        = Settings_Page_Factory::create( $writer );
		$before_jobs = get_option( Job_Store::OPTION, array() );
		$_POST       = array(
			'languages'                  => array(
				'de' => array_merge(
					$this->language( 'de', 0 ),
					array(
						'name' => 'Stale batch',
						'code' => 'it',
					)
				),
				'en' => $this->language( 'en', 1 ),
			),
			'language_order'             => array( 'de', 'en' ),
			'active'                     => array( 'de', 'en' ),
			'default_language'           => 'de',
			'language_settings_snapshot' => $this->current_language_snapshot(),
		);

		try {
			try {
				$page->process_action( 'languages', 'save_languages' );
				self::fail( 'A stale complete form overwrote a concurrently added language.' );
			} catch ( DomainException ) {
				// The simulated second request cannot invalidate this process's non-persistent option cache.
				wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
				$fresh = Test_Service_Factory::languages();
				self::assertTrue( $interleaved );
				self::assertNotNull( $fresh->get( 'fr' ) );
				self::assertSame( 'DE', $fresh->get( 'de' )?->name );
				self::assertNull( $fresh->mutation( 'de' ) );
				self::assertSame( $before_jobs, get_option( Job_Store::OPTION, array() ) );
			}
		} finally {
			$other_database->close();
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_concurrent_registry_change_rolls_back_code_and_attachment_jobs_together(): void {
		global $wpdb;
		$seed = Test_Service_Factory::languages();
		$seed->add( $this->language( 'de', 0 ) );
		$seed->add( $this->language( 'en', 1 ) );
		$seed->set_default( 'de' );
		$seed->activate( 'en', false );
		$jobs  = Job_Store_Test_Factory::create();
		$types = Test_Service_Factory::mode_runtime( $seed, $jobs );
		$types->activator->activate_post_type( 'attachment' );
		delete_option( Job_Store::OPTION );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$other_database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other_database->set_prefix( $wpdb->prefix );
		$concurrent  = Test_Service_Factory::languages( $other_database );
		$interleaved = false;
		$writer      = Test_Service_Factory::languages(
			$wpdb,
			function () use ( &$interleaved, $concurrent ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				$concurrent->add( $this->language( 'fr', 2 ) );
			}
		);
		$types       = Test_Service_Factory::mode_runtime( $writer, $jobs );
		$controller  = $this->attachment_controller( $writer, $types, $jobs );
		$before_jobs = get_option( Job_Store::OPTION, array() );

		try {
			try {
				$controller->controller->apply_language_settings(
					array(
						'de' => array_merge( $this->language( 'de', 0 ), array( 'code' => 'it' ) ),
						'en' => $this->language( 'en', 1 ),
					),
					array( 'de', 'en' ),
					array( 'de', 'en' ),
					'de',
					array( 'de' => 'it' ),
					$this->current_language_snapshot()
				);
				self::fail( 'A stale mixed job batch overwrote a concurrent registry change.' );
			} catch ( DomainException ) {
				// The process-global production observer uses the primary test connection.
				// Clear its stale request cache before verifying the committed second connection.
				wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
				$fresh = Test_Service_Factory::languages();
				self::assertTrue( $interleaved );
				self::assertNotNull( $fresh->get( 'fr' ) );
				self::assertFalse( $fresh->get( 'en' )?->active ?? true );
				self::assertNull( $fresh->mutation( 'de' ) );
				self::assertSame( $before_jobs, get_option( Job_Store::OPTION, array() ) );
			}
		} finally {
			$other_database->close();
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_settings_save_rejects_missing_capability_and_invalid_nonce(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Deliberately exercises missing and invalid nonce branches.
		[ $page ]         = $this->page( true );
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		try {
			$_POST    = array(
				'tab'            => 'content',
				'pwmlang_action' => 'save_content_types',
			);
			$_REQUEST = $_POST;
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			try {
				$page->handle_save();
				self::fail( 'A subscriber saved multilingual settings.' );
			} catch ( WPDieException ) {
				self::assertTrue( true );
			}

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$_REQUEST['_wpnonce'] = 'invalid';
			$_POST['_wpnonce']    = 'invalid';
			try {
				$page->handle_save();
				self::fail( 'An invalid settings nonce was accepted.' );
			} catch ( WPDieException ) {
				self::assertTrue( true );
			}
		} finally {
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	public function test_settings_assets_are_scoped_to_plugin_page(): void {
		$assets = new Admin_Assets( Test_Service_Factory::modes() );
		$assets->enqueue( 'settings_page_other' );
		self::assertFalse( wp_style_is( 'pwmlang-admin', 'enqueued' ) );

		$assets->enqueue( 'settings_page_pwmlang-settings' );
		self::assertTrue( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertTrue( wp_script_is( 'pwmlang-settings', 'enqueued' ) );
		self::assertContains( 'jquery-ui-sortable', wp_scripts()->registered['pwmlang-settings']->deps );
		$data = (string) wp_scripts()->get_data( 'pwmlang-settings', 'data' );
		self::assertStringContainsString( 'settingsPath', $data );
		self::assertStringContainsString( 'deleteConfirmMessage', $data );

		wp_dequeue_style( 'pwmlang-admin' );
		wp_dequeue_script( 'pwmlang-settings' );
		$assets->enqueue( 'admin_page_pwmlang-delete-language' );
		self::assertTrue( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertTrue( wp_script_is( 'pwmlang-settings', 'enqueued' ) );
	}

	public function test_list_assets_are_scoped_to_enabled_post_term_media_and_comment_screens(): void {
		[ , $types ] = $this->page( true );
		$assets      = new Admin_Assets( $types->modes );
		$types->activator->activate_post_type( 'post' );
		$types->activator->activate_taxonomy( 'category' );
		set_current_screen( 'edit-post' );
		$assets->enqueue( 'edit.php' );
		self::assertTrue( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertTrue( wp_script_is( 'pwmlang-admin-list', 'enqueued' ) );
		$script = wp_scripts()->registered['pwmlang-admin-list'];
		self::assertContains( 'inline-edit-post', $script->deps );
		$data = (string) wp_scripts()->get_data( 'pwmlang-admin-list', 'data' );
		self::assertStringContainsString( 'linkedTaxonomies', $data );
		self::assertStringContainsString( 'category', $data );
		self::assertStringContainsString( 'selected posts use different languages', $data );
		self::assertStringContainsString( 'post language could not be determined', $data );
		self::assertStringContainsString( 'pwmlang-list-screen', $assets->admin_body_class( 'wp-admin' ) );

		wp_dequeue_style( 'pwmlang-admin' );
		wp_dequeue_script( 'pwmlang-admin-list' );
		set_current_screen( 'edit-category' );
		$assets->enqueue( 'edit-tags.php' );
		self::assertTrue( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertTrue( wp_script_is( 'pwmlang-admin-list', 'enqueued' ) );

		wp_dequeue_style( 'pwmlang-admin' );
		wp_dequeue_script( 'pwmlang-admin-list' );
		$types->activator->activate_post_type( 'attachment' );
		set_current_screen( 'upload' );
		$assets->enqueue( 'upload.php' );
		self::assertTrue( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertTrue( wp_script_is( 'pwmlang-admin-list', 'enqueued' ) );

		wp_dequeue_style( 'pwmlang-admin' );
		wp_dequeue_script( 'pwmlang-admin-list' );
		set_current_screen( 'dashboard' );
		$assets->enqueue( 'index.php' );
		self::assertFalse( wp_style_is( 'pwmlang-admin', 'enqueued' ) );
		self::assertFalse( wp_script_is( 'pwmlang-admin-list', 'enqueued' ) );
	}

	/** @return array{Settings_Page, Test_Mode_Runtime, Job_Store, Job_Test_Runtime, Operations_Status} */
	private function page( bool $seed_languages = false ): array {
		$languages = Test_Service_Factory::languages();
		if ( $seed_languages ) {
			$languages->add( $this->language( 'de', 0 ) );
			$languages->add( $this->language( 'en', 1 ) );
			$languages->set_default( 'de' );
		}
		$jobs       = Job_Store_Test_Factory::create();
		$runner     = new Job_Runner( $jobs, Test_Service_Factory::database() );
		$types      = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$controller = Job_Runtime_Factory::create( $languages, $jobs, $types->modes, null, $runner );
		$operations = new Operations_Status( $jobs, $runner );
		$settings   = Explicit_Dependency_Test_Factory::settings();
		$commands   = new Settings_Commands(
			new Settings_Authorization( static fn(): bool => true ),
			$languages->commands,
			$controller->controller,
			$types->activator->transitioner(),
			$settings
		);
		$page       = Settings_Page_Factory::assemble(
			$languages->catalog,
			$types->modes,
			$commands,
			new Type_Registry(),
			new Taxonomy_Registry(),
			Explicit_Dependency_Test_Factory::fields(),
			new Attachment_Field_Registry(),
			$operations,
			$controller->controller,
			$settings
		);

		return array( $page, $types, $jobs, $controller, $operations );
	}

	/** @return array{Language_Deletion_Page, Test_Language_Runtime, Job_Store} */
	private function language_deletion_fixture(): array {
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->add( $this->language( 'en', 1 ) );
		$languages->set_default( 'en' );
		$jobs       = Job_Store_Test_Factory::create();
		$runner     = new Job_Runner( $jobs, Test_Service_Factory::database() );
		$types      = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$controller = Job_Runtime_Factory::create( $languages, $jobs, $types->modes, null, $runner );
		$commands   = new Settings_Commands(
			new Settings_Authorization( static fn(): bool => true ),
			$languages->commands,
			$controller->controller,
			$types->activator->transitioner(),
			$languages->settings
		);

		return array(
			new Language_Deletion_Page( $languages->catalog, $languages->mutations, $commands ),
			$languages,
			$jobs,
		);
	}

	/**
	 * @return array{Test_Language_Runtime, Test_Mode_Runtime, Job_Store, Job_Test_Runtime}
	 */
	private function attachment_job_fixture(): array {
		$languages = Test_Service_Factory::languages();
		$languages->add( $this->language( 'de', 0 ) );
		$languages->add( $this->language( 'en', 1 ) );
		$languages->set_default( 'de' );
		$languages->activate( 'en', false );
		$jobs  = Job_Store_Test_Factory::create();
		$types = Test_Service_Factory::mode_runtime( $languages, $jobs );
		$types->activator->activate_post_type( 'attachment' );
		delete_option( Job_Store::OPTION );

		$controller = $this->attachment_controller( $languages, $types, $jobs );
		$controller->controller->register_hooks();
		$controller->scheduler->register_hooks();

		return array( $languages, $types, $jobs, $controller );
	}

	private function attachment_controller(
		Test_Language_Runtime $languages,
		Test_Mode_Runtime $types,
		Job_Store $jobs
	): Job_Test_Runtime {
		$translations = Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts(), $languages->catalog, $languages->availability, new Cache_Versions() );
		$metadata     = Explicit_Dependency_Test_Factory::attachment_metadata( $translations, new Attachment_Field_Registry() );
		$attachments  = Explicit_Dependency_Test_Factory::attachment_translator(
			$types->modes,
			$languages->catalog,
			$languages->availability,
			$translations,
			new Post_Language_Lifecycle( $types->modes, $languages->catalog, $languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) ),
			$metadata
		);

		return Job_Runtime_Factory::create( $languages, $jobs, $types->modes, $attachments );
	}

	private function settings_page(
		Test_Language_Runtime $languages,
		Test_Mode_Runtime $types,
		Job_Store $jobs,
		Job_Test_Runtime $controller
	): Settings_Page {
		$settings = Explicit_Dependency_Test_Factory::settings();
		$commands = new Settings_Commands(
			new Settings_Authorization( static fn(): bool => true ),
			$languages->commands,
			$controller->controller,
			$types->activator->transitioner(),
			$settings
		);
		return Settings_Page_Factory::assemble(
			$languages->catalog,
			$types->modes,
			$commands,
			new Type_Registry(),
			new Taxonomy_Registry(),
			Explicit_Dependency_Test_Factory::fields(),
			new Attachment_Field_Registry(),
			new Operations_Status( $jobs, $controller->runner ),
			$controller->controller,
			$settings
		);
	}

	/**
	 * @param array<int,string> $linked_posts Linked post types.
	 * @param array<int,string> $linked_terms Linked taxonomies.
	 * @return array{array<string,string>,array<string,string>}
	 */
	private function content_mode_maps( array $linked_posts, array $linked_terms ): array {
		$post_registry = new Type_Registry();
		$term_registry = new Taxonomy_Registry();
		$post_modes    = array_fill_keys(
			array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'names' ), fn( string $type ): bool => $post_registry->can_enable( $type ) ) ),
			'off'
		);
		$term_modes    = array_fill_keys(
			array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'names' ), fn( string $taxonomy ): bool => $term_registry->can_configure( $taxonomy ) ) ),
			'off'
		);
		foreach ( $linked_posts as $type ) {
			$post_modes[ $type ] = 'linked';
		}
		foreach ( $linked_terms as $taxonomy ) {
			$term_modes[ $taxonomy ] = 'linked';
		}

		return array( $post_modes, $term_modes );
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_CH',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	private function current_language_snapshot(): string {
		return Language_Commands::snapshot_token(
			Explicit_Dependency_Test_Factory::settings()->read_fresh()
		);
	}
}
