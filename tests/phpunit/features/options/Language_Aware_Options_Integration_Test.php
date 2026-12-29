<?php
/**
 * Language-aware option integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Options\Option_Interceptor;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;

final class Language_Aware_Options_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;
	use Process_Race_Test_Trait;

	private Test_Language_Runtime $languages;
	private Scoped_Context $context;
	private Option_Value_Repository $values;
	private Option_Interceptor $interceptor;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( self::language( 'de', 'de_CH', 'DE', 'DE', position: 0 ), self::language( 'en', 'en_CH', 'EN', 'EN', position: 1 ), self::language( 'fr', 'fr_CH', 'FR', 'FR', position: 2 ) ), 'de' );
		$this->languages   = Test_Service_Factory::languages();
		$this->context     = new Scoped_Context( new Language_Context( 'de', false, 'test' ) );
		$this->values      = Explicit_Dependency_Test_Factory::option_values();
		$this->interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$this->interceptor->register_hooks();
	}

	public function tear_down(): void {
		$this->interceptor->unregister_hooks();
		parent::tear_down();
	}

	public function test_real_option_is_default_and_nondefault_value_falls_back_without_recursion(): void {
		update_option( 'blogname', 'Deutsch' );
		self::assertSame( 'Deutsch', $this->read_in( 'en', 'blogname' ) );
		update_option( 'blogname', 'English' );
		self::assertSame( 'English', get_option( 'blogname' ) );
		self::assertSame( 'Deutsch', $this->read_in( 'de', 'blogname' ) );
		$this->set_lang( null, true, 'admin' );
		update_option( 'blogname', 'All languages default' );
		self::assertSame( 'All languages default', get_option( 'blogname' ) );
	}

	/** @dataProvider provide_fallback_read_order_cases */
	public function test_read_fallback_order_and_invalid_stored_values( array $steps ): void {
		update_option( 'blogname', 'Raw default' );
		foreach ( $steps as list( $writes, $lang, $expected ) ) {
			foreach ( $writes as list( $write_lang, $value ) ) {
				$this->values->write( $write_lang, 'blogname', '', $value );
			}
			self::assertSame( $expected, $this->read_in( $lang, 'blogname' ) );
		}
	}

	public static function provide_fallback_read_order_cases(): array {
		return array(
			'current_then_default_then_raw' => array( array( array( array( array( 'de', 'Stored default' ) ), 'en', 'Stored default' ), array( array( array( 'en', 'Current' ) ), 'en', 'Current' ), array( array(), 'fr', 'Stored default' ) ) ),
			'invalid_stored_fall_through'   => array( array( array( array( array( 'en', array( 'stale' ) ), array( 'de', 'Valid default' ) ), 'en', 'Valid default' ), array( array( array( 'de', array( 'also stale' ) ) ), 'en', 'Raw default' ) ) ),
		);
	}

	public function test_nondefault_storage_is_not_autoloaded_and_preserves_serialization(): void {
		global $wpdb;
		update_option( 'blogdescription', 'Beschreibung' );
		$this->set_lang( 'en' );
		update_option( 'blogdescription', 'Description' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Option_Value_Repository::OPTION ), ARRAY_A );
		self::assertIsArray( $row );
		self::assertSame( array( false, 'Description' ), array( in_array( $row['autoload'], array( 'yes', 'on', 'auto-on', 'auto' ), true ), maybe_unserialize( $row['option_value'] )['en']['blogdescription'][''] ) );
	}

	public function test_nested_registered_paths_update_and_read_without_touching_unregistered_data(): void {
		$this->with_option_paths(
			array( self::path( 'shop_settings', 'string', 'labels.checkout' ) ),
			function (): void {
				update_option( 'shop_settings', self::labels( 'checkout', 'Zahlen', 'other', 'Default' ) );
				$this->set_lang( 'en' );
				update_option( 'shop_settings', self::labels( 'checkout', 'Pay', 'other', 'Ignored' ) );
				self::assertSame( self::labels( 'checkout', 'Pay', 'other', 'Default' ), get_option( 'shop_settings' ) );
				self::assertSame( 'Zahlen', $this->read_in( 'fr', 'shop_settings' )['labels']['checkout'] );
			}
		);
	}

	public function test_unregistered_and_invalid_values_are_untouched(): void {
		update_option( 'unregistered_option', array( 'exact' => false ) );
		$this->set_lang( 'en' );
		update_option( 'unregistered_option', array( 'exact' => 0 ) );
		self::assertSame( array( array( 'exact' => 0 ), false ), array( get_option( 'unregistered_option' ), $this->values->read( 'en', 'unregistered_option', '' )[0] ) );
	}

	public function test_false_whole_values_short_circuit_safely_and_invalid_updates_are_rejected(): void {
		$this->with_option_paths(
			array( self::path( 'custom_boolean', 'boolean' ) ),
			function (): void {
				update_option( 'custom_boolean', true );
				$this->set_lang( 'en' );
				update_option( 'custom_boolean', false );
				self::assertFalse( get_option( 'custom_boolean' ) );
				update_option( 'custom_boolean', 'invalid' );
				self::assertFalse( get_option( 'custom_boolean' ) );
				wp_cache_delete( 'alloptions', 'options' );
				self::assertSame( '1', $this->read_in( 'de', 'custom_boolean' ), 'The real option retains normal WordPress serialization.' );
			}
		);
	}

	/** @dataProvider provide_cas_interleave_cases */
	public function test_compare_and_swap_retries_preserve_concurrent_updates( ?array $seed, bool $prime_notoptions, array $interleave, array $target, bool $loose_target ): void {
		global $wpdb;
		if ( $prime_notoptions ) {
			get_option( Option_Value_Repository::OPTION );
		}
		$other = Explicit_Dependency_Test_Factory::option_values( $wpdb );
		if ( null !== $seed ) {
			$other->write( 'en', $seed[0], $seed[1], $seed[2] );
		}
		$interleaved = false;
		$repository  = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			static function ( int $attempt ) use ( $other, $interleave, &$interleaved ): void {
				if ( 0 === $attempt && ! $interleaved ) {
					$interleaved = true;
					$other->write( 'en', $interleave[0], $interleave[1], $interleave[2] );
				}
			}
		);
		$repository->write( 'en', $target[0], $target[1], $target[2] );
		self::assertSame( $interleave[2], $repository->read( 'en', $interleave[0], $interleave[1] )[1] );
		$actual = $repository->read( 'en', $target[0], $target[1] )[1];
		$loose_target ? self::assertEquals( $target[2], $actual ) : self::assertSame( $target[2], $actual );
		if ( $prime_notoptions ) {
			self::assertIsArray( get_option( Option_Value_Repository::OPTION ), 'A pre-write notoptions cache entry is invalidated.' );
		}
	}

	public static function provide_cas_interleave_cases(): array {
		return array(
			'unrelated_paths_and_cache_refresh' => array( null, true, array( 'shop_settings', 'labels.other', array( 'exact' => false ) ), array( 'shop_settings', 'labels.checkout', (object) array( 'label' => 'Pay' ) ), true ),
			'binary_case_only_concurrent_write' => array( array( 'race', 'side', 'lower' ), false, array( 'race', 'side', 'LOWER' ), array( 'race', 'target', 'new' ), false ),
		);
	}

	public function test_sql_false_transient_conflict_and_bounded_cas_conflicts(): void {
		global $wpdb;
		$failing = Explicit_Dependency_Test_Factory::option_values( $wpdb, null, static fn(): false => false );
		$this->assert_throws_runtime( static fn() => $failing->write( 'en', 'failed', '', 0 ), 'A false SQL result must fail immediately.' );
		self::assertFalse( $failing->read( 'en', 'failed', '' )[0] );
		$queries  = 0;
		$retrying = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			null,
			static function ( string $query ) use ( $wpdb, &$queries ): int|false {
				++$queries;
				if ( 1 === $queries ) {
					$wpdb->last_error = 'Record has changed since last read in table wp_options; try restarting transaction';
					return false;
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Passes through SQL string under test.
				return $wpdb->query( $query );
			}
		);
		self::assertSame( array( true, 2, array( true, 'persisted' ) ), array( $retrying->write( 'en', 'retry', '', 'persisted' ), $queries, $retrying->read( 'en', 'retry', '' ) ) );
		$other = Explicit_Dependency_Test_Factory::option_values( $wpdb );
		$other->write( 'en', 'race', 'seed', true );
		$attempts = 0;
		$bounded  = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			static function ( int $attempt ) use ( $other, &$attempts ): void {
				++$attempts;
				$other->write( 'en', 'race', 'interference', $attempt );
			}
		);
		$this->assert_throws_runtime( static fn() => $bounded->write( 'en', 'race', 'target', 'never committed' ), 'Every compare-and-swap attempt should conflict.' );
		self::assertSame( array( 5, false ), array( $attempts, $bounded->read( 'en', 'race', 'target' )[0] ) );
	}

	public function test_default_change_archives_old_raw_values_and_promotes_new_values_atomically(): void {
		global $wpdb;
		$this->seed_default_transition_fixture();
		$languages = $this->transition_languages();
		$events    = array();
		$listener  = static function () use ( &$events ): void {
			$events[] = 'updated';
		};
		add_action( 'update_option_' . Test_Language_Runtime::OPTION, $listener, 10, 3 );
		try {
			$languages->commands->set_default( 'en' );
			self::assertSame( array(), $events, 'Caller-owned transaction hooks remain unpublished.' );
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			self::assertSame( array( array( 'updated' ), 'English', 'Deutsch', array( true, 'Deutsch' ), false ), array( $events, $this->read_in( 'en', 'blogname' ), $this->read_in( 'de', 'blogname' ), $this->values->read( 'de', 'blogname', '' ), $this->values->read( 'en', 'blogname', '' )[0] ) );
		} finally {
			remove_action( 'update_option_' . Test_Language_Runtime::OPTION, $listener, 10 );
			$this->restore_blogname_and_options( $wpdb );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_production_owned_failure_and_control_failure_leave_default_transition_unchanged(): void {
		global $wpdb;
		$this->seed_default_transition_fixture();
		$this->without_test_transaction(
			function () use ( $wpdb ): void {
				$failing = $this->transition_languages( 'Injected owned failure.' );
				$this->assert_throws_runtime( static fn() => $failing->commands->set_default( 'en' ), 'The owned transition failure should escape.', 'Injected owned failure.' );
				wp_cache_flush();
				$this->assert_default_transition_unchanged( $failing, $wpdb );
				$control = $this->transition_languages( null, static fn(): false => false );
				$this->assert_throws_runtime( static fn() => $control->commands->set_default( 'en' ), 'A failed START TRANSACTION must stop before mutation.' );
				$this->assert_default_transition_unchanged( $control, $wpdb );
			},
			fn() => $this->restore_blogname_and_options( $wpdb )
		);
	}

	public function test_failed_default_transition_rolls_back_registry_raw_and_translated_values(): void {
		$this->seed_default_transition_fixture();
		$languages = $this->transition_languages( 'Injected transition failure.' );
		$this->assert_throws_runtime( static fn() => $languages->commands->set_default( 'en' ), 'The injected transition failure should escape.', 'Injected transition failure.' );
		self::assertSame( array( 'de', 'Deutsch', false, array( true, 'English' ) ), array( $languages->catalog->default()?->code, $this->read_in( 'de', 'blogname' ), $this->values->read( 'de', 'blogname', '' )[0], $this->values->read( 'en', 'blogname', '' ) ) );
	}

	public function test_default_transition_preserves_nested_value_when_raw_path_cannot_accept_it(): void {
		$this->with_filter(
			'pwmlang_option_paths',
			static fn( array $entries ): array => array_merge( $entries, array( self::path( 'nested_transition', 'string', 'labels.title' ) ) ),
			function (): void {
				update_option( 'nested_transition', array( 'unrelated' => true ) );
				$this->values->write( 'en', 'nested_transition', 'labels.title', 'English title' );
				$this->transition_languages()->commands->set_default( 'en' );
				self::assertSame( array( array( true, 'English title' ), array( 'unrelated' => true ) ), array( $this->values->read( 'en', 'nested_transition', 'labels.title' ), get_option( 'nested_transition' ) ) );
			}
		);
	}

	public function test_recursive_registered_validator_reads_raw_value_once(): void {
		$calls     = 0;
		$validator = static function () use ( &$calls ): bool {
			++$calls;
			return 'Raw' === get_option( 'recursive_option' );
		};
		$this->with_option_paths(
			array( self::path( 'recursive_option', 'string', '', $validator ) ),
			function () use ( &$calls ): void {
				update_option( 'recursive_option', 'Raw' );
				$this->values->write( 'en', 'recursive_option', '', 'Translated' );
				self::assertSame( array( 'Translated', 1 ), array( $this->read_in( 'en', 'recursive_option' ), $calls ) );
			}
		);
	}

	public function test_nondefault_add_and_update_preserve_real_row_and_publish_truthful_hooks(): void {
		global $wpdb;
		$this->with_option_paths(
			array( self::path( 'missing_boolean', 'boolean' ), self::path( 'core_boolean', 'boolean' ), self::path( 'missing_update', 'string' ) ),
			function ( Option_Interceptor $interceptor ) use ( $wpdb ): void {
				try {
					$events = $this->record_actions(
						array( 'pwmlang_option_added', 'pwmlang_option_updated' ),
						function () use ( $interceptor, $wpdb ): void {
							$this->set_lang( 'en' );
							self::assertSame( array( true, false, false, 0 ), array( $interceptor->add( 'missing_boolean', false ), $interceptor->add( 'missing_boolean', false ), get_option( 'missing_boolean' ), $this->raw_option( $wpdb, 'missing_boolean', true ) ) );
							self::assertSame( array( false, 'English', 0 ), array( update_option( 'missing_update', 'English' ), get_option( 'missing_update' ), $this->raw_option( $wpdb, 'missing_update', true ) ) );
							self::assertSame( array( true, false, 'English 2' ), array( $interceptor->update( 'missing_update', 'English 2' ), $interceptor->update( 'missing_update', 'English 2' ), get_option( 'missing_update' ) ) );
							$this->assert_throws_runtime( static fn() => add_option( 'core_boolean', false ), 'Core add_option() must be rejected before it can create the default-language row.' );
							self::assertSame( array( 0, false, true, 'safe' ), array( $this->raw_option( $wpdb, 'core_boolean', true ), get_option( 'core_boolean' ), add_option( 'unrelated_after_rejected_add', 'safe' ), get_option( 'unrelated_after_rejected_add' ) ) );
						}
					);
					self::assertSame( array( 'missing_boolean', 'missing_update', 'missing_update' ), array_map( static fn( array $event ): string => (string) $event['args'][0], $events ) );
				} finally {
					delete_option( 'unrelated_after_rejected_add' );
				}
			}
		);
	}

	public function test_service_add_and_update_sanitize_once_and_publish_effective_values(): void {
		$calls           = array( 0, 0 );
		$sanitize_add    = static function ( mixed $value ) use ( &$calls ): mixed {
			++$calls[0];
			return is_string( $value ) ? trim( $value ) : $value;
		};
		$sanitize_update = static function ( mixed $value ) use ( &$calls ): mixed {
			++$calls[1];
			if ( is_array( $value ) && isset( $value['labels']['title'] ) ) {
				$value['labels']['title'] = trim( $value['labels']['title'] );
			}
			return $value;
		};
		add_filter( 'sanitize_option_sanitized_add', $sanitize_add );
		add_filter( 'sanitize_option_sanitized_nested', $sanitize_update );
		try {
			$this->with_option_paths(
				array( self::path( 'sanitized_add', 'string' ), self::path( 'sanitized_nested', 'string', 'labels.title' ) ),
				function ( Option_Interceptor $interceptor ) use ( &$calls ): void {
					$seed_nested = array_merge( self::labels( 'title', 'Default title' ), array( 'server' => 'preserved' ) );
					update_option( 'sanitized_nested', $seed_nested );
					$calls[1] = 0;
					$this->set_lang( 'en' );
					$recorded = $this->record_actions(
						array( 'pwmlang_option_added', 'pwmlang_option_updated' ),
						static function () use ( $interceptor ): void {
							self::assertSame( array( true, true ), array( $interceptor->add( 'sanitized_add', '  Clean add  ' ), $interceptor->update( 'sanitized_nested', array_merge( self::labels( 'title', '  Clean update  ' ), array( 'caller' => 'must not be published' ) ) ) ) );
						}
					);
					$events   = array();
					foreach ( $recorded as $event ) {
						$events[ $event['args'][0] ] = array_slice( $event['args'], 1, 3 );
					}
					self::assertSame(
						array( array( 1, 1 ), array( 'en', false, 'Clean add' ), array( 'en', $seed_nested, array_merge( self::labels( 'title', 'Clean update' ), array( 'server' => 'preserved' ) ) ) ),
						array( $calls, $events['sanitized_add'], $events['sanitized_nested'] )
					);
				}
			);
		} finally {
			remove_filter( 'sanitize_option_sanitized_add', $sanitize_add );
			remove_filter( 'sanitize_option_sanitized_nested', $sanitize_update );
		}
	}

	public function test_independent_requests_preserve_unrelated_updates_without_persistent_object_cache(): void {
		$this->run_worker_scenario(
			5,
			function ( array $paths, callable $spawn, callable $finish ): void {
				list( $trigger, $ready_0, $result_0, $ready_1, $result_1 ) = $paths;
				$spawn( 'concurrent-option-value-worker.php', array( 'en', 'shop_settings', 'labels.first', $ready_0, $trigger, $result_0 ) );
				$spawn( 'concurrent-option-value-worker.php', array( 'en', 'shop_settings', 'labels.second', $ready_1, $trigger, $result_1 ) );
				$this->wait_for_file( $ready_0, 5.0 );
				$this->wait_for_file( $ready_1, 5.0 );
				$this->trigger_worker( $trigger );
				$finish( array( $result_0, $result_1 ) );
				self::assertSame( array( 'value-labels.first', 'value-labels.second' ), array( $this->values->read( 'en', 'shop_settings', 'labels.first' )[1], $this->values->read( 'en', 'shop_settings', 'labels.second' )[1] ) );
			},
			static fn() => delete_option( Option_Value_Repository::OPTION )
		);
	}

	public function test_production_owned_default_transition_serializes_with_stale_independent_writer(): void {
		global $wpdb;
		$this->seed_default_transition_fixture();
		$this->run_worker_scenario(
			6,
			function ( array $paths, callable $spawn, callable $finish ) use ( $wpdb ): void {
				list( $w_ready, $w_trigger, $w_result, $t_ready, $t_trigger, $t_result ) = $paths;
				$spawn( 'concurrent-option-value-worker.php', array( 'en', 'race', 'unrelated', $w_ready, $w_trigger, $w_result ) );
				$this->wait_for_file( $w_ready, 5.0 );
				$spawn( 'concurrent-default-transition-worker.php', array( $t_ready, $t_trigger, $t_result ) );
				$this->wait_for_file( $t_ready, 5.0 );
				$this->trigger_worker( $w_trigger );
				$this->wait_for_option_update_waiter( Option_Value_Repository::OPTION );
				$this->trigger_worker( $t_trigger );
				$finish( array( $w_result, $t_result ) );
				wp_cache_flush();
				self::assertSame( array( 'en', 'English', array( true, 'Deutsch' ), false, 'value-unrelated' ), array( $this->languages->catalog->default()?->code, $this->raw_option( $wpdb, 'blogname' ), $this->values->read( 'de', 'blogname', '' ), $this->values->read( 'en', 'blogname', '' )[0], $this->values->read( 'en', 'race', 'unrelated' )[1] ) );
			},
			fn() => $this->restore_blogname_and_options( $wpdb )
		);
	}

	public function test_option_value_repository_memoizes_missing_and_populated_reads_and_invalidates_peers(): void {
		delete_option( Option_Value_Repository::OPTION );
		wp_cache_flush();
		$this->languages->commands->add( self::language( 'it', 'it_IT', 'IT', 'Italiano', position: 3, flag: 'it' ) );
		$reader  = Explicit_Dependency_Test_Factory::option_values();
		$peer    = Explicit_Dependency_Test_Factory::option_values();
		$gen     = 0;
		$advance = static function () use ( $reader, &$gen ): void {
			self::assertGreaterThan( $gen, $reader->read_generation() );
			$gen = $reader->read_generation();
		};
		self::assertSame( array( false, null ), $reader->read( 'en', 'blogname', '' ) );
		$gen = $reader->read_generation();
		$this->assert_cached_reads( $reader, 'en', array( false, null ), 4 );
		self::assertSame( $gen, $reader->read_generation() );
		self::assertTrue( $peer->write( 'en', 'blogname', '', 'English Name' ) );
		$advance();
		self::assertSame( array( true, 'English Name' ), $reader->read( 'en', 'blogname', '' ) );
		$this->assert_cached_reads( $reader, 'en', array( true, 'English Name' ), 3 );
		self::assertTrue( $peer->write_many( 'fr', 'blogname', array( '' => 'Nom FR' ) ) );
		$advance();
		self::assertSame( array( true, 'Nom FR' ), $reader->read( 'fr', 'blogname', '' ) );
		$peer->migrate_language( 'fr', 'it' );
		$advance();
		self::assertSame( array( array( false, null ), array( true, 'Nom FR' ) ), array( $reader->read( 'fr', 'blogname', '' ), $reader->read( 'it', 'blogname', '' ) ) );
		wp_cache_flush();
		self::assertSame( array( array( true, 'English Name' ), $gen + 1 ), array( $reader->read( 'en', 'blogname', '' ), $reader->read_generation() ) );
	}

	public function test_late_option_paths_registered_on_after_setup_theme_and_init_are_bound_with_deduped_errors(): void {
		$this->interceptor->unregister_hooks();
		$old_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$live            = array_values( array_filter( pwmlang_test_runtime_services(), static fn( object $s ): bool => $s instanceof Option_Interceptor ) )[0] ?? null;
		$live?->unregister_hooks();
		$flags        = array();
		$error_events = array();
		$path_filter  = static function ( array $paths ) use ( &$flags ): array {
			return array_merge(
				$paths,
				array( self::path( 'late_nested', 'string', 'labels.first' ) ),
				! empty( $flags['after_setup_theme'] ) ? array( self::path( 'late_nested', 'string', 'labels.second' ), self::path( 'late_theme_title' ), self::path( '' ) ) : array(),
				! empty( $flags['init'] ) ? array( self::path( 'late_init_title' ) ) : array()
			);
		};
		$mark_stage   = static function () use ( &$flags ): void {
			$flags[ current_action() ] = true;
		};
		$on_error     = static function ( string $code, string $message ) use ( &$error_events ): void {
			$error_events[] = array( $code, $message );
		};
		$hooks        = array( array( 'pwmlang_option_paths', $path_filter, 10, 1 ), array( 'after_setup_theme', $mark_stage, 10, 1 ), array( 'init', $mark_stage, 5, 1 ), array( 'pwmlang_option_registration_error', $on_error, 10, 2 ) );
		foreach ( $hooks as list( $tag, $cb, $prio, $args ) ) {
			add_filter( $tag, $cb, $prio, $args );
		}
		$late_interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$late_interceptor->register_hooks();
		try {
			update_option( 'late_nested', self::labels( 'first', 'Erster DE', 'second', 'Zweiter DE' ) );
			update_option( 'late_theme_title', 'Theme DE' );
			update_option( 'late_init_title', 'Init DE' );
			do_action( 'after_setup_theme' );
			self::assertCount( 1, $error_events );
			$this->set_lang( 'en' );
			update_option( 'late_theme_title', 'Theme EN' );
			update_option( 'late_nested', self::labels( 'first', 'Erster DE', 'second', 'Second EN' ) );
			self::assertSame( array( 'Theme EN', 'Second EN' ), array( get_option( 'late_theme_title' ), get_option( 'late_nested' )['labels']['second'] ) );
			do_action( 'init' );
			self::assertCount( 1, $error_events );
			update_option( 'late_init_title', 'Init EN' );
			self::assertSame( 'Init EN', get_option( 'late_init_title' ) );
			self::assertSame( array( 'Theme DE', 'Zweiter DE', 'Init DE' ), array( $this->read_in( 'de', 'late_theme_title' ), get_option( 'late_nested' )['labels']['second'], get_option( 'late_init_title' ) ) );
		} finally {
			foreach ( $hooks as list( $tag, $cb, $prio ) ) {
				remove_filter( $tag, $cb, $prio );
			}
			$late_interceptor->unregister_hooks();
			$live?->register_hooks();
			array_map( 'delete_option', array( 'late_nested', 'late_theme_title', 'late_init_title' ) );
			$_SERVER['REQUEST_URI'] = '/';
			do_action( 'init' );
			delete_option( Test_Language_Runtime::OPTION );
			wp_cache_flush();
			if ( null === $old_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $old_request_uri;
			}
			restore_current_locale();
		}
	}

	private static function path( string $option, string $type = 'string', string $path = '', ?callable $validator = null ): array {
		return array_combine( array( 'option', 'type' ), array( $option, $type ) ) + ( '' !== $path ? array( 'path' => $path ) : array() ) + ( null !== $validator ? array( 'validator' => $validator ) : array() );
	}

	private static function labels( string $k1, string $v1, string $k2 = '', string $v2 = '' ): array {
		return array( 'labels' => '' === $k2 ? array( $k1 => $v1 ) : array_combine( array( $k1, $k2 ), array( $v1, $v2 ) ) );
	}

	private function set_lang( ?string $code, bool $all = false, string $source = 'test' ): void {
		$this->context->replace( new Language_Context( $code, $all, $source ) );
	}

	private function read_in( ?string $code, string $option ): mixed {
		$this->set_lang( $code );
		return get_option( $option );
	}

	private function assert_throws_runtime( callable $callback, string $message = '', ?string $expected_error = null ): void {
		try {
			$callback();
			self::fail( '' !== $message ? $message : 'Expected RuntimeException.' );
		} catch ( RuntimeException $error ) {
			null !== $expected_error && self::assertSame( $expected_error, $error->getMessage() );
		}
	}

	private function seed_default_transition_fixture(): void {
		update_option( 'blogname', 'Deutsch' );
		$this->values->write( 'en', 'blogname', '', 'English' );
	}

	private function transition_languages( ?string $fail_message = null, ?callable $query_runner = null ): Test_Language_Runtime {
		global $wpdb;
		$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry(), $wpdb );
		$prepare    = null === $fail_message ? array( $transition, 'prepare' ) : static function ( string $old, string $next ) use ( $transition, $fail_message ): callable {
			$transition->prepare( $old, $next );
			throw new RuntimeException( $fail_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fixture exception message.
		};
		return Test_Service_Factory::languages( $wpdb, null, $prepare, $query_runner );
	}

	private function assert_default_transition_unchanged( Test_Language_Runtime $languages, wpdb $database ): void {
		self::assertSame( array( 'de', 'Deutsch', array( true, 'English' ) ), array( $languages->catalog->default()?->code, $this->raw_option( $database, 'blogname' ), $this->values->read( 'en', 'blogname', '' ) ) );
	}

	private function assert_cached_reads( Option_Value_Repository $reader, string $lang, array $expected, int $times ): void {
		global $wpdb;
		$measured = $this->count_queries(
			static function () use ( $reader, $lang, $expected, $times ): void {
				for ( $i = 0; $i < $times; ++$i ) {
					self::assertSame( $expected, $reader->read( $lang, 'blogname', '' ) );
				}
			}
		);
		self::assertSame( array(), array_filter( $measured['queries'], static fn( string $q ): bool => str_contains( $q, $wpdb->options ) && str_contains( $q, Option_Value_Repository::OPTION ) ) );
	}

	private function with_option_paths( array $paths, callable $callback ): void {
		$this->with_filter(
			'pwmlang_option_paths',
			static fn( array $entries ): array => array_merge( $entries, $paths ),
			function () use ( $callback ): void {
				$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
				$interceptor->register_hooks();
				try {
					$callback( $interceptor );
				} finally {
					$interceptor->unregister_hooks();
				}
			}
		);
	}

	private function run_worker_scenario( int $temp_count, callable $body, callable $cleanup ): void {
		global $wpdb;
		$db_args = array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $wpdb->prefix );
		$this->without_test_transaction(
			function () use ( $temp_count, $body, $db_args ): void {
				$this->with_temp_files(
					$temp_count,
					function ( array $paths ) use ( $body, $db_args ): void {
						$workers = array();
						$spawn   = function ( string $file, array $args ) use ( &$workers, $db_args ): void {
							$workers[] = $this->start_worker( dirname( __DIR__, 3 ) . '/helpers/' . $file, array_merge( $db_args, $args ) );
						};
						$finish  = function ( array $result_files ) use ( &$workers ): void {
							foreach ( $workers as $index => $worker ) {
								$outcome = $this->finish_worker( $worker );
								unset( $workers[ $index ] );
								self::assertSame( 0, $outcome['exit_code'], $outcome['stdout'] . $outcome['stderr'] );
							}
							foreach ( $result_files as $result_file ) {
								self::assertFileExists( $result_file );
								$decoded = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Worker result file.
								self::assertTrue( $decoded['ok'] ?? false, $decoded['error'] ?? 'Worker failed.' );
							}
						};
						try {
							$body( $paths, $spawn, $finish );
						} finally {
							array_map( array( $this, 'terminate_worker' ), $workers );
						}
					}
				);
			},
			$cleanup
		);
	}

	private function trigger_worker( string $path ): void {
		file_put_contents( $path, 'go' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Worker trigger file.
	}

	private function wait_for_option_update_waiter( string $option, float $timeout_seconds = 5.0 ): void {
		global $wpdb;
		$deadline = microtime( true ) + $timeout_seconds;
		$pattern  = '%' . $wpdb->esc_like( $option ) . '%';
		while ( microtime( true ) < $deadline ) {
			$query = $wpdb->prepare( "SELECT ID FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = 'Query' AND INFO IS NOT NULL AND INFO LIKE %s AND INFO LIKE %s LIMIT 1", '%UPDATE%', $pattern );
			if ( null !== $wpdb->get_var( $query ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				return;
			}
			usleep( 5000 );
		}
		self::fail( 'Timed out waiting for concurrent option writer UPDATE to block on row lock.' );
	}

	private function restore_blogname_and_options( wpdb $database ): void {
		array_map( 'delete_option', array( Test_Language_Runtime::OPTION, Option_Value_Repository::OPTION ) );
		$database->update( $database->options, array( 'option_value' => 'Test Blog' ), array( 'option_name' => 'blogname' ) );
		wp_cache_flush();
	}

	private function raw_option( wpdb $database, string $option, bool $count = false ): mixed {
		$sql   = $count ? 'SELECT COUNT(*) FROM %i WHERE option_name = %s' : 'SELECT option_value FROM %i WHERE option_name = %s';
		$query = $database->prepare( $sql, $database->options, $option ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static query template.
		$value = $database->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return $count ? (int) $value : ( null === $value ? null : maybe_unserialize( $value ) );
	}
}
