<?php
/**
 * Shared plugin settings persistence integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class Settings_Repository_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	public function set_up(): void {
		parent::set_up();
		wp_cache_flush();
	}

	/** @dataProvider provide_memoization_cases */
	public function test_reads_are_memoized_and_only_invalidated_on_cache_flush( ?array $payload, int $repeats ): void {
		global $wpdb;
		null !== $payload ? add_option( Settings_Repository::OPTION, $payload, '', false ) : delete_option( Settings_Repository::OPTION );
		wp_cache_flush();
		$expected   = $payload ?? array();
		$repository = new Settings_Repository( $wpdb );
		$first      = $this->count_queries( static fn(): array => $repository->read() );
		self::assertSame( $expected, $first['result'] );
		if ( null !== $payload ) {
			self::assertLessThanOrEqual( 2, $first['count'] );
		}
		$generation = $repository->read_generation();
		$repeat     = $this->count_queries(
			static function () use ( $repository, $expected, $repeats ): void {
				for ( $i = 0; $i < $repeats; ++$i ) {
					self::assertSame( $expected, $repository->read() );
				}
			}
		);
		self::assertSame( array( $generation, 0 ), array( $repository->read_generation(), $repeat['count'] ) );
		wp_cache_flush();
		self::assertSame( array( $expected, $generation + 1 ), array( $repository->read(), $repository->read_generation() ) );
	}

	public static function provide_memoization_cases(): array {
		return array(
			'committed_payload'  => array( array_combine( array( 'label', 'count', 'enabled', 'languages' ), array( 'Deutsch', 2, true, array( 'de', 'en' ) ) ), 1 ),
			'missing_notoptions' => array( null, 5 ),
		);
	}

	/** @dataProvider provide_invalidation_modes */
	public function test_external_option_updates_invalidate_memoized_reads( bool $remove_hooks ): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'default_language' => 'de' ), '', false );
		$repository = new Settings_Repository( $wpdb );
		self::assertSame( 'de', $repository->read()['default_language'] ?? null );
		if ( $remove_hooks ) {
			$callback = array( $repository, 'handle_option_change' );
			foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
				remove_action( $hook, $callback );
			}
		}
		update_option( Settings_Repository::OPTION, array( 'default_language' => 'en' ), false );
		self::assertSame( 'en', $repository->read()['default_language'] ?? null );
	}

	public static function provide_invalidation_modes(): array {
		return array(
			'with_option_hooks'    => array( false ),
			'without_option_hooks' => array( true ),
		);
	}

	public function test_companion_write_shares_unpublished_state_with_independent_repository(): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'default_language' => 'de' ), '', false );
		$reader = new Settings_Repository( $wpdb );
		$writer = new Settings_Repository( $wpdb );
		self::assertSame( array( 'default_language' => 'de' ), $reader->read() );
		$writer->mutate_with_companion(
			$this->merge_mutator( array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
			static function (): void {},
			static fn(): callable => static function (): void {}
		);
		self::assertSame( array_merge( array( 'default_language' => 'de' ), array( 'post_type_modes' => array( 'post' => 'linked' ) ) ), $reader->read() );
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
			$repository->mutate( $this->merge_mutator( array( 'default_language' => 'de' ) ) );
			get_option( Settings_Repository::OPTION );
			$repository->mutate( $this->merge_mutator( array( 'post_type_modes' => array( 'post' => 'linked' ) ) ) );
		} finally {
			remove_action( 'add_option_' . Settings_Repository::OPTION, $added, 10 );
			remove_action( 'update_option_' . Settings_Repository::OPTION, $updated, 10 );
		}
		self::assertSame( Test_Language_Runtime::OPTION, Settings_Repository::OPTION );
		self::assertSame( array( 'added', $events[0][2], 'updated', $events[1][3] ), array( $events[0][0], $events[0][3], $events[1][0], $events[1][4] ) );
		self::assertSame( array_merge( array( 'default_language' => 'de' ), array( 'post_type_modes' => array( 'post' => 'linked' ) ) ), Explicit_Dependency_Test_Factory::settings()->read() );
	}

	public function test_interleaved_writer_is_merged_by_reapplying_the_mutation_to_a_fresh_snapshot(): void {
		$seed = array( 'languages' => array( 'de' => array( 'active' => true ) ) );
		update_option( Settings_Repository::OPTION, $seed, false );
		$interleaved = false;
		$repository  = Explicit_Dependency_Test_Factory::settings(
			null,
			function () use ( &$interleaved ): void {
				if ( $interleaved ) {
					return;
				}
				$interleaved = true;
				Explicit_Dependency_Test_Factory::settings()->mutate( $this->merge_mutator( array( 'default_language' => 'de' ) ) );
			}
		);
		$repository->mutate( $this->merge_mutator( array( 'post_type_modes' => array( 'post' => 'linked' ) ) ) );
		self::assertTrue( $interleaved );
		self::assertSame( array_merge( $seed, array( 'default_language' => 'de' ), array( 'post_type_modes' => array( 'post' => 'linked' ) ) ), $repository->read() );
	}

	public function test_noop_read_modify_write_enforces_nonautoload_without_emitting_duplicate_hooks(): void {
		global $wpdb;
		add_option( Settings_Repository::OPTION, array( 'sentinel' => true ), '', true );
		$events = $this->record_actions(
			array( 'update_option_' . Settings_Repository::OPTION ),
			function (): void {
				$repository = Explicit_Dependency_Test_Factory::settings();
				for ( $attempt = 0; $attempt < 2; ++$attempt ) {
					$repository->mutate( $this->merge_mutator( array() ) );
				}
			}
		);
		self::assertCount( 1, $events );
		$autoload = $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, Settings_Repository::OPTION ) );
		self::assertContains( $autoload, array( 'no', 'off', 'auto-off' ) );
	}

	/** @dataProvider provide_transaction_outcomes */
	public function test_caller_owned_transaction_evicts_repopulated_cache( bool $commit ): void {
		$this->with_isolated_settings_connection(
			function ( wpdb $database ) use ( $commit ): void {
				$initial    = array( 'default_language' => 'en' );
				$next       = array_merge( $initial, array( 'post_type_modes' => array( 'post' => 'linked' ) ) );
				$observed   = array();
				$repository = Explicit_Dependency_Test_Factory::settings( $database );
				$repository->mutate( $this->merge_mutator( $initial ) );
				$reader = Explicit_Dependency_Test_Factory::settings( $database );
				self::assertSame( $initial, $reader->read() );
				self::assertNotFalse( $database->query( 'START TRANSACTION' ) );
				$on_update = static function () use ( &$observed ): void {
					$observed['hook'] = get_option( Settings_Repository::OPTION );
				};
				add_action( 'updated_option', $on_update );
				try {
					$repository->mutate_with_companion(
						$this->merge_mutator( array( 'post_type_modes' => array( 'post' => 'linked' ) ) ),
						static function (): void {},
						static function () use ( &$observed ): callable {
							return static function () use ( &$observed ): void {
								$observed['companion'] = get_option( Settings_Repository::OPTION );
							};
						}
					);
					self::assertSame( 1, After_Commit_Publications::pending_publications( $database ) );
					$cached = $commit ? $initial : $next;
					wp_cache_set( Settings_Repository::OPTION, $cached, 'options' );
					wp_cache_set( 'registry', array( $commit ? 'stale' : 'uncommitted' => true ), 'pwmlang_languages' );
					self::assertSame( $cached, get_option( Settings_Repository::OPTION ) );
					if ( $commit ) {
						self::assertNotFalse( $database->query( 'COMMIT' ) );
						After_Commit_Publications::flush_deferred( $database );
						self::assertSame( array( $next, $next, $next ), array( $observed['companion'], $observed['hook'], get_option( Settings_Repository::OPTION ) ) );
					} else {
						self::assertSame( $next, $reader->read() );
						self::assertNotFalse( $database->query( 'ROLLBACK' ) );
						After_Commit_Publications::discard_deferred( $database );
						self::assertArrayNotHasKey( 'companion', $observed );
						self::assertSame( array( $initial, $initial ), array( get_option( Settings_Repository::OPTION ), $reader->read() ) );
					}
					self::assertFalse( wp_cache_get( 'registry', 'pwmlang_languages' ) );
				} finally {
					remove_action( 'updated_option', $on_update );
				}
			}
		);
	}

	public static function provide_transaction_outcomes(): array {
		return array(
			'commit_evicts_stale_cache'         => array( true ),
			'rollback_evicts_uncommitted_cache' => array( false ),
		);
	}

	private function merge_mutator( array $patch ): callable {
		return static fn( array $settings ): array => array_combine( array( 'settings', 'result' ), array( array_merge( $settings, $patch ), null ) );
	}

	private function with_isolated_settings_connection( callable $callback ): void {
		global $wpdb;
		$main_database = $wpdb;
		$database      = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$database->set_prefix( $main_database->prefix );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database connection test.
		$GLOBALS['wpdb'] = $database;
		$this->cleanup_settings_connection( $database );
		try {
			$callback( $database );
		} finally {
			$this->cleanup_settings_connection( $database );
			$database->close();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores test database connection.
			$GLOBALS['wpdb'] = $main_database;
		}
	}

	private function cleanup_settings_connection( wpdb $database ): void {
		if ( ( new Transaction( $database ) )->is_active() ) {
			$database->query( 'ROLLBACK' );
		}
		After_Commit_Publications::discard_deferred( $database );
		$database->delete( $database->options, array( 'option_name' => Settings_Repository::OPTION ), array( '%s' ) );
		array_map( static fn( string $key ): bool => wp_cache_delete( $key, 'options' ), array( Settings_Repository::OPTION, 'alloptions', 'notoptions' ) );
		wp_cache_delete( 'registry', 'pwmlang_languages' );
	}
}
