<?php
/**
 * Multilingual type enablement integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

/**
 * Verifies eligible types, explicit state, and insertion-time language writes.
 */
final class Linked_Mode_Transition_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Job_Store $jobs;

	private Content_Mode_Registry $modes;

	private Test_Linked_Mode_Runtime $activator;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		\PressWOW\MultiLanguage\Jobs\Job_Store::clear_locks( Test_Service_Factory::database() );
		wp_cache_flush();
		$this->languages = Test_Service_Factory::languages();
		$this->jobs      = Job_Store_Test_Factory::create();
		$this->modes     = Test_Service_Factory::modes();
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->modes );
	}

	public function tear_down(): void {
		unregister_post_type( 'pwml_classic' );
		unregister_post_type( 'pwml_internal' );
		unregister_post_type( 'pwml_supported' );
		unregister_taxonomy( 'pwml_topic' );
		parent::tear_down();
	}

	public function test_activation_is_inert_and_registration_contracts_are_detected(): void {
		pwmlang_activate();
		self::assertSame( array(), $this->modes->linked_post_types() );
		self::assertSame( array(), $this->modes->linked_taxonomies() );

		register_post_type(
			'pwml_supported',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'multilanguage' ),
			)
		);
		register_taxonomy(
			'pwml_topic',
			'post',
			array(
				'public'        => true,
				'show_in_rest'  => true,
				'multilanguage' => true,
			)
		);

		self::assertTrue( ( new Type_Registry() )->registration_opted_in( 'pwml_supported' ) );
		self::assertTrue( ( new Taxonomy_Registry() )->registration_opted_in( 'pwml_topic' ) );
		self::assertSame( array(), $this->modes->linked_post_types() );
	}

	public function test_registration_opt_ins_materialize_only_after_a_default_exists(): void {
		register_post_type(
			'pwml_supported',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'multilanguage' ),
			)
		);
		register_taxonomy(
			'pwml_topic',
			'post',
			array(
				'public'        => true,
				'show_ui'       => true,
				'multilanguage' => true,
			)
		);

		$this->activator->synchronize_registration_opt_ins();
		self::assertSame( array(), $this->modes->linked_post_types() );

		$this->add_default_language();
		$this->activator->synchronize_registration_opt_ins();

		self::assertSame( array( 'pwml_supported' ), $this->modes->linked_post_types() );
		self::assertSame( array( 'pwml_topic' ), $this->modes->linked_taxonomies() );
	}

	public function test_default_and_block_editor_are_required_but_internal_gutenberg_types_have_an_explicit_seam(): void {
		register_post_type(
			'pwml_classic',
			array(
				'public'       => true,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		register_post_type(
			'pwml_internal',
			array(
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor' ),
			)
		);

		try {
			$this->activator->activate_post_type( 'post' );
			self::fail( 'A type was enabled without a default language.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		$this->add_default_language();

		try {
			$this->activator->activate_post_type( 'pwml_classic' );
			self::fail( 'A classic-editor type was enabled for translation editing.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		$this->activator->activate_post_type( 'pwml_internal', true );
		self::assertSame( array( 'pwml_internal' ), $this->modes->linked_post_types() );
		self::assertTrue( $this->activator->is_internal_gutenberg_type( 'pwml_internal' ) );
	}

	public function test_enabling_and_disabling_preserves_existing_language_data(): void {
		global $wpdb;

		$this->add_default_language();
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => '[de]Roh[/de][en]Raw[/en]',
				'post_content' => '[de]Inhalt[/de][en]Content[/en]',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $post_id ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_post_translations',
			array(
				'group_id'   => wp_generate_uuid4(),
				'post_id'    => $post_id,
				'language'   => 'en',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$raw_before = get_post( $post_id );

		$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
		self::assertContains( 'post', $this->modes->linked_post_types() );
		self::assertTrue( $this->activator->is_backfilling_post_type( 'post' ) );

		$this->activator->transition_post_type( 'post', Content_Mode::INTEGRATED );
		self::assertNotContains( 'post', $this->modes->linked_post_types() );
		self::assertSame( Content_Mode::INTEGRATED, $this->modes->post_mode( 'post' ) );
		self::assertSame( '', $this->activator->backfill_job_id( 'post' ) );
		$this->activator->transition_post_type( 'post', null );
		self::assertNull( $this->modes->post_mode( 'post' ) );
		$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
		self::assertSame( Content_Mode::LINKED, $this->modes->post_mode( 'post' ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) );
		self::assertSame(
			1,
			(int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE post_id = %d',
					$wpdb->prefix . 'pwmlang_post_translations',
					$post_id
				)
			)
		);
		$raw_after = get_post( $post_id );
		self::assertSame( $raw_before->post_title, $raw_after->post_title );
		self::assertSame( $raw_before->post_content, $raw_after->post_content );
	}

	public function test_taxonomy_mode_transitions_preserve_raw_fields_and_existing_membership(): void {
		global $wpdb;

		$this->add_default_language();
		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy'   => 'category',
				'name'       => '[de]Thema[/de][en]Topic[/en]',
				'slug'       => 'shared-topic',
				'description' => '[de]Beschreibung[/de][en]Description[/en]',
			)
		);
		$wpdb->update( $wpdb->terms, array( 'language' => 'en' ), array( 'term_id' => $term->term_id ) );
		$wpdb->insert(
			$wpdb->prefix . 'pwmlang_term_translations',
			array(
				'group_id'    => wp_generate_uuid4(),
				'term_id'     => $term->term_id,
				'taxonomy'    => 'category',
				'language'    => 'en',
				'created_at'  => current_time( 'mysql', true ),
			)
		);
		$raw_before = get_term( $term->term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $raw_before );

		$this->activator->transition_taxonomy( 'category', Content_Mode::LINKED );
		$this->activator->transition_taxonomy( 'category', Content_Mode::INTEGRATED );
		self::assertSame( '', $this->activator->backfill_job_id( 'category', 'term' ) );
		$this->activator->transition_taxonomy( 'category', null );
		$this->activator->transition_taxonomy( 'category', Content_Mode::LINKED );

		$raw_after = get_term( $term->term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $raw_after );
		self::assertSame( $raw_before->name, $raw_after->name );
		self::assertSame( $raw_before->slug, $raw_after->slug );
		self::assertSame( $raw_before->description, $raw_after->description );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->terms} WHERE term_id = %d", $term->term_id ) ) );
		self::assertSame(
			1,
			(int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE term_id = %d AND taxonomy = %s',
					$wpdb->prefix . 'pwmlang_term_translations',
					$term->term_id,
					'category'
				)
			)
		);
	}

	public function test_post_commit_option_hook_exceptions_preserve_committed_post_and_taxonomy_backfills(): void {
		global $wpdb;

		$default_category          = (int) get_option( 'default_category' );
		$default_category_language = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $default_category )
		);
		self::assertGreaterThan( 0, $default_category );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		$post_id = 0;
		$term_id = 0;
		try {
			$this->add_default_language();
			$post_id = self::factory()->post->create();
			$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );

			foreach (
				array(
					'post' => array( 'type' => 'post', 'id' => $post_id ),
					'term' => array( 'type' => 'category', 'id' => $term_id ),
				) as $kind => $fixture
			) {
				wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
				$thrower = static function (): void {
					throw new RuntimeException( 'post-commit option hook failure' );
				};
				$caught  = false;
				add_action( 'update_option_' . Test_Language_Runtime::OPTION, $thrower );
				try {
					if ( 'post' === $kind ) {
						$this->activator->activate_post_type( $fixture['type'] );
					} else {
						$this->activator->activate_taxonomy( $fixture['type'] );
					}
				} catch ( RuntimeException $error ) {
					$caught = true;
					self::assertSame( 'post-commit option hook failure', $error->getMessage() );
				} finally {
					remove_action( 'update_option_' . Test_Language_Runtime::OPTION, $thrower );
				}
				self::assertTrue( $caught, 'The injected post-commit observer failure must escape.' );

				$job_id = $this->activator->backfill_job_id( $fixture['type'], $kind );
				self::assertNotSame( '', $job_id );
				self::assertNotNull( $this->jobs->get( $job_id ) );
				self::assertContains(
					$fixture['type'],
					'post' === $kind
						? $this->modes->linked_post_types()
						: $this->modes->linked_taxonomies()
				);
				self::assertTrue(
					'post' === $kind
						? $this->activator->is_backfilling_post_type( $fixture['type'] )
						: $this->activator->is_backfilling_taxonomy( $fixture['type'] )
				);
				self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ), $kind );

				$runner = new Job_Runner( $this->jobs, Test_Service_Factory::database() );
				$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
				while ( ! $runner->run( $job_id )->is_terminal() ) {
					// Resume committed work after the observer failed.
				}

				$table  = 'post' === $kind ? $wpdb->posts : $wpdb->terms;
				$id_col = 'post' === $kind ? 'ID' : 'term_id';
				self::assertSame(
					'de',
					$wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE %i = %d', $table, $id_col, $fixture['id'] ) )
				);
			}
		} finally {
			wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
			if ( 0 < $post_id ) {
				wp_delete_post( $post_id, true );
			}
			if ( 0 < $term_id ) {
				wp_delete_term( $term_id, 'category' );
			}
			$wpdb->update(
				$wpdb->terms,
				array( 'language' => $default_category_language ),
				array( 'term_id' => $default_category ),
				array( '%s' ),
				array( '%d' )
			);
			clean_term_cache( $default_category, 'category' );
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
			wp_cache_flush();
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
		self::assertSame(
			$default_category_language,
			$wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $default_category ) ),
			'The committed test backfill must not leak language state into WordPress\'s persistent default category.'
		);
	}

	public function test_new_posts_use_default_and_revisions_inherit_parent_without_membership(): void {
		global $wpdb;

		$this->add_default_language();
		$this->activator->activate_post_type( 'post' );
		$lifecycle = new Post_Language_Lifecycle( $this->modes, $this->languages->catalog, $this->languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$lifecycle->register_hooks();

		$post_id = self::factory()->post->create();
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) );

		$revision_id = wp_save_post_revision( $post_id );
		self::assertIsInt( $revision_id );
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $revision_id ) ) );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->prefix}pwmlang_post_translations WHERE post_id = %d", $revision_id ) ) );
	}

	public function test_autosaves_inherit_parent_language_without_becoming_translation_members(): void {
		global $wpdb;

		$this->add_default_language();
		$this->activator->activate_post_type( 'post' );
		$lifecycle = new Post_Language_Lifecycle( $this->modes, $this->languages->catalog, $this->languages->availability, Test_Service_Factory::database(), new \PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( Test_Service_Factory::database() ) );
		$lifecycle->register_hooks();
		$post_id = self::factory()->post->create();

		$autosave_id = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_parent' => $post_id,
				'post_name'   => $post_id . '-autosave-v1',
			)
		);

		self::assertSame( $post_id, wp_is_post_autosave( $autosave_id ) );
		self::assertSame( 'de', $wpdb->get_var( $wpdb->prepare( "SELECT language FROM {$wpdb->posts} WHERE ID = %d", $autosave_id ) ) );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->prefix}pwmlang_post_translations WHERE post_id = %d", $autosave_id ) ) );
	}

	public function test_concurrent_enablement_serializes_to_one_generation_and_job(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$this->add_default_language();
		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-type-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-type-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-type-enable-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			$ready_file,
			$result_file,
		);
		$pipes   = array();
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
		fclose( $pipes[0] );

		try {
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $ready_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			if ( ! file_exists( $ready_file ) ) {
				$status = proc_get_status( $process );
				if ( $status['running'] ) {
					proc_terminate( $process, 9 );
				}
				$result = file_exists( $result_file ) ? (string) file_get_contents( $result_file ) : '';
				self::fail( 'Worker did not acquire type lock: ' . $result . ' ' . stream_get_contents( $pipes[2] ) );
			}

			$parent_job_id = $this->activator->activate_post_type( 'post' );
			$deadline      = microtime( true ) + 5;
			while ( ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			self::assertFileExists( $result_file, stream_get_contents( $pipes[2] ) );
			proc_close( $process );
			$process = null;

			$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $result, wp_json_encode( $result ) );
			self::assertSame( $result['job_id'], $parent_job_id );

			$jobs = get_option( Job_Store::OPTION );
			self::assertCount( 1, $jobs );
			self::assertSame( $parent_job_id, $this->activator->backfill_job_id( 'post' ) );
			self::assertNotSame( '', $this->activator->generation( 'post' ) );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_concurrent_taxonomy_enablement_serializes_to_one_generation_and_job(): void {
		$this->assert_concurrent_taxonomy_enablement();
	}

	public function test_failed_atomic_activation_rolls_back_settings_and_jobs_for_posts_and_taxonomies(): void {
		global $wpdb;

		$this->add_default_language();
		foreach (
			array(
				'post' => 'post',
				'term' => 'category',
			) as $kind => $type
		) {
			delete_option( Job_Store::OPTION );
			$settings = Explicit_Dependency_Test_Factory::settings(
				$wpdb,
				static function (): void {
					throw new RuntimeException( 'forced settings CAS failure' );
				}
			);
			$modes     = Test_Service_Factory::modes( $wpdb, $settings );
			$activator = Test_Service_Factory::linked_activator(
				$this->languages,
				Job_Store_Test_Factory::create( $wpdb ),
				$wpdb,
				settings_repository: $settings,
				modes: $modes
			);

			try {
				'post' === $kind
				? $activator->activate_post_type( $type )
				: $activator->activate_taxonomy( $type );
				self::fail( 'Activation unexpectedly committed.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'forced settings CAS failure', $error->getMessage() );
			}

			self::assertNull( 'post' === $kind ? $modes->post_mode( $type ) : $modes->taxonomy_mode( $type ) );
			self::assertSame( '', $activator->backfill_job_id( $type, $kind ) );
			self::assertSame( array(), ( Job_Store_Test_Factory::create( $wpdb ) )->all() );
		}
	}

	private function assert_concurrent_taxonomy_enablement(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$this->add_default_language();
		$ready_file  = tempnam( sys_get_temp_dir(), 'pwmlang-tax-ready-' );
		$result_file = tempnam( sys_get_temp_dir(), 'pwmlang-tax-result-' );
		self::assertIsString( $ready_file );
		self::assertIsString( $result_file );
		unlink( $ready_file );
		unlink( $result_file );

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		$command = array(
			...pwmlang_php_worker_prefix(),
			dirname( __DIR__, 3 ) . '/helpers/concurrent-type-enable-worker.php',
			ABSPATH,
			dirname( __DIR__, 4 ),
			DB_HOST,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$wpdb->prefix,
			'term',
			'category',
			$ready_file,
			$result_file,
		);
		$pipes   = array();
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
		fclose( $pipes[0] );

		try {
			$deadline = microtime( true ) + 5;
			while ( ! file_exists( $ready_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			self::assertFileExists( $ready_file, stream_get_contents( $pipes[2] ) );
			$parent_job_id = $this->activator->activate_taxonomy( 'category' );
			$deadline      = microtime( true ) + 5;
			while ( ! file_exists( $result_file ) && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			self::assertFileExists( $result_file, stream_get_contents( $pipes[2] ) );
			proc_close( $process );
			$process = null;

			$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
			self::assertArrayNotHasKey( 'error', $result, wp_json_encode( $result ) );
			self::assertSame( $result['job_id'], $parent_job_id );
			self::assertCount( 1, get_option( Job_Store::OPTION ) );
			self::assertSame( $parent_job_id, $this->activator->backfill_job_id( 'category', 'term' ) );
			self::assertNotSame( '', $this->activator->generation( 'category', 'term' ) );
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process, 9 );
				proc_close( $process );
			}
			foreach ( array( $ready_file, $result_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Job_Store::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function add_default_language(): void {
		$this->languages->add(
			array(
				'code'        => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
				'direction'   => 'ltr',
				'position'    => 0,
				'active'      => true,
				'flag'        => 'de',
			)
		);
		$this->languages->set_default( 'de' );
	}
}
