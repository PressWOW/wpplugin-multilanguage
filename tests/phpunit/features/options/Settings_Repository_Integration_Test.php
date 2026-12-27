<?php
/**
 * Shared plugin settings persistence integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Options\Settings_Repository;

/**
 * Verifies the cohesive read, CAS, cache, and hook boundary.
 */
final class Settings_Repository_Integration_Test extends WP_UnitTestCase {

	public function test_committed_reads_are_memoized_and_typed(): void {
		global $wpdb;
		add_option(
			Settings_Repository::OPTION,
			array(
				'label'     => 'Deutsch',
				'count'     => '2',
				'enabled'   => true,
				'languages' => array( 'de', 'en' ),
				'malformed' => new stdClass(),
			),
			'',
			false
		);
		wp_cache_flush();
		$repository = new Settings_Repository( $wpdb );
		$before     = $wpdb->num_queries;

		self::assertSame( 'Deutsch', $repository->string( 'label' ) );
		self::assertSame( 2, $repository->int( 'count' ) );
		self::assertTrue( $repository->bool( 'enabled' ) );
		self::assertSame( array( 'de', 'en' ), $repository->array( 'languages' ) );
		self::assertSame( 'fallback', $repository->string( 'malformed', 'fallback' ) );
		$after = $wpdb->num_queries;
		self::assertLessThanOrEqual( 2, $after - $before );
		$repository->read();
		self::assertSame( $after, $wpdb->num_queries );
	}

