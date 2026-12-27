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
use PressWOW\MultiLanguage\Options\Settings_Repository;

/**
 * Verifies native WordPress settings persistence and default invariants.
 */
final class Language_Services_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $registry;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush_group( Test_Language_Runtime::CACHE_GROUP );
		$this->registry = Test_Service_Factory::languages();
	}

	public function test_activation_keeps_the_registry_empty_and_enabled_types_require_an_active_default(): void {
		pwmlang_activate();
		self::assertSame( array(), $this->registry->all() );
		self::assertNull( $this->registry->default() );

		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'          => array(),
				'default_language'   => '',
				'post_type_modes' => array( 'post' => 'linked' ),
			),
			false
		);

		$this->expectException( DomainException::class );
		( new \PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator() )->validate(
			get_option( Test_Language_Runtime::OPTION, array() )
		);
	}

	public function test_registry_orders_active_languages_and_retains_inactive_languages(): void {
		$this->registry->add( $this->data( 'de', 20, true ) );
		$this->registry->add( $this->data( 'en', 10, true ) );
		$this->registry->add( $this->data( 'fr', 5, false ) );
		$this->registry->set_default( 'de' );

		self::assertSame( array( 'en', 'de' ), array_keys( $this->registry->all( true ) ) );
		self::assertSame( array( 'fr', 'en', 'de' ), array_keys( $this->registry->all() ) );
		self::assertSame( 'de', $this->registry->default()->code );
		self::assertSame( $this->registry->get( 'de' ), $this->registry->get( 'de' ) );

		$this->registry->reorder( array( 'de', 'fr', 'en' ) );
		self::assertSame( array( 'de', 'fr', 'en' ), array_keys( $this->registry->all() ) );
		self::assertFalse( $this->registry->get( 'fr' )->active );
	}

	public function test_narrow_services_commit_ordinary_and_staged_commands_through_shared_snapshots(): void {
		global $wpdb;

		$validator          = $this->new_validator();
		$settings           = Explicit_Dependency_Test_Factory::settings( $wpdb );
		$settings_validator = new Multilingual_Settings_Validator();
		$mutations          = new Language_Mutation_Commands( $validator, $settings, $settings_validator );
		$commands           = new Language_Commands( $validator, $settings, $settings_validator );
		$catalog            = new Language_Catalog( $validator, $settings );
		$availability       = new Language_Availability( $settings );

		$commands->add( $this->data( 'de', 10, true ) );
		$commands->add( $this->data( 'en', 20, true ) );
		$commands->set_default( 'en' );
		$commands->reorder( array( 'en', 'de' ) );
		$commands->update( 'de', array( 'name' => 'Deutsch' ) );
		self::assertSame( 'ch', $availability->canonical_code( 'ch' ) );
		$mutations->plan_code_change( 'de', 'ch', 'language-code-de-ch' );

		self::assertSame( array( 'en', 'de' ), array_keys( $catalog->all() ) );
		self::assertSame( 'Deutsch', $catalog->get( 'de' )?->name );
		self::assertSame( 'changing', $mutations->mutation( 'de' )['state'] ?? null );
		self::assertSame( 'de', $availability->canonical_code( 'ch' ) );
		self::assertTrue( $availability->accepts_content_writes( 'de' ) );
	}

	public function test_availability_refreshes_after_repository_option_callbacks_are_removed(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		self::assertTrue( $this->registry->availability->is_publicly_readable( 'de' ) );

		$callback = array( $this->registry->settings, 'handle_option_change' );
		remove_action( 'added_option', $callback );
		remove_action( 'updated_option', $callback );
		remove_action( 'deleted_option', $callback );

		$settings                              = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['languages']['de']['active'] = false;
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		self::assertFalse( $this->registry->availability->is_publicly_readable( 'de' ) );
	}

	public function test_direct_mutation_commands_cover_rollback_preparation_cancellation_and_finalization(): void {
		global $wpdb;

		$validator          = $this->new_validator();
		$settings           = Explicit_Dependency_Test_Factory::settings( $wpdb );
		$settings_validator = new Multilingual_Settings_Validator();
		$mutations          = new Language_Mutation_Commands( $validator, $settings, $settings_validator );
		$commands           = new Language_Commands( $validator, $settings, $settings_validator );
		$catalog            = new Language_Catalog( $validator, $settings );

		$commands->add( $this->data( 'de', 0, true ) );
		$commands->add( $this->data( 'en', 1, true ) );
		$commands->set_default( 'en' );

		$mutations->plan_delete( 'de', 'en', 'delete-de' );
		self::assertFalse( $mutations->rollback_planned( 'de', 'wrong-job' ) );
		self::assertTrue( $mutations->rollback_planned( 'de', 'delete-de' ) );
		self::assertTrue( $catalog->get( 'de' )?->active );

		$mutations->plan_delete( 'de', 'en', 'cancel-delete-de' );
		$mutations->cancel( 'de' );
		$mutations->finalize_cancellation( 'de' );
		self::assertTrue( $catalog->get( 'de' )?->active );

		$mutations->plan_code_change( 'de', 'ch', 'code-de-ch' );
		$mutations->prepare_code_finalization( 'de', 'ch' );
		self::assertSame( 'finalizing', $mutations->mutation( 'de' )['state'] ?? null );
		$mutations->finalize_code_change( 'de', 'ch' );
		self::assertNull( $catalog->get( 'de' ) );
		self::assertSame( 'ch', $catalog->get( 'ch' )?->code );
		self::assertSame( array( 'de' ), $catalog->retired_codes() );

		$mutations->plan_delete( 'ch', 'en', 'delete-ch' );
		$mutations->finalize_deletion( 'ch', 'en' );
		self::assertNull( $catalog->get( 'ch' ) );
	}

	public function test_direct_command_companion_failure_rolls_back_its_write_and_settings_candidate(): void {
		global $wpdb;

		$marker = 'pwmlang_command_companion_marker';
		update_option( $marker, 'before', false );
		$validator          = $this->new_validator();
		$settings           = Explicit_Dependency_Test_Factory::settings( $wpdb );
		$settings_validator = new Multilingual_Settings_Validator();
		$commands           = new Language_Commands( $validator, $settings, $settings_validator );
		$catalog            = new Language_Catalog( $validator, $settings );

		try {
			$commands->add(
				$this->data( 'de', 0, true ),
				static function () use ( $wpdb, $marker ): void {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s",
							'before failure',
							$marker
						)
					);
					throw new RuntimeException( 'Companion failed.' );
				}
			);
			self::fail( 'The failed companion committed its settings candidate.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Companion failed.', $error->getMessage() );
		}

		self::assertNull( $catalog->get( 'de' ) );
		self::assertSame(
			'before',
			$wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $marker ) )
		);
		delete_option( $marker );
	}

	public function test_direct_commands_retry_a_cas_conflict_against_the_latest_snapshot(): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$interleaved        = false;
		$settings           = Explicit_Dependency_Test_Factory::settings(
			$wpdb,
			function () use ( &$interleaved ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				$this->write_settings_directly(
					static function ( array $settings ): array {
						$settings['languages']['en'] = array(
							'locale'      => 'en_US',
							'name'        => 'English',
							'native_name' => 'English',
							'direction'   => 'ltr',
							'position'    => 1,
							'active'      => true,
							'flag'        => 'en',
						);

						return $settings;
					}
				);
			}
		);
		$validator          = $this->new_validator();
		$settings_validator = new Multilingual_Settings_Validator();
		$commands           = new Language_Commands( $validator, $settings, $settings_validator );
		$catalog            = new Language_Catalog( $validator, $settings );

		$commands->update( 'de', array( 'name' => 'Updated German' ) );

		self::assertTrue( $interleaved );
		self::assertSame( 'Updated German', $catalog->get( 'de' )?->name );
		self::assertSame( 'English', $catalog->get( 'en' )?->name );
	}

	public function test_default_must_be_replaced_before_it_can_be_disabled_or_deleted(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->set_default( 'de' );

		foreach ( array( 'disable', 'delete' ) as $operation ) {
			try {
				if ( 'disable' === $operation ) {
					$this->registry->activate( 'de', false );
				} else {
					$this->registry->plan_delete( 'de', 'en' );
				}
				self::fail( 'The default language mutation was accepted.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}

		$this->registry->set_default( 'en' );
		$this->registry->activate( 'de', false );
		$this->registry->plan_delete( 'de', 'en' );

		self::assertSame( 'deleting', $this->registry->mutation( 'de' )['state'] );
		self::assertFalse( $this->registry->get( 'de' )->active );
		self::assertSame( 'en', $this->registry->default()->code );
	}

	public function test_staged_code_mutation_freezes_writes_until_cancelled(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->plan_code_change( 'de', 'ch' );

		self::assertSame(
			array(
				'state'       => 'changing',
				'target_code' => 'ch',
				'alias'       => 'ch',
			),
			$this->registry->mutation( 'de' )
		);
		self::assertTrue( $this->registry->is_frozen( 'de' ) );

		try {
			$this->registry->update( 'de', array( 'name' => 'Changed while frozen' ) );
			self::fail( 'A frozen language was updated.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		$this->registry->cancel_mutation( 'de' );
		self::assertSame(
			array(
				'state'       => 'cancelling',
				'target_code' => 'ch',
				'alias'       => 'ch',
				'operation'   => 'changing',
			),
			$this->registry->mutation( 'de' )
		);
		self::assertTrue( $this->registry->is_frozen( 'de' ) );

		try {
			$this->registry->add( $this->data( 'ch', 1, true ) );
			self::fail( 'A cancelling code change released its target reservation.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		$this->registry->finalize_verified_cancellation( 'de' );
		$this->registry->update( 'de', array( 'name' => 'Swiss German' ) );
		self::assertSame( 'Swiss German', $this->registry->get( 'de' )->name );
	}

	public function test_deletion_cancellation_stays_frozen_and_restores_activity_only_after_verified_finalization(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->set_default( 'en' );
		$this->registry->plan_delete( 'de', 'en' );
		$this->registry->cancel_mutation( 'de' );

		self::assertSame(
			array(
				'state'            => 'cancelling',
				'replacement_code' => 'en',
				'prior_active'     => true,
				'operation'        => 'deleting',
			),
			$this->registry->mutation( 'de' )
		);
		self::assertFalse( $this->registry->get( 'de' )->active );
		self::assertTrue( $this->registry->is_frozen( 'de' ) );

		try {
			$this->registry->activate( 'de', true );
			self::fail( 'A cancelling deletion accepted ordinary writes.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		$this->registry->finalize_verified_cancellation( 'de' );
		self::assertNull( $this->registry->mutation( 'de' ) );
		self::assertTrue( $this->registry->get( 'de' )->active );
	}

	public function test_update_cannot_bypass_activation_or_default_invariants(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->set_default( 'de' );

		$this->expectException( DomainException::class );
		$this->registry->update( 'de', array( 'active' => false ) );
	}

	public function test_frozen_languages_cannot_become_defaults_or_deletion_replacements(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->add( $this->data( 'fr', 2, true ) );
		$this->registry->set_default( 'fr' );
		$this->registry->plan_code_change( 'en', 'it' );

		foreach ( array( 'changing', 'cancelling' ) as $state ) {
			if ( 'cancelling' === $state ) {
				$this->registry->cancel_mutation( 'en' );
			}

			try {
				$this->registry->set_default( 'en' );
				self::fail( 'A frozen language became the default.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}

			try {
				$this->registry->plan_delete( 'de', 'en' );
				self::fail( 'A frozen language became a deletion replacement.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_every_mutation_invalidates_the_registry_object_cache(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		self::assertSame( 'De', $this->registry->get( 'de' )->name );

		$settings                            = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['de']['name'] = 'Database bypass';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		self::assertSame( 'Database bypass', $this->registry->get( 'de' )->name );

		$this->registry->update( 'de', array( 'name' => 'Updated safely' ) );
		self::assertSame( 'Updated safely', $this->registry->get( 'de' )->name );
	}

	public function test_absent_option_creation_retries_and_preserves_both_interleaved_writers(): void {
		global $wpdb;

		delete_option( Test_Language_Runtime::OPTION );
		$concurrent  = $this->new_registry();
		$interleaved = false;
		$writer      = Test_Service_Factory::languages(
			$wpdb,
			static function () use ( &$interleaved, $concurrent ): void {
				if ( $interleaved ) {
					return;
				}

				$interleaved = true;
				$concurrent->add(
					array(
						'code'        => 'en',
						'locale'      => 'en_US',
						'name'        => 'English',
						'native_name' => 'English',
						'direction'   => 'ltr',
						'position'    => 1,
						'active'      => true,
						'flag'        => 'en',
					)
				);
			}
		);

		$writer->add( $this->data( 'de', 0, true ) );

		self::assertTrue( $interleaved );
		self::assertSame( array( 'de', 'en' ), array_keys( $writer->all() ) );
		self::assertSame(
			'off',
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
					Test_Language_Runtime::OPTION
				)
			)
		);
	}

	/**
	 * @dataProvider concurrent_staged_states
	 */
	public function test_interleaved_staged_state_cannot_be_overwritten_by_ordinary_mutations( string $state ): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->add( $this->data( 'fr', 2, true ) );
		$this->registry->set_default( 'fr' );

		$concurrent  = $this->new_registry();
		$interleaved = false;
		$writer      = Test_Service_Factory::languages(
			$wpdb,
			static function () use ( &$interleaved, $concurrent, $state ): void {
				if ( $interleaved ) {
					return;
				}

				$interleaved = true;
				if ( 'deleting' === $state ) {
					$concurrent->plan_delete( 'de', 'en' );
					return;
				}

				$concurrent->plan_code_change( 'de', 'it' );
				if ( 'cancelling' === $state ) {
					$concurrent->cancel_mutation( 'de' );
				}
			}
		);

		try {
			if ( 'changing' === $state ) {
				$writer->set_default( 'de' );
			} elseif ( 'deleting' === $state ) {
				$writer->reorder( array( 'fr', 'en', 'de' ) );
			} else {
				$writer->update( 'de', array( 'name' => 'Stale writer' ) );
			}
			self::fail( 'A stale ordinary mutation overwrote a concurrent staged state.' );
		} catch ( DomainException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		self::assertTrue( $interleaved );
		self::assertSame( $state, $concurrent->mutation( 'de' )['state'] );
		self::assertSame( 'De', $concurrent->get( 'de' )->name );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function concurrent_staged_states(): array {
		return array(
			'changing'   => array( 'changing' ),
			'deleting'   => array( 'deleting' ),
			'cancelling' => array( 'cancelling' ),
		);
	}

	public function test_deletion_replacement_is_reserved_until_cancellation_finalizes(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->add( $this->data( 'fr', 2, true ) );
		$this->registry->set_default( 'fr' );
		$this->registry->plan_delete( 'de', 'en' );

		foreach ( array( 'deleting', 'cancelling' ) as $state ) {
			if ( 'cancelling' === $state ) {
				$this->registry->cancel_mutation( 'de' );
			}

			foreach (
				array(
					static fn( Test_Language_Runtime $registry ) => $registry->activate( 'en', false ),
					static fn( Test_Language_Runtime $registry ) => $registry->plan_delete( 'en', 'fr' ),
					static fn( Test_Language_Runtime $registry ) => $registry->plan_code_change( 'en', 'it' ),
				) as $operation
			) {
				try {
					$operation( $this->registry );
					self::fail( 'A reserved deletion replacement accepted a destructive mutation.' );
				} catch ( DomainException $error ) {
					self::assertNotSame( '', $error->getMessage() );
				}
			}
		}

		$this->registry->finalize_verified_cancellation( 'de' );
		$this->registry->plan_code_change( 'en', 'it' );
		self::assertSame( 'changing', $this->registry->mutation( 'en' )['state'] );
	}

	public function test_unchanged_mutation_is_not_misclassified_as_a_sql_failure(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->set_default( 'de' );
		$updates   = array();
		$collector = static function ( string $query ) use ( &$updates ): string {
			if ( str_starts_with( ltrim( $query ), 'UPDATE ' ) && str_contains( $query, Test_Language_Runtime::OPTION ) ) {
				$updates[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collector );
		try {
			$this->registry->set_default( 'de' );
		} finally {
			remove_filter( 'query', $collector );
		}

		self::assertSame( array(), $updates );
		self::assertSame( 'de', $this->registry->default()->code );
	}

	public function test_sql_failure_throws_without_presenting_as_an_unchanged_value(): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$previous_suppression = $wpdb->suppress_errors( true );
		$break_update         = static function ( string $query ) use ( $wpdb ): string {
			if ( str_starts_with( ltrim( $query ), 'UPDATE ' ) && str_contains( $query, Test_Language_Runtime::OPTION ) ) {
				return str_replace(
					'`' . $wpdb->options . '`',
					'`' . $wpdb->prefix . 'pwmlang_missing_options`',
					$query
				);
			}

			return $query;
		};
		add_filter( 'query', $break_update );

		try {
			$this->registry->update( 'de', array( 'name' => 'Must not persist' ) );
			self::fail( 'A failed conditional update was reported as successful.' );
		} catch ( RuntimeException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		} finally {
			remove_filter( 'query', $break_update );
			$wpdb->suppress_errors( $previous_suppression );
		}

		self::assertSame( 'De', $this->registry->get( 'de' )->name );
	}

	public function test_exhausted_conflicts_throw_without_erasing_staged_state(): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->add( $this->data( 'fr', 2, true ) );
		$this->registry->plan_code_change( 'de', 'it' );
		$concurrent = $this->new_registry();
		$attempts   = 0;
		$writer     = Test_Service_Factory::languages(
			$wpdb,
			static function ( int $attempt ) use ( &$attempts, $concurrent ): void {
				++$attempts;
				$concurrent->update( 'fr', array( 'name' => 'Writer ' . $attempt ) );
			}
		);

		try {
			$writer->update( 'en', array( 'name' => 'Never committed' ) );
			self::fail( 'An exhausted stale writer reported success.' );
		} catch ( RuntimeException $error ) {
			self::assertNotSame( '', $error->getMessage() );
		}

		self::assertSame( 5, $attempts );
		self::assertSame( 'changing', $this->registry->mutation( 'de' )['state'] );
		self::assertSame( 'En', $this->registry->get( 'en' )->name );
		self::assertSame( 'Writer 4', $this->registry->get( 'fr' )->name );
	}

	public function test_successful_add_emits_only_exact_post_commit_add_hooks_once(): void {
		$events    = array();
		$listeners = $this->capture_option_hooks( $events );

		try {
			$this->registry->add( $this->data( 'de', 0, true ) );
		} finally {
			$this->remove_option_hook_listeners( $listeners );
		}

		$settings = get_option( Test_Language_Runtime::OPTION );
		self::assertSame(
			array(
				array( 'add_option_' . Test_Language_Runtime::OPTION, Test_Language_Runtime::OPTION, $settings ),
				array( 'added_option', Test_Language_Runtime::OPTION, $settings ),
			),
			$events
		);
	}

	public function test_retrying_update_emits_once_with_latest_previous_snapshot_after_cache_invalidation(): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$interleaved = false;
		$visible     = null;
		$writer      = Test_Service_Factory::languages(
			$wpdb,
			function () use ( &$interleaved ): void {
				if ( $interleaved ) {
					return;
				}

				$interleaved = true;
				$this->write_settings_directly(
					static function ( array $settings ): array {
						$settings['languages']['en']['name'] = 'Concurrent English';
						return $settings;
					}
				);
			}
		);
		$events      = array();
		$listeners   = $this->capture_option_hooks( $events );
		$visibility  = static function ( array $previous, array $next ) use ( &$visible ): void {
			unset( $previous );
			$visible = get_option( Test_Language_Runtime::OPTION );
			self::assertSame( $next, $visible );
		};
		add_action( 'update_option_' . Test_Language_Runtime::OPTION, $visibility, 9, 2 );

		try {
			$writer->update( 'de', array( 'name' => 'Updated German' ) );
		} finally {
			remove_action( 'update_option_' . Test_Language_Runtime::OPTION, $visibility, 9 );
			$this->remove_option_hook_listeners( $listeners );
		}

		self::assertTrue( $interleaved );
		self::assertCount( 2, $events );
		self::assertSame( 'update_option_' . Test_Language_Runtime::OPTION, $events[0][0] );
		self::assertSame( 'De', $events[0][1]['languages']['de']['name'] );
		self::assertSame( 'Concurrent English', $events[0][1]['languages']['en']['name'] );
		self::assertSame( 'Updated German', $events[0][2]['languages']['de']['name'] );
		self::assertSame( 'Concurrent English', $events[0][2]['languages']['en']['name'] );
		self::assertSame( Test_Language_Runtime::OPTION, $events[0][3] );
		self::assertSame(
			array( 'updated_option', Test_Language_Runtime::OPTION, $events[0][1], $events[0][2] ),
			$events[1]
		);
		self::assertSame( $events[0][2], $visible );
	}

	public function test_no_option_hooks_emit_for_noop_sql_failure_or_exhausted_conflicts(): void {
		global $wpdb;

		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->set_default( 'de' );
		$events    = array();
		$listeners = $this->capture_option_hooks( $events );

		try {
			$this->registry->set_default( 'de' );

			$previous_suppression = $wpdb->suppress_errors( true );
			$break_update         = static function ( string $query ) use ( $wpdb ): string {
				if ( str_starts_with( ltrim( $query ), 'UPDATE ' ) && str_contains( $query, Test_Language_Runtime::OPTION ) ) {
					return str_replace(
						'`' . $wpdb->options . '`',
						'`' . $wpdb->prefix . 'pwmlang_missing_options`',
						$query
					);
				}

				return $query;
			};
			add_filter( 'query', $break_update );
			try {
				$this->registry->update( 'de', array( 'name' => 'Failed update' ) );
				self::fail( 'The forced SQL failure reported success.' );
			} catch ( RuntimeException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			} finally {
				remove_filter( 'query', $break_update );
				$wpdb->suppress_errors( $previous_suppression );
			}

			$writer = Test_Service_Factory::languages(
			$wpdb,
				function ( int $attempt ): void {
					$this->write_settings_directly(
						static function ( array $settings ) use ( $attempt ): array {
							$settings['languages']['en']['name'] = 'Conflict ' . $attempt;
							return $settings;
						}
					);
				}
			);
			try {
				$writer->update( 'de', array( 'name' => 'Exhausted update' ) );
				self::fail( 'The exhausted CAS reported success.' );
			} catch ( RuntimeException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		} finally {
			$this->remove_option_hook_listeners( $listeners );
		}

		self::assertSame( array(), $events );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function data( string $code, int $position, bool $active ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_CH',
			'name'        => ucfirst( $code ),
			'native_name' => ucfirst( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		);
	}

	private function new_validator(): Language_Validator {
		return new Language_Validator( new Flag_Registry() );
	}

	private function new_registry(): Test_Language_Runtime {
		return Test_Service_Factory::languages();
	}

	/**
	 * Capture pre-write and post-commit option hooks without changing filtered values.
	 *
	 * @param array<int, array<int, mixed>> $events Captured events.
	 * @return array<string, Closure>
	 */
	private function capture_option_hooks( array &$events ): array {
		$accepted = array(
			'pre_update_option_' . Test_Language_Runtime::OPTION => 3,
			'pre_update_option'                              => 3,
			'update_option'                                  => 3,
			'add_option'                                     => 2,
			'add_option_' . Test_Language_Runtime::OPTION        => 2,
			'added_option'                                   => 2,
			'update_option_' . Test_Language_Runtime::OPTION     => 3,
			'updated_option'                                 => 3,
		);
		$listeners = array();

		foreach ( $accepted as $hook => $argument_count ) {
			$listeners[ $hook ] = static function ( mixed ...$arguments ) use ( &$events, $hook ): mixed {
				$events[] = array_merge( array( $hook ), $arguments );
				return $arguments[0] ?? null;
			};
			add_filter( $hook, $listeners[ $hook ], 10, $argument_count );
		}

		return $listeners;
	}

	/**
	 * Remove all hook listeners registered by capture_option_hooks().
	 *
	 * @param array<string, Closure> $listeners Registered listeners.
	 */
	private function remove_option_hook_listeners( array $listeners ): void {
		foreach ( $listeners as $hook => $listener ) {
			remove_filter( $hook, $listener, 10 );
		}
	}

	/**
	 * Simulate a competing database writer without emitting WordPress hooks.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $operation Change operation.
	 */
	private function write_settings_directly( callable $operation ): void {
		global $wpdb;

		$settings   = get_option( Test_Language_Runtime::OPTION );
		$settings   = is_array( $settings ) ? $settings : array();
		$serialized = maybe_serialize( $operation( $settings ) );
		$query      = $wpdb->prepare(
			'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s',
			$wpdb->options,
			$serialized,
			'off',
			Test_Language_Runtime::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above with a core table identifier.
		$wpdb->query( $query );
		wp_cache_delete( Test_Language_Runtime::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	public function test_catalog_memoizes_snapshots_by_settings_generation_and_refreshes_on_mutation_and_flush(): void {
		$this->registry->add( $this->data( 'de', 0, true ) );
		$this->registry->add( $this->data( 'en', 1, true ) );
		$this->registry->add( $this->data( 'fr', 2, false ) );
		$this->registry->set_default( 'de' );

		$catalog = $this->registry->catalog;
		$all_one = $catalog->all();
		$all_two = $catalog->all();
		self::assertSame( $all_one, $all_two );
		self::assertSame( $catalog->all( true ), $catalog->all( true ) );
		self::assertSame( $catalog->default(), $catalog->default() );
		self::assertSame( $catalog->retired_codes(), $catalog->retired_codes() );

		$this->registry->update( 'de', array( 'name' => 'Deutsch' ) );
		$updated_default = $catalog->default();
		self::assertNotNull( $updated_default );
		self::assertSame( 'Deutsch', $updated_default->name );
		self::assertNotSame( $all_one['de'], $updated_default );

		$this->write_settings_directly(
			static function ( array $settings ): array {
				$settings['languages']['en']['name'] = 'English Direct';
				return $settings;
			}
		);
		wp_cache_flush();
		self::assertSame( 'English Direct', $catalog->get( 'en' )?->name );
	}
}
