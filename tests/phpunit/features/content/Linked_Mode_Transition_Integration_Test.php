<?php
/**
 * Multilingual type enablement integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Linked_Mode_Transition_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Job_Store $jobs;
	private Content_Mode_Registry $modes;
	private Test_Linked_Mode_Runtime $activator;

	public function set_up(): void {
		parent::set_up();
		Job_Store::clear_locks( Test_Service_Factory::database() );
		$this->languages = Test_Service_Factory::languages();
		$this->jobs      = Job_Store_Test_Factory::create();
		$this->modes     = Test_Service_Factory::modes();
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, $this->jobs, modes: $this->modes );
	}

	public function tear_down(): void {
		foreach ( array( 'pwml_classic', 'pwml_internal', 'pwml_supported' ) as $type ) {
			unregister_post_type( $type );
		}
		unregister_taxonomy( 'pwml_topic' );
		parent::tear_down();
	}

	public function test_activation_is_inert_and_registration_opt_ins_materialize_only_after_default_exists(): void {
		pwmlang_activate();
		self::assertSame( array( array(), array() ), array( $this->modes->linked_post_types(), $this->modes->linked_taxonomies() ) );
		$this->register_post_type( 'pwml_supported', true, true, array( 'title', 'editor', 'multilanguage' ) );
		register_taxonomy(
			'pwml_topic',
			'post',
			array(
				'public'        => true,
				'show_in_rest'  => true,
				'show_ui'       => true,
				'multilanguage' => true,
			)
		);
		self::assertSame( array( true, true, array() ), array( ( new Type_Registry() )->registration_opted_in( 'pwml_supported' ), ( new Taxonomy_Registry() )->registration_opted_in( 'pwml_topic' ), $this->modes->linked_post_types() ) );
		$this->activator->synchronize_registration_opt_ins();
		self::assertSame( array(), $this->modes->linked_post_types() );
		$this->add_default_language();
		$this->activator->synchronize_registration_opt_ins();
		self::assertSame( array( array( 'pwml_supported' ), array( 'pwml_topic' ) ), array( $this->modes->linked_post_types(), $this->modes->linked_taxonomies() ) );
	}

	public function test_default_and_block_editor_are_required_but_internal_gutenberg_types_have_an_explicit_seam(): void {
		$this->register_post_type( 'pwml_classic', true, false );
		$this->register_post_type( 'pwml_internal', false, false );
		$this->expect_exception_message( fn() => $this->activator->activate_post_type( 'post' ), DomainException::class, null, 'A type was enabled without a default language.' );
		$this->add_default_language();
		$this->expect_exception_message( fn() => $this->activator->activate_post_type( 'pwml_classic' ), DomainException::class, null, 'A classic-editor type was enabled for translation editing.' );
		$this->activator->activate_post_type( 'pwml_internal', true );
		self::assertSame( array( array( 'pwml_internal' ), true ), array( $this->modes->linked_post_types(), $this->activator->is_internal_gutenberg_type( 'pwml_internal' ) ) );
	}

	/**
	 * @dataProvider kind_type_cases
	 */
	public function test_mode_transitions_preserve_raw_fields_and_existing_language_data( string $kind, string $type ): void {
		global $wpdb;
		$this->add_default_language();
		if ( 'post' === $kind ) {
			$id = self::factory()->post->create(
				array(
					'post_title'   => '[de]Roh[/de][en]Raw[/en]',
					'post_content' => '[de]Inhalt[/de][en]Content[/en]',
				)
			);
			$this->seed_post_group( array( 'en' => $id ) );
			$raw_before = get_post( $id );
		} else {
			$id = self::factory()->term->create(
				array(
					'taxonomy'    => $type,
					'name'        => '[de]Thema[/de][en]Topic[/en]',
					'slug'        => 'shared-topic',
					'description' => '[de]Beschreibung[/de][en]Description[/en]',
				)
			);
			$this->seed_term_group( $type, array( 'en' => $id ) );
			$raw_before = get_term( $id, $type );
			self::assertInstanceOf( WP_Term::class, $raw_before );
		}
		$this->transition_kind( $kind, $type, Content_Mode::LINKED );
		self::assertContains( $type, $this->linked_of( $kind ) );
		self::assertTrue( $this->is_backfilling( $kind, $type ) );
		$this->transition_kind( $kind, $type, Content_Mode::INTEGRATED );
		self::assertNotContains( $type, $this->linked_of( $kind ) );
		self::assertSame( array( Content_Mode::INTEGRATED, '' ), array( $this->mode_of( $this->modes, $kind, $type ), $this->activator->backfill_job_id( $type, $kind ) ) );
		$this->transition_kind( $kind, $type, null );
		self::assertNull( $this->mode_of( $this->modes, $kind, $type ) );
		$this->transition_kind( $kind, $type, Content_Mode::LINKED );
		self::assertSame( array( Content_Mode::LINKED, 'en' ), array( $this->mode_of( $this->modes, $kind, $type ), $this->db_language( $kind, $id ) ) );
		if ( 'post' === $kind ) {
			self::assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $id ) ) );
			$raw_after = get_post( $id );
			self::assertSame( array( $raw_before->post_title, $raw_before->post_content ), array( $raw_after->post_title, $raw_after->post_content ) );
		} else {
			self::assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->prefix . 'pwmlang_term_translations', $id, $type ) ) );
			$raw_after = get_term( $id, $type );
			self::assertInstanceOf( WP_Term::class, $raw_after );
			self::assertSame( array( $raw_before->name, $raw_before->slug, $raw_before->description ), array( $raw_after->name, $raw_after->slug, $raw_after->description ) );
		}
	}

	public function test_post_commit_option_hook_exceptions_preserve_committed_post_and_taxonomy_backfills(): void {
		global $wpdb;
		$default_category = (int) get_option( 'default_category' );
		$default_cat_lang = $this->db_language( 'term', $default_category );
		self::assertGreaterThan( 0, $default_category );
		$post_id = 0;
		$term_id = 0;
		$this->without_test_transaction(
			function () use ( &$post_id, &$term_id ): void {
				$this->add_default_language();
				$post_id = self::factory()->post->create();
				$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
				foreach ( array( array( 'post', 'post', $post_id ), array( 'term', 'category', $term_id ) ) as $fixture ) {
					list( $kind, $type, $object_id ) = $fixture;
					wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
					$this->expect_exception_message( fn() => $this->with_filter( 'update_option_' . Test_Language_Runtime::OPTION, static fn(): never => throw new RuntimeException( 'post-commit option hook failure' ), fn() => $this->activate_kind( $this->activator, $kind, $type ) ), RuntimeException::class, 'post-commit option hook failure', 'The injected post-commit observer failure must escape.' );
					$job_id = $this->activator->backfill_job_id( $type, $kind );
					self::assertNotSame( '', $job_id );
					self::assertNotNull( $this->jobs->get( $job_id ) );
					self::assertContains( $type, $this->linked_of( $kind ) );
					self::assertTrue( $this->is_backfilling( $kind, $type ) );
					self::assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK ), $kind );
					$runner = new Job_Runner( $this->jobs, Test_Service_Factory::database() );
					$runner->register_handler( 'type-backfill', Explicit_Dependency_Test_Factory::type_backfill( $this->activator->backfill_coordinator() ) );
					$steps = 0;
					while ( ! $runner->run( $job_id )->is_terminal() ) {
						++$steps;
					}
					self::assertGreaterThanOrEqual( 0, $steps );
					self::assertSame( 'de', $this->db_language( $kind, $object_id ) );
				}
			},
			static function () use ( $wpdb, &$post_id, &$term_id, $default_category, $default_cat_lang ): void {
				wp_clear_scheduled_hook( Job_Runner::CRON_HOOK );
				if ( 0 < $post_id ) {
					wp_delete_post( $post_id, true );
				}
				if ( 0 < $term_id ) {
					wp_delete_term( $term_id, 'category' );
				}
				$wpdb->update( $wpdb->terms, array( 'language' => $default_cat_lang ), array( 'term_id' => $default_category ), array( '%s' ), array( '%d' ) );
				clean_term_cache( $default_category, 'category' );
				delete_option( Test_Language_Runtime::OPTION );
				delete_option( Job_Store::OPTION );
				wp_cache_flush();
			}
		);
		self::assertSame( $default_cat_lang, $this->db_language( 'term', $default_category ), 'The committed test backfill must not leak language state into the default category.' );
	}

	/**
	 * @dataProvider kind_type_cases
	 */
	public function test_concurrent_enablement_serializes_to_one_generation_and_job( string $kind, string $type ): void {
		global $wpdb;
		self::assertTrue( function_exists( 'proc_open' ) );
		$this->add_default_language();
		$script = dirname( __DIR__, 3 ) . '/helpers/concurrent-type-enable-worker.php';
		$this->without_test_transaction(
			fn() => $this->with_temp_files(
				2,
				function ( string $ready_file, string $result_file ) use ( $wpdb, $script, $kind, $type ): void {
					$worker = $this->start_worker( $script, array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix, $kind, $type, $ready_file, $result_file ) );
					try {
						$this->wait_for_file( $ready_file, 5.0 );
						$parent_job_id = $this->activate_kind( $this->activator, $kind, $type );
						$this->wait_for_file( $result_file, 5.0 );
						$outcome = $this->finish_worker( $worker, 5.0 );
						$worker  = null;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local worker JSON file.
						$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
						self::assertArrayNotHasKey( 'error', $result, wp_json_encode( $result ) . ' ' . $outcome['stderr'] );
						self::assertSame( array( $parent_job_id, 1, $parent_job_id ), array( $result['job_id'], count( get_option( Job_Store::OPTION ) ), $this->activator->backfill_job_id( $type, $kind ) ) );
						self::assertNotSame( '', $this->activator->generation( $type, $kind ) );
					} finally {
						if ( is_array( $worker ) ) {
							$this->terminate_worker( $worker );
						}
					}
				}
			),
			static function (): void {
				delete_option( Test_Language_Runtime::OPTION );
				delete_option( Job_Store::OPTION );
			}
		);
	}

	/**
	 * @dataProvider kind_type_cases
	 */
	public function test_failed_atomic_activation_rolls_back_settings_and_jobs( string $kind, string $type ): void {
		global $wpdb;
		$this->add_default_language();
		$settings  = Explicit_Dependency_Test_Factory::settings( $wpdb, static fn(): never => throw new RuntimeException( 'forced settings CAS failure' ) );
		$modes     = Test_Service_Factory::modes( $wpdb, $settings );
		$activator = Test_Service_Factory::linked_activator( $this->languages, Job_Store_Test_Factory::create( $wpdb ), $wpdb, settings_repository: $settings, modes: $modes );
		$this->expect_exception_message( fn() => $this->activate_kind( $activator, $kind, $type ), RuntimeException::class, 'forced settings CAS failure', 'Activation unexpectedly committed.' );
		self::assertSame( array( null, '', array() ), array( $this->mode_of( $modes, $kind, $type ), $activator->backfill_job_id( $type, $kind ), Job_Store_Test_Factory::create( $wpdb )->all() ) );
	}

	/** @return array<string, array{string, string}> */
	public function kind_type_cases(): array {
		return array(
			'post type' => array( 'post', 'post' ),
			'taxonomy'  => array( 'term', 'category' ),
		);
	}

	private function add_default_language(): void {
		$this->languages->commands->add( self::language( 'de', position: 0 ) );
		$this->languages->commands->set_default( 'de' );
	}

	/** @param array<int, string> $supports Post type features. */
	private function register_post_type( string $name, bool $is_public, bool $rest, array $supports = array( 'title', 'editor' ) ): void {
		register_post_type(
			$name,
			array(
				'public'       => $is_public,
				'show_ui'      => $is_public,
				'show_in_rest' => $rest,
				'supports'     => $supports,
			)
		);
	}

	private function expect_exception_message( callable $action, string $exception_class, ?string $exact_message, string $fail_message ): void {
		try {
			$action();
			self::fail( $fail_message );
		} catch ( Throwable $error ) {
			self::assertInstanceOf( $exception_class, $error );
			null === $exact_message ? self::assertNotSame( '', $error->getMessage() ) : self::assertSame( $exact_message, $error->getMessage() );
		}
	}

	private function activate_kind( Test_Linked_Mode_Runtime $activator, string $kind, string $type ): string {
		return 'post' === $kind ? $activator->activate_post_type( $type ) : $activator->activate_taxonomy( $type );
	}

	private function transition_kind( string $kind, string $type, ?Content_Mode $mode ): void {
		'post' === $kind ? $this->activator->transition_post_type( $type, $mode ) : $this->activator->transition_taxonomy( $type, $mode );
	}

	/** @return array<int, string> */
	private function linked_of( string $kind ): array {
		return 'post' === $kind ? $this->modes->linked_post_types() : $this->modes->linked_taxonomies();
	}

	private function mode_of( Content_Mode_Registry $modes, string $kind, string $type ): ?Content_Mode {
		return 'post' === $kind ? $modes->post_mode( $type ) : $modes->taxonomy_mode( $type );
	}

	private function is_backfilling( string $kind, string $type ): bool {
		return 'post' === $kind ? $this->activator->is_backfilling_post_type( $type ) : $this->activator->is_backfilling_taxonomy( $type );
	}

	private function db_language( string $kind, int $object_id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE %i = %d', 'post' === $kind ? $wpdb->posts : $wpdb->terms, 'post' === $kind ? 'ID' : 'term_id', $object_id ) );
	}
}
