<?php
/**
 * Language registry integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;

final class Language_Services_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $registry;

	public function set_up(): void {
		parent::set_up();
		$this->registry = Test_Service_Factory::languages();
	}

	public function test_activation_keeps_the_registry_empty_and_enabled_types_require_an_active_default(): void {
		pwmlang_activate();
		self::assertSame( array(), $this->registry->catalog->all() );
		self::assertNull( $this->registry->catalog->default() );
		update_option( Test_Language_Runtime::OPTION, array_combine( array( 'languages', 'default_language', 'post_type_modes' ), array( array(), '', array( 'post' => 'linked' ) ) ), false );
		$this->expectException( DomainException::class );
		( new Multilingual_Settings_Validator() )->validate( get_option( Test_Language_Runtime::OPTION, array() ) );
	}

	public function test_registry_orders_active_languages_and_retains_inactive_languages(): void {
		$this->add_languages( array( array( 'de', 20, true ), array( 'en', 10, true ), array( 'fr', 5, false ) ), 'de' );
		self::assertSame( array( 'en', 'de' ), array_keys( $this->registry->catalog->all( true ) ) );
		self::assertSame( array( 'fr', 'en', 'de' ), array_keys( $this->registry->catalog->all() ) );
		self::assertSame( 'de', $this->registry->catalog->default()->code );
		self::assertSame( $this->registry->catalog->get( 'de' ), $this->registry->catalog->get( 'de' ) );
		$this->registry->commands->reorder( array( 'de', 'fr', 'en' ) );
		self::assertSame( array( 'de', 'fr', 'en' ), array_keys( $this->registry->catalog->all() ) );
		self::assertFalse( $this->registry->catalog->get( 'fr' )->active );
	}

	public function test_narrow_services_commit_ordinary_and_staged_commands_through_shared_snapshots(): void {
		global $wpdb;
		$validator    = new Language_Validator( new Flag_Registry() );
		$settings     = Explicit_Dependency_Test_Factory::settings( $wpdb );
		$cfg_valid    = new Multilingual_Settings_Validator();
		$mutations    = new Language_Mutation_Commands( $validator, $settings, $cfg_valid );
		$commands     = new Language_Commands( $validator, $settings, $cfg_valid );
		$catalog      = new Language_Catalog( $validator, $settings );
		$availability = new Language_Availability( $settings );
		$commands->add( $this->data( 'de', 10, true ) );
		$commands->add( $this->data( 'en', 20, true ) );
		$commands->set_default( 'en' );
		$commands->reorder( array( 'en', 'de' ) );
		$commands->update( 'de', array( 'name' => 'Deutsch' ) );
		self::assertSame( 'ch', $availability->canonical_code( 'ch' ) );
		$mutations->plan_code_change( 'de', 'ch', 'language-code-de-ch' );
		self::assertSame( array( 'en', 'de' ), array_keys( $catalog->all() ) );
		self::assertSame( array( 'Deutsch', 'changing', 'de', true ), array( $catalog->get( 'de' )?->name, $mutations->mutation( 'de' )['state'] ?? null, $availability->canonical_code( 'ch' ), $availability->accepts_content_writes( 'de' ) ) );
	}

	public function test_availability_refreshes_after_repository_option_callbacks_are_removed(): void {
		$this->registry->commands->add( $this->data( 'de', 0, true ) );
		self::assertTrue( $this->registry->availability->is_publicly_readable( 'de' ) );
		$callback = array( $this->registry->settings, 'handle_option_change' );
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			remove_action( $hook, $callback );
		}
		$settings                              = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['languages']['de']['active'] = false;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		self::assertFalse( $this->registry->availability->is_publicly_readable( 'de' ) );
	}

	public function test_staged_mutations_cover_companion_rollback_unfreeze_cancellation_and_finalization(): void {
		$this->add_languages( array( array( 'de', 0, true ), array( 'en', 1, true ) ), 'en' );
		$m = $this->registry->mutations;
		$a = $this->registry->availability;
		$c = $this->registry->catalog;

		$fail = static function (): never {
			throw new RuntimeException( 'Companion failed.' );
		};
		$this->assert_throws( RuntimeException::class, static fn() => $m->plan_delete( 'de', 'en', 'rolled-back-delete', $fail ), 'Companion failed.' );
		self::assertSame( array( null, true ), array( $m->mutation( 'de' ), $c->get( 'de' )?->active ) );
		$m->plan_code_change( 'de', 'ch' );
		self::assertTrue( $a->is_frozen( 'de' ) );
		$m->cancel( 'de' );
		self::assertSame( array( 'cancelling', true ), array( $m->mutation( 'de' )['state'] ?? null, $a->is_frozen( 'de' ) ) );
		$m->finalize_cancellation( 'de' );
		$this->registry->commands->update( 'de', array( 'name' => 'Swiss German' ) );
		self::assertSame( 'Swiss German', $c->get( 'de' )?->name );
		$m->plan_delete( 'de', 'en', 'cancel-delete-de' );
		$m->cancel( 'de' );
		self::assertSame( array( false, true ), array( $c->get( 'de' )?->active ?? true, $a->is_frozen( 'de' ) ) );
		$m->finalize_cancellation( 'de' );
		self::assertSame( array( null, true ), array( $m->mutation( 'de' ), $c->get( 'de' )?->active ?? false ) );
		$m->plan_code_change( 'de', 'ch', 'code-de-ch' );
		$m->prepare_code_finalization( 'de', 'ch' );
		self::assertSame( 'finalizing', $m->mutation( 'de' )['state'] ?? null );
		$m->finalize_code_change( 'de', 'ch' );
		self::assertSame( array( null, 'ch', array( 'de' ) ), array( $c->get( 'de' ), $c->get( 'ch' )?->code, $c->retired_codes() ) );
		$m->plan_delete( 'ch', 'en', 'delete-ch' );
		$m->finalize_deletion( 'ch', 'en' );
		self::assertNull( $c->get( 'ch' ) );
		$m->plan_code_change( 'en', 'it' );
		self::assertSame( 'changing', $m->mutation( 'en' )['state'] ?? null );
	}

	public function test_direct_command_companion_failure_rolls_back_its_write_and_settings_candidate(): void {
		global $wpdb;
		$marker = 'pwmlang_command_companion_marker';
		update_option( $marker, 'before', false );
		$companion = static function () use ( $wpdb, $marker ): never {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $wpdb->options, 'before failure', $marker ) );
			throw new RuntimeException( 'Companion failed.' );
		};
		$this->assert_throws( RuntimeException::class, fn() => $this->registry->commands->add( $this->data( 'de', 0, true ), $companion ), 'Companion failed.' );
		self::assertNull( $this->registry->catalog->get( 'de' ) );
		self::assertSame( 'before', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $marker ) ) );
		delete_option( $marker );
	}

	/**
	 * @dataProvider guarded_language_mutations
	 */
	public function test_default_frozen_and_replacement_guards_reject_conflicting_mutations( string $setup_state, string $operation ): void {
		$this->add_languages( array( array( 'de', 0, true ), array( 'en', 1, true ), array( 'fr', 2, true ) ), 'default' === $setup_state ? 'de' : 'fr' );
		if ( str_starts_with( $setup_state, 'frozen_' ) ) {
			$this->registry->mutations->plan_code_change( 'en', 'it' );
		} elseif ( str_starts_with( $setup_state, 'replacement_' ) ) {
			$this->registry->mutations->plan_delete( 'de', 'en' );
		}
		if ( str_ends_with( $setup_state, '_cancelling' ) ) {
			$this->registry->mutations->cancel( str_starts_with( $setup_state, 'frozen_' ) ? 'en' : 'de' );
		}

		$this->expectException( DomainException::class );
		match ( $operation ) {
			'disable_default'       => $this->registry->commands->activate( 'de', false ),
			'delete_default'        => $this->registry->mutations->plan_delete( 'de', 'en' ),
			'update_default_active' => $this->registry->commands->update( 'de', array( 'active' => false ) ),
			'update_frozen'         => $this->registry->commands->update( 'en', array( 'name' => 'Frozen' ) ),
			'default_frozen'        => $this->registry->commands->set_default( 'en' ),
			'replacement_frozen'    => $this->registry->mutations->plan_delete( 'de', 'en' ),
			'reuse_reserved_target' => $this->registry->commands->add( $this->data( 'it', 3, true ) ),
			'disable_replacement'   => $this->registry->commands->activate( 'en', false ),
			'delete_replacement'    => $this->registry->mutations->plan_delete( 'en', 'fr' ),
			'rename_replacement'    => $this->registry->mutations->plan_code_change( 'en', 'it' ),
		};
	}

	/** @return array<string, array{string, string}> */
	public function guarded_language_mutations(): array {
		return array(
			'disable default'                         => array( 'default', 'disable_default' ),
			'delete default'                          => array( 'default', 'delete_default' ),
			'update cannot bypass active invariant'   => array( 'default', 'update_default_active' ),
			'update frozen changing language'         => array( 'frozen_changing', 'update_frozen' ),
			'make frozen changing language default'   => array( 'frozen_changing', 'default_frozen' ),
			'use frozen changing as replacement'      => array( 'frozen_changing', 'replacement_frozen' ),
			'make frozen cancelling language default' => array( 'frozen_cancelling', 'default_frozen' ),
			'use frozen cancelling as replacement'    => array( 'frozen_cancelling', 'replacement_frozen' ),
			'reuse cancelling code-change target'     => array( 'frozen_cancelling', 'reuse_reserved_target' ),
			'disable reserved deleting replacement'   => array( 'replacement_deleting', 'disable_replacement' ),
			'delete reserved deleting replacement'    => array( 'replacement_deleting', 'delete_replacement' ),
			'rename reserved deleting replacement'    => array( 'replacement_deleting', 'rename_replacement' ),
			'disable reserved cancelling replacement' => array( 'replacement_cancelling', 'disable_replacement' ),
			'delete reserved cancelling replacement'  => array( 'replacement_cancelling', 'delete_replacement' ),
			'rename reserved cancelling replacement'  => array( 'replacement_cancelling', 'rename_replacement' ),
		);
	}

	/**
	 * @dataProvider cas_retry_scenarios
	 */
	public function test_cas_retries_preserve_interleaved_writes_and_option_autoload( bool $start_absent ): void {
		global $wpdb;
		$interleaved = false;
		if ( $start_absent ) {
			delete_option( Test_Language_Runtime::OPTION );
			$concurrent = Test_Service_Factory::languages();
			$writer     = $this->interleaving_writer( $interleaved, static fn() => $concurrent->commands->add( self::language( 'en', position: 1 ) ) );
			$writer->commands->add( $this->data( 'de', 0, true ) );
			self::assertTrue( $interleaved );
			self::assertSame( array( 'de', 'en' ), array_keys( $writer->catalog->all() ) );
			self::assertSame( 'off', $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, Test_Language_Runtime::OPTION ) ) );
			return;
		}
		$this->registry->commands->add( $this->data( 'de', 0, true ) );
		$writer = $this->interleaving_writer( $interleaved, fn() => $this->patch_raw_language( 'en', self::language( 'en', position: 1 ) ) );
		$writer->commands->update( 'de', array( 'name' => 'Updated German' ) );
		self::assertSame( array( true, 'Updated German', 'English' ), array( $interleaved, $writer->catalog->get( 'de' )?->name, $writer->catalog->get( 'en' )?->name ) );
	}

	/** @return array<string, array{bool}> */
	public function cas_retry_scenarios(): array {
		return array(
			'absent option creation'  => array( true ),
			'existing snapshot retry' => array( false ),
		);
	}

	/**
	 * @dataProvider concurrent_staged_states
	 */
	public function test_interleaved_staged_state_cannot_be_overwritten_by_ordinary_mutations( string $state ): void {
		$this->add_languages( array( array( 'de', 0, true ), array( 'en', 1, true ), array( 'fr', 2, true ) ), 'fr' );
		$concurrent  = Test_Service_Factory::languages();
		$interleaved = false;
		$writer      = $this->interleaving_writer(
			$interleaved,
			static function () use ( $concurrent, $state ): void {
				if ( 'deleting' === $state ) {
					$concurrent->mutations->plan_delete( 'de', 'en' );
					return;
				}
				$concurrent->mutations->plan_code_change( 'de', 'it' );
				if ( 'cancelling' === $state ) {
					$concurrent->mutations->cancel( 'de' );
				}
			}
		);
		$this->assert_throws(
			DomainException::class,
			static fn() => match ( $state ) {
				'changing' => $writer->commands->set_default( 'de' ),
				'deleting' => $writer->commands->reorder( array( 'fr', 'en', 'de' ) ),
				default    => $writer->commands->update( 'de', array( 'name' => 'Stale writer' ) ),
			}
		);
		self::assertSame( array( true, $state, 'De' ), array( $interleaved, $concurrent->mutations->mutation( 'de' )['state'], $concurrent->catalog->get( 'de' )->name ) );
	}

	/** @return array<string, array{string}> */
	public function concurrent_staged_states(): array {
		return array(
			'changing'   => array( 'changing' ),
			'deleting'   => array( 'deleting' ),
			'cancelling' => array( 'cancelling' ),
		);
	}

	/**
	 * @dataProvider silent_or_failing_mutation_modes
	 */
	public function test_noop_sql_failure_and_exhausted_conflicts_preserve_state_and_emit_no_option_hooks( string $mode ): void {
		global $wpdb;
		$this->add_languages( array( array( 'de', 0, true ), array( 'en', 1, true ), array( 'fr', 2, true ) ), 'de' );
		if ( 'noop' === $mode ) {
			$measured = array();
			$events   = $this->record_option_hooks(
				function () use ( &$measured ): void {
					$measured = $this->count_queries( fn() => $this->registry->commands->set_default( 'de' ) );
				}
			);
			$updates  = array_filter( $measured['queries'], static fn( string $q ): bool => str_starts_with( ltrim( $q ), 'UPDATE ' ) && str_contains( $q, Test_Language_Runtime::OPTION ) );
			self::assertSame( array( array(), array(), 'de' ), array( $updates, $events, $this->registry->catalog->default()->code ) );
			return;
		}
		if ( 'sql_failure' === $mode ) {
			$events = $this->record_option_hooks( fn() => $this->with_broken_settings_update( fn() => $this->assert_throws( RuntimeException::class, fn() => $this->registry->commands->update( 'de', array( 'name' => 'Must not persist' ) ) ) ) );
			self::assertSame( array( array(), 'De' ), array( $events, $this->registry->catalog->get( 'de' )->name ) );
			return;
		}
		$this->registry->commands->set_default( 'fr' );
		$this->registry->mutations->plan_code_change( 'de', 'it' );
		$attempts = 0;
		$writer   = Test_Service_Factory::languages(
			$wpdb,
			function ( int $attempt ) use ( &$attempts ): void {
				++$attempts;
				$this->patch_raw_language( 'fr', 'Writer ' . $attempt );
			}
		);
		$events   = $this->record_option_hooks( fn() => $this->assert_throws( RuntimeException::class, static fn() => $writer->commands->update( 'en', array( 'name' => 'Never committed' ) ) ) );
		self::assertSame( array( 5, array(), 'changing', 'En', 'Writer 4' ), array( $attempts, $events, $this->registry->mutations->mutation( 'de' )['state'], $this->registry->catalog->get( 'en' )->name, $this->registry->catalog->get( 'fr' )->name ) );
	}

	/** @return array<string, array{string}> */
	public function silent_or_failing_mutation_modes(): array {
		return array(
			'noop'                => array( 'noop' ),
			'sql failure'         => array( 'sql_failure' ),
			'exhausted conflicts' => array( 'exhausted_conflicts' ),
		);
	}

	public function test_post_commit_option_hooks_emit_once_for_adds_and_retrying_updates(): void {
		$opt        = Test_Language_Runtime::OPTION;
		$add_events = $this->record_option_hooks( fn() => $this->registry->commands->add( $this->data( 'de', 0, true ) ) );
		$settings   = get_option( $opt );
		self::assertSame( array( array( 'add_option_' . $opt, $opt, $settings ), array( 'added_option', $opt, $settings ) ), $add_events );
		$this->registry->commands->add( $this->data( 'en', 1, true ) );
		$interleaved = false;
		$visible     = null;
		$writer      = $this->interleaving_writer( $interleaved, fn() => $this->patch_raw_language( 'en', 'Concurrent English' ) );
		$events      = $this->with_filter(
			'update_option_' . $opt,
			static function ( array $previous, array $next ) use ( &$visible, $opt ): void {
				unset( $previous );
				$visible = get_option( $opt );
				self::assertSame( $next, $visible );
			},
			fn(): array => $this->record_option_hooks( static fn() => $writer->commands->update( 'de', array( 'name' => 'Updated German' ) ) ),
			9,
			2
		);
		self::assertSame( array( true, 2, $events[0][2] ), array( $interleaved, count( $events ), $visible ) );
		self::assertSame( array( 'update_option_' . $opt, 'De', 'Concurrent English', 'Updated German', 'Concurrent English', $opt ), array( $events[0][0], $events[0][1]['languages']['de']['name'], $events[0][1]['languages']['en']['name'], $events[0][2]['languages']['de']['name'], $events[0][2]['languages']['en']['name'], $events[0][3] ) );
		self::assertSame( array( 'updated_option', $opt, $events[0][1], $events[0][2] ), $events[1] );
	}

	public function test_catalog_memoizes_snapshots_and_invalidates_on_option_updates_mutations_and_flush(): void {
		$this->add_languages( array( array( 'de', 0, true ), array( 'en', 1, true ), array( 'fr', 2, false ) ), 'de' );
		$catalog = $this->registry->catalog;
		$all_one = $catalog->all();
		self::assertSame( array( $all_one, $catalog->all( true ), $catalog->default(), $catalog->retired_codes() ), array( $catalog->all(), $catalog->all( true ), $catalog->default(), $catalog->retired_codes() ) );
		$settings                            = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['de']['name'] = 'Database bypass';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		self::assertSame( 'Database bypass', $catalog->get( 'de' )->name );
		$this->registry->commands->update( 'de', array( 'name' => 'Deutsch' ) );
		$updated_default = $catalog->default();
		self::assertNotNull( $updated_default );
		self::assertSame( 'Deutsch', $updated_default->name );
		self::assertNotSame( $all_one['de'], $updated_default );
		$this->patch_raw_language( 'en', 'English Direct' );
		wp_cache_flush();
		self::assertSame( 'English Direct', $catalog->get( 'en' )?->name );
	}

	/** @param array<int, array{string, int, bool}> $specs */
	private function add_languages( array $specs, ?string $default_code = null ): void {
		foreach ( $specs as [ $code, $position, $active ] ) {
			$this->registry->commands->add( $this->data( $code, $position, $active ) );
		}
		if ( null !== $default_code ) {
			$this->registry->commands->set_default( $default_code );
		}
	}

	private function interleaving_writer( bool &$interleaved, callable $once ): Test_Language_Runtime {
		global $wpdb;
		return Test_Service_Factory::languages(
			$wpdb,
			static function () use ( &$interleaved, $once ): void {
				if ( ! $interleaved ) {
					$interleaved = true;
					$once();
				}
			}
		);
	}

	/** @param class-string<Throwable> $exception_class */
	private function assert_throws( string $exception_class, callable $operation, ?string $expected_message = null ): void {
		try {
			$operation();
			self::fail( "Expected {$exception_class} was not thrown." );
		} catch ( Throwable $error ) {
			self::assertInstanceOf( $exception_class, $error );
			if ( null !== $expected_message ) {
				self::assertSame( $expected_message, $error->getMessage() );
			} else {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}

	/** @return array<string, mixed> */
	private function data( string $code, int $position, bool $active ): array {
		return self::language( $code, locale: $code . '_CH', name: ucfirst( $code ), native_name: ucfirst( $code ), position: $position, active: $active, flag: $code );
	}

	private function with_broken_settings_update( callable $callback ): void {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$this->with_filter( 'query', static fn( string $q ): string => str_starts_with( ltrim( $q ), 'UPDATE ' ) && str_contains( $q, Test_Language_Runtime::OPTION ) ? str_replace( '`' . $wpdb->options . '`', '`' . $wpdb->prefix . 'pwmlang_missing_options`', $q ) : $q, $callback );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** @return array<int, array<int, mixed>> */
	private function record_option_hooks( callable $callback ): array {
		$opt       = Test_Language_Runtime::OPTION;
		$events    = array();
		$listeners = array();
		foreach ( array( array( 'pre_update_option_' . $opt, 3 ), array( 'pre_update_option', 3 ), array( 'update_option', 3 ), array( 'add_option', 2 ), array( 'add_option_' . $opt, 2 ), array( 'added_option', 2 ), array( 'update_option_' . $opt, 3 ), array( 'updated_option', 3 ) ) as [ $hook, $count ] ) {
			$listeners[ $hook ] = static function ( mixed ...$arguments ) use ( &$events, $hook ): mixed {
				$events[] = array_merge( array( $hook ), $arguments );
				return $arguments[0] ?? null;
			};
			add_filter( $hook, $listeners[ $hook ], 10, $count );
		}
		try {
			$callback();
		} finally {
			foreach ( $listeners as $hook => $listener ) {
				remove_filter( $hook, $listener, 10 );
			}
		}
		return $events;
	}

	/** @param array<string, mixed>|string $entry_or_name */
	private function patch_raw_language( string $code, array|string $entry_or_name ): void {
		global $wpdb;
		$raw      = get_option( Test_Language_Runtime::OPTION );
		$settings = is_array( $raw ) ? $raw : array();
		if ( is_string( $entry_or_name ) ) {
			$settings['languages'][ $code ]['name'] = $entry_or_name;
		} else {
			$settings['languages'][ $code ] = $entry_or_name;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with a core table identifier.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s', $wpdb->options, maybe_serialize( $settings ), 'off', Test_Language_Runtime::OPTION ) );
		array_map( static fn( string $key ) => wp_cache_delete( $key, 'options' ), array( Test_Language_Runtime::OPTION, 'alloptions', 'notoptions' ) );
	}
}