	public function test_external_option_updates_invalidate_memoized_reads(): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'default_language' => 'de' ), '', false );
		$repository = new Settings_Repository( $wpdb );

		self::assertSame( 'de', $repository->string( 'default_language' ) );
		update_option( Settings_Repository::OPTION, array( 'default_language' => 'en' ), false );

		self::assertSame( 'en', $repository->string( 'default_language' ) );
	}

	public function test_companion_write_shares_unpublished_state_with_independent_repository(): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'default_language' => 'de' ), '', false );
		$reader = new Settings_Repository( $wpdb );
		$writer = new Settings_Repository( $wpdb );

		self::assertSame( array( 'default_language' => 'de' ), $reader->read() );
		$writer->mutate_with_companion(
			static fn( array $settings ): array => array(
				'settings' => array_merge( $settings, array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
				'result'   => null,
			),
			static function (): void {},
			static fn(): callable => static function (): void {}
		);

		self::assertSame(
			array(
				'default_language' => 'de',
				'post_type_modes'  => array( 'post' => 'linked' ),
			),
			$reader->read()
		);
	}

	public function test_removed_wordpress_hooks_clear_a_long_lived_repository_memo(): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'default_language' => 'de' ), '', false );
		$repository = new Settings_Repository( $wpdb );
		$callback   = array( $repository, 'handle_option_change' );

		self::assertSame( 'de', $repository->string( 'default_language' ) );
		remove_action( 'added_option', $callback );
		remove_action( 'updated_option', $callback );
		remove_action( 'deleted_option', $callback );
		update_option( Settings_Repository::OPTION, array( 'default_language' => 'en' ), false );

		self::assertSame( 'en', $repository->string( 'default_language' ) );
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings_Repository::OPTION );
		wp_cache_flush();
	}

	public function test_insert_and_update_publish_core_compatible_hooks_after_cache_invalidation(): void {
		$events  = array();
		$added   = static function ( string $option, array $settings ) use ( &$events ): void {
			$events[] = array( 'added', $option, $settings, get_option( $option ) );
		};
		$updated = static function ( array $previous, array $next, string $option ) use ( &$events ): void {
			$events[] = array( 'updated', $option, $previous, $next, get_option( $option ) );
		};
		add_action( 'add_option_' . Settings_Repository::OPTION, $added, 10, 2 );
		add_action( 'update_option_' . Settings_Repository::OPTION, $updated, 10, 3 );

		try {
			$repository = Explicit_Dependency_Test_Factory::settings();
			$repository->mutate(
				static fn( array $settings ): array => array(
					'settings' => array_merge( $settings, array( 'default_language' => 'de' ) ),
					'result'   => null,
				)
			);
			get_option( Settings_Repository::OPTION );
			$repository->mutate(
				static fn( array $settings ): array => array(
					'settings' => array_merge( $settings, array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
					'result'   => null,
				)
			);
		} finally {
			remove_action( 'add_option_' . Settings_Repository::OPTION, $added, 10 );
			remove_action( 'update_option_' . Settings_Repository::OPTION, $updated, 10 );
		}

		self::assertSame( Test_Language_Runtime::OPTION, Settings_Repository::OPTION );
		self::assertSame( 'added', $events[0][0] );
		self::assertSame( $events[0][2], $events[0][3] );
		self::assertSame( 'updated', $events[1][0] );
		self::assertSame( $events[1][3], $events[1][4] );
		self::assertSame(
			array(
				'default_language'   => 'de',
				'post_type_modes' => array( 'post' => 'linked' ),
			),
			( Explicit_Dependency_Test_Factory::settings() )->read()
		);
	}

	public function test_interleaved_writer_is_merged_by_reapplying_the_mutation_to_a_fresh_snapshot(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'languages' => array( 'de' => array( 'active' => true ) ),
			),
			false
		);
		$interleaved = false;
		$repository  = Explicit_Dependency_Test_Factory::settings(
			null,
			static function () use ( &$interleaved ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				$concurrent  = Explicit_Dependency_Test_Factory::settings();
				$concurrent->mutate(
					static fn( array $settings ): array => array(
						'settings' => array_merge( $settings, array( 'default_language' => 'de' ) ),
						'result'   => null,
					)
				);
			}
		);

		$repository->mutate(
			static fn( array $settings ): array => array(
				'settings' => array_merge( $settings, array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
				'result'   => null,
			)
		);

		self::assertTrue( $interleaved );
		self::assertSame(
			array(
				'languages'          => array( 'de' => array( 'active' => true ) ),
				'default_language'   => 'de',
				'post_type_modes' => array( 'post' => 'linked' ),
			),
			$repository->read()
		);
	}

	public function test_noop_read_modify_write_enforces_nonautoload_without_emitting_duplicate_hooks(): void {
		add_option( Settings_Repository::OPTION, array( 'sentinel' => true ), '', true );
		$updates = 0;
		$counter = static function () use ( &$updates ): void {
			++$updates;
		};
		add_action( 'update_option_' . Settings_Repository::OPTION, $counter );

		try {
			$repository = Explicit_Dependency_Test_Factory::settings();
			$repository->mutate(
				static fn( array $settings ): array => array(
					'settings' => $settings,
					'result'   => null,
				)
			);
			$repository->mutate(
				static fn( array $settings ): array => array(
					'settings' => $settings,
					'result'   => null,
				)
			);
		} finally {
			remove_action( 'update_option_' . Settings_Repository::OPTION, $counter );
		}

		global $wpdb;
		self::assertSame( 1, $updates );
		self::assertTrue(
			in_array(
				$wpdb->get_var(
					$wpdb->prepare(
						'SELECT autoload FROM %i WHERE option_name = %s',
						$wpdb->options,
						Settings_Repository::OPTION
					)
				),
				array( 'no', 'off', 'auto-off' ),
				true
			)
		);
	}

	public function test_caller_owned_commit_evicts_repopulated_stale_cache_before_companion_and_hooks(): void {
		global $wpdb;

		$main_database = $wpdb;
		$database      = $this->new_settings_connection( $main_database );
		$GLOBALS['wpdb'] = $database;
		$this->cleanup_settings_connection( $database );
		$initial  = array( 'default_language' => 'en' );
		$next     = array(
			'default_language' => 'en',
			'post_type_modes'  => array( 'post' => 'linked' ),
		);
		$observed = array();
		$repository = Explicit_Dependency_Test_Factory::settings( $database );
		$repository->mutate(
			static fn(): array => array(
				'settings' => $initial,
				'result'   => null,
			)
		);
		$database->query( 'START TRANSACTION' );

		$hook = static function () use ( &$observed ): void {
			$observed['hook'] = get_option( Settings_Repository::OPTION );
		};
		add_action( 'updated_option', $hook, 10, 1 );

		try {
			$repository->mutate_with_companion(
				static fn( array $settings ): array => array(
					'settings' => array_merge( $settings, array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
					'result'   => null,
				),
				static function (): void {},
				static function () use ( &$observed ): callable {
					return static function () use ( &$observed ): void {
						$observed['companion'] = get_option( Settings_Repository::OPTION );
					};
				}
			);

			self::assertSame( 1, \PressWOW\MultiLanguage\Database\After_Commit_Publications::pending_publications( $database ) );
			wp_cache_set( Settings_Repository::OPTION, $initial, 'options' );
			wp_cache_set( 'registry', array( 'stale' => true ), 'pwmlang_languages' );
			self::assertSame( $initial, get_option( Settings_Repository::OPTION ) );

			self::assertNotFalse( $database->query( 'COMMIT' ) );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $database );

			self::assertSame( $next, $observed['companion'] );
			self::assertSame( $next, $observed['hook'] );
			self::assertSame( $next, get_option( Settings_Repository::OPTION ) );
			self::assertFalse( wp_cache_get( 'registry', 'pwmlang_languages' ) );
		} finally {
			remove_action( 'updated_option', $hook, 10 );
			$this->cleanup_settings_connection( $database );
			$GLOBALS['wpdb'] = $main_database;
		}
	}

	public function test_caller_owned_rollback_evicts_repopulated_uncommitted_cache_on_discard(): void {
		global $wpdb;

		$main_database = $wpdb;
		$database      = $this->new_settings_connection( $main_database );
		$GLOBALS['wpdb'] = $database;
		$this->cleanup_settings_connection( $database );
		$initial   = array( 'default_language' => 'en' );
		$discarded = false;
		$repository = Explicit_Dependency_Test_Factory::settings( $database );
		$repository->mutate(
			static fn(): array => array(
				'settings' => $initial,
				'result'   => null,
			)
		);
		$reader = Explicit_Dependency_Test_Factory::settings( $database );
		self::assertSame( $initial, $reader->read() );
		self::assertNotFalse( $database->query( 'START TRANSACTION' ) );

		try {
			$repository->mutate_with_companion(
				static fn( array $settings ): array => array(
					'settings' => array_merge( $settings, array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
					'result'   => null,
				),
				static function (): void {},
				static function () use ( &$discarded ): callable {
					return static function () use ( &$discarded ): void {
						$discarded = true;
					};
				}
			);

			$uncommitted = array(
				'default_language' => 'en',
				'post_type_modes'  => array( 'post' => 'linked' ),
			);
			wp_cache_set( Settings_Repository::OPTION, $uncommitted, 'options' );
			wp_cache_set( 'registry', array( 'uncommitted' => true ), 'pwmlang_languages' );
			self::assertSame( $uncommitted, get_option( Settings_Repository::OPTION ) );
			self::assertSame( $uncommitted, $reader->read() );

			self::assertNotFalse( $database->query( 'ROLLBACK' ) );
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $database );

			self::assertFalse( $discarded );
			self::assertSame( $initial, get_option( Settings_Repository::OPTION ) );
			self::assertSame( $initial, $reader->read() );
			self::assertFalse( wp_cache_get( 'registry', 'pwmlang_languages' ) );
		} finally {
			$this->cleanup_settings_connection( $database );
			$GLOBALS['wpdb'] = $main_database;
		}
	}

	private function new_settings_connection( wpdb $wpdb ): wpdb {
		$database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$database->set_prefix( $wpdb->prefix );

		return $database;
	}

	private function cleanup_settings_connection( wpdb $database ): void {
		if ( ( new \PressWOW\MultiLanguage\Database\Transaction( $database ) )->is_active() ) {
			$database->query( 'ROLLBACK' );
		}
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $database );
		$database->delete(
			$database->options,
			array( 'option_name' => Settings_Repository::OPTION ),
			array( '%s' )
		);
		wp_cache_delete( Settings_Repository::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'registry', 'pwmlang_languages' );
	}

	public function test_missing_option_notoptions_is_memoized_and_only_invalidated_on_cache_flush(): void {
		global $wpdb;

		delete_option( Settings_Repository::OPTION );
		wp_cache_flush();

		$option_queries = 0;
		$counter        = static function ( string $query ) use ( &$option_queries, $wpdb ): string {
			if ( str_contains( $query, $wpdb->options ) && str_contains( $query, Settings_Repository::OPTION ) ) {
				++$option_queries;
			}

			return $query;
		};
		add_filter( 'query', $counter );

		try {
			$repository = new Settings_Repository( $wpdb );
			self::assertSame( array(), $repository->read() );
			$generation     = $repository->read_generation();
			$initial_queries = $option_queries;

			for ( $i = 0; $i < 5; ++$i ) {
				self::assertSame( array(), $repository->read() );
			}

			self::assertSame( $generation, $repository->read_generation() );
			self::assertSame( $initial_queries, $option_queries );

			wp_cache_flush();
			self::assertSame( array(), $repository->read() );
			self::assertSame( $generation + 1, $repository->read_generation() );
		} finally {
			remove_filter( 'query', $counter );
		}
	}
}
