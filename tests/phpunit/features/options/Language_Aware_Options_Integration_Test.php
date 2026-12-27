<?php
/**
 * Language-aware option integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Option_Interceptor;
use PressWOW\MultiLanguage\Options\Default_Language_Transition;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;

final class Language_Aware_Options_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Scoped_Context $context;

	private Option_Value_Repository $values;

	private Option_Interceptor $interceptor;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Option_Value_Repository::OPTION );
		wp_cache_flush();

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en', 'fr' ) as $position => $code ) {
			$this->languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_CH',
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->languages->set_default( 'de' );
		$this->context     = new Scoped_Context( new Language_Context( 'de', false, 'test' ) );
		$this->values      = Explicit_Dependency_Test_Factory::option_values();
		$this->interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$this->interceptor->register_hooks();
	}

	public function tear_down(): void {
		global $wpdb;
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		$this->interceptor->unregister_hooks();
		delete_option( Option_Value_Repository::OPTION );
		parent::tear_down();
	}

	public function test_real_option_is_default_and_nondefault_value_falls_back_without_recursion(): void {
		update_option( 'blogname', 'Deutsch' );
		$this->context->replace( new Language_Context( 'en', false, 'test' ) );
		self::assertSame( 'Deutsch', get_option( 'blogname' ) );

		update_option( 'blogname', 'English' );
		self::assertSame( 'English', get_option( 'blogname' ) );

		$this->context->replace( new Language_Context( 'de', false, 'test' ) );
		self::assertSame( 'Deutsch', get_option( 'blogname' ) );
		$this->context->replace( new Language_Context( null, true, 'admin' ) );
		update_option( 'blogname', 'All languages default' );
		self::assertSame( 'All languages default', get_option( 'blogname' ) );
	}

	public function test_read_order_is_current_then_stored_default_then_raw_option(): void {
		update_option( 'blogname', 'Raw default' );
		$this->values->write( 'de', 'blogname', '', 'Stored default' );
		$this->context->replace( new Language_Context( 'en', false, 'test' ) );
		self::assertSame( 'Stored default', get_option( 'blogname' ) );

		$this->values->write( 'en', 'blogname', '', 'Current' );
		self::assertSame( 'Current', get_option( 'blogname' ) );
		$this->context->replace( new Language_Context( 'fr', false, 'test' ) );
		self::assertSame( 'Stored default', get_option( 'blogname' ) );
	}

	public function test_invalid_current_and_default_stored_values_fall_through_in_order(): void {
		update_option( 'blogname', 'Raw default' );
		$this->values->write( 'en', 'blogname', '', array( 'stale' ) );
		$this->values->write( 'de', 'blogname', '', 'Valid default' );
		$this->context->replace( new Language_Context( 'en', false, 'test' ) );
		self::assertSame( 'Valid default', get_option( 'blogname' ) );

		$this->values->write( 'de', 'blogname', '', array( 'also stale' ) );
		self::assertSame( 'Raw default', get_option( 'blogname' ) );
	}

	public function test_nondefault_storage_is_not_autoloaded_and_preserves_serialization(): void {
		global $wpdb;

		update_option( 'blogdescription', 'Beschreibung' );
		$this->context->replace( new Language_Context( 'en', false, 'test' ) );
		update_option( 'blogdescription', 'Description' );

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", Option_Value_Repository::OPTION ),
			ARRAY_A
		);
		self::assertIsArray( $row );
		self::assertFalse( in_array( $row['autoload'], array( 'yes', 'on', 'auto-on', 'auto' ), true ) );
		$stored = maybe_unserialize( $row['option_value'] );
		self::assertSame( 'Description', $stored['en']['blogdescription'][''] );
	}

	public function test_nested_registered_paths_update_and_read_without_touching_unregistered_data(): void {
		$filter = static function ( array $entries ): array {
			$entries[] = array(
				'option' => 'shop_settings',
				'path'   => 'labels.checkout',
				'type'   => 'string',
			);
			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$interceptor->register_hooks();
		try {
			update_option(
				'shop_settings',
				array(
					'labels' => array(
						'checkout' => 'Zahlen',
						'other'    => 'Default',
					),
				)
			);
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			update_option(
				'shop_settings',
				array(
					'labels' => array(
						'checkout' => 'Pay',
						'other'    => 'Ignored',
					),
				)
			);
			self::assertSame(
				array(
					'labels' => array(
						'checkout' => 'Pay',
						'other'    => 'Default',
					),
				),
				get_option( 'shop_settings' )
			);
			$this->context->replace( new Language_Context( 'fr', false, 'test' ) );
			self::assertSame( 'Zahlen', get_option( 'shop_settings' )['labels']['checkout'] );
		} finally {
			$interceptor->unregister_hooks();
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_unregistered_and_invalid_values_are_untouched(): void {
		update_option( 'unregistered_option', array( 'exact' => false ) );
		$this->context->replace( new Language_Context( 'en', false, 'test' ) );
		update_option( 'unregistered_option', array( 'exact' => 0 ) );

		self::assertSame( array( 'exact' => 0 ), get_option( 'unregistered_option' ) );
		self::assertFalse( $this->values->read( 'en', 'unregistered_option', '' )[0] );
	}

	public function test_false_whole_values_short_circuit_safely_and_invalid_updates_are_rejected(): void {
		$filter = static function ( array $entries ): array {
			$entries[] = array(
				'option' => 'custom_boolean',
				'type'   => 'boolean',
			);

			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$interceptor->register_hooks();
		try {
			update_option( 'custom_boolean', true );
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			update_option( 'custom_boolean', false );
			self::assertFalse( get_option( 'custom_boolean' ) );

			update_option( 'custom_boolean', 'invalid' );
			self::assertFalse( get_option( 'custom_boolean' ) );
			$this->context->replace( new Language_Context( 'de', false, 'test' ) );
			self::assertSame( '1', get_option( 'custom_boolean' ), 'The real option retains normal WordPress serialization.' );
		} finally {
			$interceptor->unregister_hooks();
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_compare_and_swap_retries_preserve_concurrent_unrelated_paths_and_refresh_cache(): void {
		global $wpdb;

		get_option( Option_Value_Repository::OPTION );
		$other       = Explicit_Dependency_Test_Factory::option_values( $wpdb );
		$interleaved = false;
		$repository  = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			static function ( int $attempt ) use ( $other, &$interleaved ): void {
				if ( 0 === $attempt && ! $interleaved ) {
					$interleaved = true;
					$other->write( 'en', 'shop_settings', 'labels.other', array( 'exact' => false ) );
				}
			}
		);

		$repository->write( 'en', 'shop_settings', 'labels.checkout', (object) array( 'label' => 'Pay' ) );

		self::assertSame( array( 'exact' => false ), $repository->read( 'en', 'shop_settings', 'labels.other' )[1] );
		self::assertEquals( (object) array( 'label' => 'Pay' ), $repository->read( 'en', 'shop_settings', 'labels.checkout' )[1] );
		self::assertIsArray( get_option( Option_Value_Repository::OPTION ), 'A pre-write notoptions cache entry is invalidated.' );
	}

	public function test_binary_compare_and_swap_preserves_case_only_concurrent_updates(): void {
		global $wpdb;

		$other = Explicit_Dependency_Test_Factory::option_values( $wpdb );
		$other->write( 'en', 'race', 'side', 'lower' );
		$interleaved = false;
		$repository  = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			static function ( int $attempt ) use ( $other, &$interleaved ): void {
				if ( 0 === $attempt && ! $interleaved ) {
					$interleaved = true;
					$other->write( 'en', 'race', 'side', 'LOWER' );
				}
			}
		);

		$repository->write( 'en', 'race', 'target', 'new' );
		self::assertSame( 'LOWER', $repository->read( 'en', 'race', 'side' )[1] );
	}

	public function test_sql_false_is_not_misreported_as_a_noop_or_conflict(): void {
		global $wpdb;

		$repository = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			null,
			static fn(): false => false
		);
		try {
			$repository->write( 'en', 'failed', '', 0 );
			self::fail( 'A false SQL result must fail immediately.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The language-aware option could not be persisted.', $error->getMessage() );
		}
		self::assertFalse( $repository->read( 'en', 'failed', '' )[0] );
	}

	public function test_transient_database_conflict_retries_the_compare_and_swap(): void {
		global $wpdb;

		$queries    = 0;
		$repository = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			null,
			static function ( string $query ) use ( $wpdb, &$queries ): int|false {
				++$queries;
				if ( 1 === $queries ) {
					$wpdb->last_error = 'Record has changed since last read in table wp_options; try restarting transaction';

					return false;
				}

				return $wpdb->query( $query );
			}
		);

		self::assertTrue( $repository->write( 'en', 'retry', '', 'persisted' ) );
		self::assertSame( 2, $queries );
		self::assertSame( array( true, 'persisted' ), $repository->read( 'en', 'retry', '' ) );
	}

	public function test_compare_and_swap_conflicts_are_bounded_and_leave_no_target_value(): void {
		global $wpdb;

		$other = Explicit_Dependency_Test_Factory::option_values( $wpdb );
		$other->write( 'en', 'race', 'seed', true );
		$attempts   = 0;
		$repository = Explicit_Dependency_Test_Factory::option_values(
			$wpdb,
			static function ( int $attempt ) use ( $other, &$attempts ): void {
				++$attempts;
				$other->write( 'en', 'race', 'interference', $attempt );
			}
		);

		try {
			$repository->write( 'en', 'race', 'target', 'never committed' );
			self::fail( 'Every compare-and-swap attempt should conflict.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'The language-aware option changed concurrently. Try again.', $error->getMessage() );
		}

		self::assertSame( 5, $attempts );
		self::assertFalse( $repository->read( 'en', 'race', 'target' )[0] );
	}

	public function test_default_change_archives_old_raw_values_and_promotes_new_values_atomically(): void {
		global $wpdb;

		update_option( 'blogname', 'Deutsch' );
		$this->values->write( 'en', 'blogname', '', 'English' );
		$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry(), $wpdb );
		$languages  = Test_Service_Factory::languages(
			$wpdb,
			null,
			array( $transition, 'prepare' )
		);

		$events   = array();
		$listener = static function () use ( &$events ): void {
			$events[] = 'updated';
		};
		add_action( 'update_option_' . Test_Language_Runtime::OPTION, $listener, 10, 3 );
		try {
			$languages->set_default( 'en' );
			self::assertSame( array(), $events, 'Caller-owned transaction hooks remain unpublished.' );
			$wpdb->query( 'COMMIT' );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			self::assertSame( array( 'updated' ), $events );
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			self::assertSame( 'English', get_option( 'blogname' ) );
			$this->context->replace( new Language_Context( 'de', false, 'test' ) );
			self::assertSame( 'Deutsch', get_option( 'blogname' ) );
			self::assertSame( array( true, 'Deutsch' ), $this->values->read( 'de', 'blogname', '' ) );
			self::assertFalse( $this->values->read( 'en', 'blogname', '' )[0] );
		} finally {
			remove_action( 'update_option_' . Test_Language_Runtime::OPTION, $listener, 10 );
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Option_Value_Repository::OPTION );
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => 'Test Blog' ),
				array( 'option_name' => 'blogname' )
			);
			wp_cache_flush();
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_production_owned_failure_and_control_failure_leave_default_transition_unchanged(): void {
		global $wpdb;

		update_option( 'blogname', 'Deutsch' );
		$this->values->write( 'en', 'blogname', '', 'English' );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry(), $wpdb );
			$failing    = Test_Service_Factory::languages(
			$wpdb,
				null,
				static function ( string $old_code, string $new_code ) use ( $transition ): callable {
					$transition->prepare( $old_code, $new_code );
					throw new RuntimeException( 'Injected owned failure.' );
				}
			);
			try {
				$failing->set_default( 'en' );
				self::fail( 'The owned transition failure should escape.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'Injected owned failure.', $error->getMessage() );
			}
			wp_cache_flush();
			self::assertSame( 'de', $failing->default()?->code );
			self::assertSame( 'Deutsch', $this->raw_option_value( $wpdb, 'blogname' ) );
			self::assertSame( array( true, 'English' ), $this->values->read( 'en', 'blogname', '' ) );

			$control_failure = Test_Service_Factory::languages(
			$wpdb,
				null,
				array( $transition, 'prepare' ),
				static fn( string $query ): false => false
			);
			try {
				$control_failure->set_default( 'en' );
				self::fail( 'A failed START TRANSACTION must stop before mutation.' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'The settings transition could not start.', $error->getMessage() );
			}
			self::assertSame( 'de', $control_failure->default()?->code );
		} finally {
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Option_Value_Repository::OPTION );
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => 'Test Blog' ),
				array( 'option_name' => 'blogname' )
			);
			wp_cache_flush();
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_failed_default_transition_rolls_back_registry_raw_and_translated_values(): void {
		global $wpdb;

		update_option( 'blogname', 'Deutsch' );
		$this->values->write( 'en', 'blogname', '', 'English' );
		$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry(), $wpdb );
		$languages  = Test_Service_Factory::languages(
			$wpdb,
			null,
			static function ( string $old, string $new ) use ( $transition ): void {
				$transition->prepare( $old, $new );
				throw new RuntimeException( 'Injected transition failure.' );
			}
		);

		try {
			$languages->set_default( 'en' );
			self::fail( 'The injected transition failure should escape.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Injected transition failure.', $error->getMessage() );
		}

		self::assertSame( 'de', $languages->default()?->code );
		$this->context->replace( new Language_Context( 'de', false, 'test' ) );
		self::assertSame( 'Deutsch', get_option( 'blogname' ) );
		self::assertFalse( $this->values->read( 'de', 'blogname', '' )[0] );
		self::assertSame( array( true, 'English' ), $this->values->read( 'en', 'blogname', '' ) );
	}

	public function test_default_transition_preserves_nested_value_when_raw_path_cannot_accept_it(): void {
		global $wpdb;

		$filter = static function ( array $entries ): array {
			$entries[] = array(
				'option' => 'nested_transition',
				'path'   => 'labels.title',
				'type'   => 'string',
			);

			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		try {
			update_option( 'nested_transition', array( 'unrelated' => true ) );
			$this->values->write( 'en', 'nested_transition', 'labels.title', 'English title' );
			$transition = Explicit_Dependency_Test_Factory::default_transition( new Option_Registry(), $wpdb );
			$languages  = Test_Service_Factory::languages(
			$wpdb,
				null,
				array( $transition, 'prepare' )
			);
			$languages->set_default( 'en' );

			self::assertSame( array( true, 'English title' ), $this->values->read( 'en', 'nested_transition', 'labels.title' ) );
			self::assertSame( array( 'unrelated' => true ), get_option( 'nested_transition' ) );
		} finally {
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_recursive_registered_validator_reads_raw_value_once(): void {
		$calls  = 0;
		$filter = static function ( array $entries ) use ( &$calls ): array {
			$entries[] = array(
				'option'    => 'recursive_option',
				'type'      => 'string',
				'validator' => static function () use ( &$calls ): bool {
					++$calls;
					return 'Raw' === get_option( 'recursive_option' );
				},
			);

			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$interceptor->register_hooks();
		try {
			update_option( 'recursive_option', 'Raw' );
			$this->values->write( 'en', 'recursive_option', '', 'Translated' );
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			self::assertSame( 'Translated', get_option( 'recursive_option' ) );
			self::assertSame( 1, $calls );
		} finally {
			$interceptor->unregister_hooks();
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_nondefault_add_and_update_preserve_real_row_and_publish_truthful_hooks(): void {
		global $wpdb;

		$filter = static function ( array $entries ): array {
			$entries[] = array(
				'option' => 'missing_boolean',
				'type'   => 'boolean',
			);
			$entries[] = array(
				'option' => 'core_boolean',
				'type'   => 'boolean',
			);
			$entries[] = array(
				'option' => 'missing_update',
				'type'   => 'string',
			);

			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$interceptor->register_hooks();
		$events   = array();
		$listener = static function ( string $option, string $language, mixed $old, mixed $new ) use ( &$events ): void {
			$events[] = compact( 'option', 'language', 'old', 'new' );
		};
		add_action( 'pwmlang_option_added', $listener, 10, 4 );
		add_action( 'pwmlang_option_updated', $listener, 10, 4 );
		try {
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			self::assertTrue( $interceptor->add( 'missing_boolean', false ) );
			self::assertFalse( $interceptor->add( 'missing_boolean', false ), 'A duplicate translated add is a truthful no-op.' );
			self::assertFalse( get_option( 'missing_boolean' ) );
			self::assertSame( 0, $this->raw_option_count( $wpdb, 'missing_boolean' ) );

			self::assertFalse( update_option( 'missing_update', 'English' ), 'Core reports its intentionally short-circuited write as false.' );
			self::assertSame( 'English', get_option( 'missing_update' ) );
			self::assertSame( 0, $this->raw_option_count( $wpdb, 'missing_update' ) );
			self::assertTrue( $interceptor->update( 'missing_update', 'English 2' ) );
			self::assertFalse( $interceptor->update( 'missing_update', 'English 2' ) );
			self::assertSame( 'English 2', get_option( 'missing_update' ) );

			try {
				add_option( 'core_boolean', false );
				self::fail( 'Core add_option() must be rejected before it can create the default-language row.' );
			} catch ( \RuntimeException $error ) {
				self::assertStringContainsString( 'Option_Interceptor::add()', $error->getMessage() );
			}
			self::assertSame( 0, $this->raw_option_count( $wpdb, 'core_boolean' ) );
			self::assertFalse( get_option( 'core_boolean' ) );
			self::assertTrue( add_option( 'unrelated_after_rejected_add', 'safe' ) );
			self::assertSame( 'safe', get_option( 'unrelated_after_rejected_add' ) );

			self::assertCount( 3, $events );
			self::assertSame( array( 'missing_boolean', 'missing_update', 'missing_update' ), array_column( $events, 'option' ) );
		} finally {
			delete_option( 'unrelated_after_rejected_add' );
			remove_action( 'pwmlang_option_added', $listener, 10 );
			remove_action( 'pwmlang_option_updated', $listener, 10 );
			$interceptor->unregister_hooks();
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_service_add_and_update_sanitize_once_and_publish_effective_values(): void {
		$filter = static function ( array $entries ): array {
			$entries[] = array(
				'option' => 'sanitized_add',
				'type'   => 'string',
			);
			$entries[] = array(
				'option' => 'sanitized_nested',
				'path'   => 'labels.title',
				'type'   => 'string',
			);

			return $entries;
		};
		add_filter( 'pwmlang_option_paths', $filter );
		$add_calls    = 0;
		$update_calls = 0;

		$sanitize_add = static function ( mixed $value ) use ( &$add_calls ): mixed {
			++$add_calls;

			return is_string( $value ) ? trim( $value ) : $value;
		};
		$sanitize_update = static function ( mixed $value ) use ( &$update_calls ): mixed {
			++$update_calls;
			if ( is_array( $value ) && isset( $value['labels']['title'] ) ) {
				$value['labels']['title'] = trim( $value['labels']['title'] );
			}

			return $value;
		};
		add_filter( 'sanitize_option_sanitized_add', $sanitize_add );
		add_filter( 'sanitize_option_sanitized_nested', $sanitize_update );
		$interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$interceptor->register_hooks();
		$events   = array();
		$listener = static function ( string $option, string $language, mixed $old, mixed $new ) use ( &$events ): void {
			$events[ $option ] = compact( 'language', 'old', 'new' );
		};
		add_action( 'pwmlang_option_added', $listener, 10, 4 );
		add_action( 'pwmlang_option_updated', $listener, 10, 4 );
		try {
			update_option(
				'sanitized_nested',
				array(
					'labels' => array( 'title' => 'Default title' ),
					'server' => 'preserved',
				)
			);
			$update_calls = 0;
			$this->context->replace( new Language_Context( 'en', false, 'test' ) );

			self::assertTrue( $interceptor->add( 'sanitized_add', '  Clean add  ' ) );
			self::assertTrue(
				$interceptor->update(
					'sanitized_nested',
					array(
						'labels' => array( 'title' => '  Clean update  ' ),
						'caller' => 'must not be published',
					)
				)
			);

			self::assertSame( 1, $add_calls );
			self::assertSame( 1, $update_calls );
			self::assertSame(
				array(
					'language' => 'en',
					'old'      => false,
					'new'      => 'Clean add',
				),
				$events['sanitized_add']
			);
			self::assertSame(
				array(
					'language' => 'en',
					'old'      => array(
						'labels' => array( 'title' => 'Default title' ),
						'server' => 'preserved',
					),
					'new'      => array(
						'labels' => array( 'title' => 'Clean update' ),
						'server' => 'preserved',
					),
				),
				$events['sanitized_nested']
			);
		} finally {
			remove_action( 'pwmlang_option_added', $listener, 10 );
			remove_action( 'pwmlang_option_updated', $listener, 10 );
			$interceptor->unregister_hooks();
			remove_filter( 'sanitize_option_sanitized_add', $sanitize_add );
			remove_filter( 'sanitize_option_sanitized_nested', $sanitize_update );
			remove_filter( 'pwmlang_option_paths', $filter );
		}
	}

	public function test_independent_requests_preserve_unrelated_updates_without_persistent_object_cache(): void {
		global $wpdb;

		self::assertTrue( function_exists( 'proc_open' ) );
		$directory = sys_get_temp_dir() . '/pwmlang-options-' . wp_generate_uuid4();
		self::assertTrue( mkdir( $directory ) );
		$trigger   = $directory . '/trigger';
		$processes = array();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			foreach ( array( 'labels.first', 'labels.second' ) as $index => $path ) {
				$ready   = $directory . '/ready-' . $index;
				$result  = $directory . '/result-' . $index . '.json';
				$command = array(
					...pwmlang_php_worker_prefix(),
					dirname( __DIR__, 3 ) . '/helpers/concurrent-option-value-worker.php',
					ABSPATH,
					dirname( __DIR__, 4 ),
					DB_HOST,
					DB_USER,
					DB_PASSWORD,
					DB_NAME,
					$wpdb->prefix,
					'en',
					'shop_settings',
					$path,
					$ready,
					$trigger,
					$result,
				);
				$pipes   = array();
				$process = proc_open(
					$command,
					array(
						1 => array( 'pipe', 'w' ),
						2 => array( 'pipe', 'w' ),
					),
					$pipes
				);
				self::assertIsResource( $process );
				$processes[] = compact( 'process', 'pipes', 'ready', 'result' );
			}

			$deadline = microtime( true ) + 5;
			while ( microtime( true ) < $deadline && ! ( file_exists( $processes[0]['ready'] ) && file_exists( $processes[1]['ready'] ) ) ) {
				usleep( 20000 );
			}
			self::assertFileExists( $processes[0]['ready'] );
			self::assertFileExists( $processes[1]['ready'] );
			touch( $trigger );

			foreach ( $processes as $index => $worker ) {
				$stdout = stream_get_contents( $worker['pipes'][1] );
				$stderr = stream_get_contents( $worker['pipes'][2] );
				fclose( $worker['pipes'][1] );
				fclose( $worker['pipes'][2] );
				self::assertSame( 0, proc_close( $worker['process'] ), $stdout . $stderr );
				$processes[ $index ]['process'] = null;
				self::assertFileExists( $worker['result'] );
				$result = json_decode( (string) file_get_contents( $worker['result'] ), true, 512, JSON_THROW_ON_ERROR );
				self::assertTrue( $result['ok'] ?? false, $result['error'] ?? 'Worker failed.' );
			}

			self::assertSame( 'value-labels.first', $this->values->read( 'en', 'shop_settings', 'labels.first' )[1] );
			self::assertSame( 'value-labels.second', $this->values->read( 'en', 'shop_settings', 'labels.second' )[1] );
		} finally {
			foreach ( $processes as $worker ) {
				if ( is_resource( $worker['process'] ) ) {
					proc_terminate( $worker['process'], 9 );
					proc_close( $worker['process'] );
				}
			}
			delete_option( Option_Value_Repository::OPTION );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
			$files = glob( $directory . '/*' );
			foreach ( false === $files ? array() : $files as $file ) {
				unlink( $file );
			}
			rmdir( $directory );
		}
	}

	public function test_production_owned_default_transition_serializes_with_stale_independent_writer(): void {
		global $wpdb;

		update_option( 'blogname', 'Deutsch' );
		$this->values->write( 'en', 'blogname', '', 'English' );
		$directory = sys_get_temp_dir() . '/pwmlang-default-' . wp_generate_uuid4();
		self::assertTrue( mkdir( $directory ) );
		$writer_ready       = $directory . '/writer-ready';
		$writer_trigger     = $directory . '/writer-trigger';
		$writer_result      = $directory . '/writer-result.json';
		$transition_ready   = $directory . '/transition-ready';
		$transition_trigger = $directory . '/transition-trigger';
		$transition_result  = $directory . '/transition-result.json';
		$processes          = array();
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			$writer      = array(
				...pwmlang_php_worker_prefix(),
				dirname( __DIR__, 3 ) . '/helpers/concurrent-option-value-worker.php',
				ABSPATH,
				dirname( __DIR__, 4 ),
				DB_HOST,
				DB_USER,
				DB_PASSWORD,
				DB_NAME,
				$wpdb->prefix,
				'en',
				'race',
				'unrelated',
				$writer_ready,
				$writer_trigger,
				$writer_result,
			);
			$processes[] = $this->start_worker( $writer );
			$this->wait_for_file( $writer_ready );

			$transition  = array(
				...pwmlang_php_worker_prefix(),
				dirname( __DIR__, 3 ) . '/helpers/concurrent-default-transition-worker.php',
				ABSPATH,
				dirname( __DIR__, 4 ),
				DB_HOST,
				DB_USER,
				DB_PASSWORD,
				DB_NAME,
				$wpdb->prefix,
				$transition_ready,
				$transition_trigger,
				$transition_result,
			);
			$processes[] = $this->start_worker( $transition );
			$this->wait_for_file( $transition_ready );
			touch( $writer_trigger );
			usleep( 50000 );
			touch( $transition_trigger );

			foreach ( $processes as $process ) {
				$this->finish_worker( $process );
			}
			$processes = array();
			foreach ( array( $writer_result, $transition_result ) as $result_file ) {
				$result = json_decode( (string) file_get_contents( $result_file ), true, 512, JSON_THROW_ON_ERROR );
				self::assertTrue( $result['ok'] ?? false, $result['error'] ?? 'Worker failed.' );
			}

			wp_cache_flush();
			self::assertSame( 'en', $this->languages->default()?->code );
			self::assertSame( 'English', $this->raw_option_value( $wpdb, 'blogname' ) );
			self::assertSame( array( true, 'Deutsch' ), $this->values->read( 'de', 'blogname', '' ) );
			self::assertFalse( $this->values->read( 'en', 'blogname', '' )[0] );
			self::assertSame( 'value-unrelated', $this->values->read( 'en', 'race', 'unrelated' )[1] );
		} finally {
			foreach ( $processes as $process ) {
				$this->terminate_worker( $process );
			}
			delete_option( Test_Language_Runtime::OPTION );
			delete_option( Option_Value_Repository::OPTION );
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => 'Test Blog' ),
				array( 'option_name' => 'blogname' )
			);
			wp_cache_flush();
			$files = glob( $directory . '/*' );
			foreach ( false === $files ? array() : $files as $file ) {
				unlink( $file );
			}
			rmdir( $directory );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function raw_option_count( wpdb $database, string $option ): int {
		$query = $database->prepare(
			'SELECT COUNT(*) FROM %i WHERE option_name = %s',
			$database->options,
			$option
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $database->get_var( $query );
	}

	private function raw_option_value( wpdb $database, string $option ): mixed {
		$query = $database->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s',
			$database->options,
			$option
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $database->get_var( $query );

		return null === $value ? null : maybe_unserialize( $value );
	}

	/**
	 * @param array<int, string> $command Worker command.
	 * @return array{process: resource, pipes: array<int, resource>}
	 */
	private function start_worker( array $command ): array {
		$pipes   = array();
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );

		return compact( 'process', 'pipes' );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>} $worker Worker.
	 */
	private function finish_worker( array $worker ): void {
		$stdout = stream_get_contents( $worker['pipes'][1] );
		$stderr = stream_get_contents( $worker['pipes'][2] );
		fclose( $worker['pipes'][1] );
		fclose( $worker['pipes'][2] );
		self::assertSame( 0, proc_close( $worker['process'] ), $stdout . $stderr );
	}

	/**
	 * @param array{process: resource, pipes: array<int, resource>} $worker Worker.
	 */
	private function terminate_worker( array $worker ): void {
		$status = proc_get_status( $worker['process'] );
		if ( $status['running'] ) {
			proc_terminate( $worker['process'], 9 );
		}
		foreach ( $worker['pipes'] as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		proc_close( $worker['process'] );
	}

	private function wait_for_file( string $file ): void {
		$deadline = microtime( true ) + 5;
		while ( ! file_exists( $file ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		self::assertFileExists( $file );
	}

	public function test_option_value_repository_memoizes_missing_and_populated_reads_and_invalidates_peers(): void {
		global $wpdb;

		delete_option( Option_Value_Repository::OPTION );
		wp_cache_flush();
		$this->languages->add(
			array(
				'code'        => 'it',
				'locale'      => 'it_IT',
				'name'        => 'IT',
				'native_name' => 'Italiano',
				'direction'   => 'ltr',
				'position'    => 3,
				'active'      => true,
				'flag'        => 'it',
			)
		);

		$reader         = Explicit_Dependency_Test_Factory::option_values();
		$peer           = Explicit_Dependency_Test_Factory::option_values();
		$option_queries = 0;
		$counter        = static function ( string $query ) use ( &$option_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->options ) && str_contains( $query, Option_Value_Repository::OPTION ) ) {
				++$option_queries;
			}

			return $query;
		};
		add_filter( 'query', $counter );

		try {
			self::assertSame( array( false, null ), $reader->read( 'en', 'blogname', '' ) );
			$gen_after_miss     = $reader->read_generation();
			$queries_after_miss = $option_queries;

			for ( $i = 0; $i < 4; ++$i ) {
				self::assertSame( array( false, null ), $reader->read( 'en', 'blogname', '' ) );
			}
			self::assertSame( $gen_after_miss, $reader->read_generation() );
			self::assertSame( $queries_after_miss, $option_queries );

			self::assertTrue( $peer->write( 'en', 'blogname', '', 'English Name' ) );
			self::assertGreaterThan( $gen_after_miss, $reader->read_generation() );
			$gen_after_write = $reader->read_generation();
			self::assertSame( array( true, 'English Name' ), $reader->read( 'en', 'blogname', '' ) );

			$queries_after_write = $option_queries;
			for ( $i = 0; $i < 3; ++$i ) {
				self::assertSame( array( true, 'English Name' ), $reader->read( 'en', 'blogname', '' ) );
			}
			self::assertSame( $queries_after_write, $option_queries );

			self::assertTrue( $peer->write_many( 'fr', 'blogname', array( '' => 'Nom FR' ) ) );
			self::assertGreaterThan( $gen_after_write, $reader->read_generation() );
			$gen_after_many = $reader->read_generation();
			self::assertSame( array( true, 'Nom FR' ), $reader->read( 'fr', 'blogname', '' ) );

			$peer->migrate_language( 'fr', 'it' );
			self::assertGreaterThan( $gen_after_many, $reader->read_generation() );
			$gen_after_migrate = $reader->read_generation();
			self::assertSame( array( false, null ), $reader->read( 'fr', 'blogname', '' ) );
			self::assertSame( array( true, 'Nom FR' ), $reader->read( 'it', 'blogname', '' ) );

			wp_cache_flush();
			self::assertSame( array( true, 'English Name' ), $reader->read( 'en', 'blogname', '' ) );
			self::assertSame( $gen_after_migrate + 1, $reader->read_generation() );
		} finally {
			remove_filter( 'query', $counter );
		}
	}

	public function test_late_option_paths_registered_on_after_setup_theme_and_init_are_bound_with_deduped_errors(): void {
		$this->interceptor->unregister_hooks();

		$old_request_uri  = $_SERVER['REQUEST_URI'] ?? null;
		$live_interceptor = null;
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof Option_Interceptor ) {
				$live_interceptor = $service;
				$live_interceptor->unregister_hooks();
				break;
			}
		}

		$late_theme_registered = false;
		$late_init_registered  = false;
		$error_events          = array();

		$path_filter          = static function ( array $paths ) use ( &$late_theme_registered, &$late_init_registered ): array {
			$paths[] = array(
				'option' => 'late_nested',
				'path'   => 'labels.first',
				'type'   => 'string',
			);
			if ( $late_theme_registered ) {
				$paths[] = array(
					'option' => 'late_nested',
					'path'   => 'labels.second',
					'type'   => 'string',
				);
				$paths[] = array(
					'option' => 'late_theme_title',
					'type'   => 'string',
				);
				$paths[] = array(
					'option' => '',
					'type'   => 'string',
				);
			}
			if ( $late_init_registered ) {
				$paths[] = array(
					'option' => 'late_init_title',
					'type'   => 'string',
				);
			}

			return $paths;
		};
		$on_after_setup_theme = static function () use ( &$late_theme_registered ): void {
			$late_theme_registered = true;
		};
		$on_init              = static function () use ( &$late_init_registered ): void {
			$late_init_registered = true;
		};
		$error_listener       = static function ( string $code, string $message ) use ( &$error_events ): void {
			$error_events[] = array( $code, $message );
		};

		add_filter( 'pwmlang_option_paths', $path_filter );
		add_action( 'after_setup_theme', $on_after_setup_theme, 10 );
		add_action( 'init', $on_init, 5 );
		add_action( 'pwmlang_option_registration_error', $error_listener, 10, 2 );

		$late_interceptor = new Option_Interceptor( new Option_Registry(), $this->values, $this->languages->catalog, $this->context );
		$late_interceptor->register_hooks();

		try {
			update_option(
				'late_nested',
				array(
					'labels' => array(
						'first'  => 'Erster DE',
						'second' => 'Zweiter DE',
					),
				)
			);
			update_option( 'late_theme_title', 'Theme DE' );
			update_option( 'late_init_title', 'Init DE' );

			do_action( 'after_setup_theme' );
			self::assertCount( 1, $error_events );

			$this->context->replace( new Language_Context( 'en', false, 'test' ) );
			update_option( 'late_theme_title', 'Theme EN' );
			update_option(
				'late_nested',
				array(
					'labels' => array(
						'first'  => 'Erster DE',
						'second' => 'Second EN',
					),
				)
			);
			self::assertSame( 'Theme EN', get_option( 'late_theme_title' ) );
			self::assertSame( 'Second EN', get_option( 'late_nested' )['labels']['second'] );

			do_action( 'init' );
			self::assertCount( 1, $error_events );
			update_option( 'late_init_title', 'Init EN' );
			self::assertSame( 'Init EN', get_option( 'late_init_title' ) );

			$this->context->replace( new Language_Context( 'de', false, 'test' ) );
			self::assertSame( 'Theme DE', get_option( 'late_theme_title' ) );
			self::assertSame( 'Zweiter DE', get_option( 'late_nested' )['labels']['second'] );
			self::assertSame( 'Init DE', get_option( 'late_init_title' ) );
		} finally {
			remove_filter( 'pwmlang_option_paths', $path_filter );
			remove_action( 'after_setup_theme', $on_after_setup_theme, 10 );
			remove_action( 'init', $on_init, 5 );
			remove_action( 'pwmlang_option_registration_error', $error_listener, 10 );
			$late_interceptor->unregister_hooks();
			if ( null !== $live_interceptor ) {
				$live_interceptor->register_hooks();
			}
			delete_option( 'late_nested' );
			delete_option( 'late_theme_title' );
			delete_option( 'late_init_title' );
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
}
