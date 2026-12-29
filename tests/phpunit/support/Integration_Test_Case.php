<?php
/**
 * Shared integration test base class.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Integration\Public_API;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Plugin;

/**
 * Provides clean option/cache isolation, seeding helpers, transaction control, and REST utilities.
 */
abstract class Integration_Test_Case extends WP_UnitTestCase {

	/**
	 * Plugin options reset around every test (never deletes Schema::VERSION_OPTION).
	 *
	 * @var array<int, string>
	 */
	private const PLUGIN_OPTIONS = array(
		'pwmlang_settings',
		'pwmlang_option_values',
		'pwmlang_nav_menu_locations',
		'pwmlang_jobs',
		'pwmlang_jobs_lock',
		'pwmlang_sync_operations',
		'pwmlang_rewrite_fingerprint',
		'pwmlang_attachment_reference_index_version',
		'pwmlang_attachment_reference_index_generation',
		'pwmlang_attachment_revision',
	);

	/**
	 * Preset language metadata for concise test fixtures.
	 *
	 * @var array<string, array{locale: string, name: string, native_name: string, direction: string, flag: string}>
	 */
	private const LANGUAGE_PRESETS = array(
		'en' => array(
			'locale'      => 'en_US',
			'name'        => 'English',
			'native_name' => 'English',
			'direction'   => 'ltr',
			'flag'        => 'en',
		),
		'de' => array(
			'locale'      => 'de_DE',
			'name'        => 'German',
			'native_name' => 'Deutsch',
			'direction'   => 'ltr',
			'flag'        => 'de',
		),
		'fr' => array(
			'locale'      => 'fr_FR',
			'name'        => 'French',
			'native_name' => 'Français',
			'direction'   => 'ltr',
			'flag'        => 'fr',
		),
		'es' => array(
			'locale'      => 'es_ES',
			'name'        => 'Spanish',
			'native_name' => 'Español',
			'direction'   => 'ltr',
			'flag'        => 'es',
		),
		'ar' => array(
			'locale'      => 'ar',
			'name'        => 'Arabic',
			'native_name' => 'العربية',
			'direction'   => 'rtl',
			'flag'        => '',
		),
	);

	private static ?ReflectionProperty $api_context_property = null;

	public function set_up(): void {
		parent::set_up();
		$this->reset_plugin_state();
	}

	public function tear_down(): void {
		$this->reset_plugin_state();
		parent::tear_down();
	}

	/**
	 * Build a valid language definition array with sensible defaults for common codes.
	 *
	 * @return array{code: string, locale: string, name: string, native_name: string, direction: string, position: int, active: bool, flag: string}
	 */
	protected static function language(
		string $code,
		string $locale = '',
		string $name = '',
		string $native_name = '',
		string $direction = '',
		int $position = 1,
		bool $active = true,
		?string $flag = null
	): array {
		$code   = strtolower( $code );
		$preset = self::LANGUAGE_PRESETS[ $code ] ?? array(
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'flag'        => '',
		);

		return array(
			'code'        => $code,
			'locale'      => '' !== $locale ? $locale : $preset['locale'],
			'name'        => '' !== $name ? $name : $preset['name'],
			'native_name' => '' !== $native_name ? $native_name : $preset['native_name'],
			'direction'   => '' !== $direction ? $direction : $preset['direction'],
			'position'    => $position,
			'active'      => $active,
			'flag'        => null !== $flag ? $flag : $preset['flag'],
		);
	}

	/**
	 * Seed `pwmlang_settings` cleanly and invalidate option/language caches.
	 *
	 * Accepts a list of language arrays, a code-keyed map of language arrays, or a list of language codes.
	 *
	 * @param array<int|string, array<string, mixed>|string> $languages        Languages to register.
	 * @param string                                         $default          Default language code.
	 * @param array<string, string|Content_Mode>             $post_type_modes  Post type modes keyed by post type.
	 * @param array<string, string|Content_Mode>             $taxonomy_modes   Taxonomy modes keyed by taxonomy.
	 * @param array<string, mixed>                           $field_selections Copy/link field selections.
	 */
	protected function seed_languages(
		array $languages,
		// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Explicit named-arg contract for tests.
		string $default = 'en',
		array $post_type_modes = array(),
		array $taxonomy_modes = array(),
		array $field_selections = array()
	): void {
		$stored_languages = array();
		$position         = 1;
		foreach ( $languages as $key => $entry ) {
			if ( is_string( $entry ) ) {
				$record = self::language( $entry, position: $position );
			} else {
				$code   = (string) ( $entry['code'] ?? ( is_string( $key ) ? $key : '' ) );
				$record = array_merge( self::language( $code, position: $position ), $entry );
			}
			$stored_languages[ $record['code'] ] = $record;
			++$position;
		}

		$normalize_modes = static function ( array $modes ): array {
			$normalized = array();
			foreach ( $modes as $type => $mode ) {
				$normalized[ $type ] = $mode instanceof Content_Mode ? $mode->value : (string) $mode;
			}

			return $normalized;
		};

		$settings = array(
			'languages'              => $stored_languages,
			'default_language'       => $default,
			'language_mutations'     => array(),
			'retired_language_codes' => array(),
			'post_type_modes'        => $normalize_modes( $post_type_modes ),
			'taxonomy_modes'         => $normalize_modes( $taxonomy_modes ),
			'field_selections'       => $field_selections,
		);

		update_option( Settings_Repository::OPTION, $settings, false );
		wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );
	}

	/**
	 * Assign a post's language column directly and refresh its object cache.
	 */
	protected function set_post_language( int $post_id, ?string $language ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture helper writes core language column.
		$wpdb->update(
			$wpdb->posts,
			array( 'language' => $language ),
			array( 'ID' => $post_id ),
			null === $language ? null : array( '%s' ),
			array( '%d' )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Assign a term's language column directly and refresh its object cache.
	 */
	protected function set_term_language( int $term_id, string $taxonomy, ?string $language ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture helper writes core language column.
		$wpdb->update(
			$wpdb->terms,
			array( 'language' => $language ),
			array( 'term_id' => $term_id ),
			null === $language ? null : array( '%s' ),
			array( '%d' )
		);
		clean_term_cache( $term_id, $taxonomy );
	}

	/**
	 * Resolve a term's `term_taxonomy_id` directly from `term_taxonomy` without triggering term query filters.
	 */
	protected function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		global $wpdb;

		$query = $wpdb->prepare(
			'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
			$wpdb->term_taxonomy,
			$term_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Seed a linked post translation group and bump the post translation cache version.
	 *
	 * @param array<string, int> $lang_to_post_id Map of language code => post ID.
	 */
	protected function seed_post_group( array $lang_to_post_id, ?string $group_id = null ): string {
		global $wpdb;

		$group_id ??= wp_generate_uuid4();
		$table      = $wpdb->prefix . 'pwmlang_post_translations';
		$created_at = current_time( 'mysql', true );

		foreach ( $lang_to_post_id as $language => $post_id ) {
			$post_id  = (int) $post_id;
			$language = (string) $language;
			$this->set_post_language( $post_id, $language );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture seeds translation membership directly.
			$wpdb->replace(
				$table,
				array(
					'group_id'   => $group_id,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => $created_at,
				),
				array( '%s', '%d', '%s', '%s' )
			);
		}

		( new Cache_Versions() )->bump( 'posts' );

		return $group_id;
	}

	/**
	 * Seed a linked term translation group and bump the term translation cache version.
	 *
	 * @param array<string, int> $lang_to_term_id Map of language code => term ID.
	 */
	protected function seed_term_group( string $taxonomy, array $lang_to_term_id, ?string $group_id = null ): string {
		global $wpdb;

		$group_id ??= wp_generate_uuid4();
		$table      = $wpdb->prefix . 'pwmlang_term_translations';
		$created_at = current_time( 'mysql', true );

		foreach ( $lang_to_term_id as $language => $term_id ) {
			$term_id          = (int) $term_id;
			$language         = (string) $language;
			$term_taxonomy_id = $this->term_taxonomy_id( $term_id, $taxonomy );
			$this->set_term_language( $term_id, $taxonomy, $language );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture seeds translation membership directly.
			$wpdb->replace(
				$table,
				array(
					'group_id'         => $group_id,
					'term_taxonomy_id' => $term_taxonomy_id,
					'term_id'          => $term_id,
					'taxonomy'         => $taxonomy,
					'language'         => $language,
					'created_at'       => $created_at,
				),
				array( '%s', '%d', '%d', '%s', '%s', '%s' )
			);
		}

		( new Cache_Versions() )->bump( 'terms' );

		return $group_id;
	}

	/**
	 * Count and capture all SQL queries executed during a callback without requiring SAVEQUERIES.
	 *
	 * @template T
	 * @param callable(): T $callback Operation to measure.
	 * @return array{result: T, queries: array<int, string>, count: int}
	 */
	protected function count_queries( callable $callback ): array {
		$queries  = array();
		$listener = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};

		add_filter( 'query', $listener, 1 );
		try {
			$result = $callback();
		} finally {
			remove_filter( 'query', $listener, 1 );
		}

		return array(
			'result'  => $result,
			'queries' => $queries,
			'count'   => count( $queries ),
		);
	}

	/**
	 * Run a callback outside WP_UnitTestCase's wrapping transaction and always restore transaction state.
	 *
	 * @template T
	 * @param callable(): T      $callback Operation requiring real commits or cross-connection visibility.
	 * @param callable(): void|null $cleanup  Cleanup executed in autocommit mode before transaction restoration.
	 * @return T
	 */
	protected function without_test_transaction( callable $callback, ?callable $cleanup = null ): mixed {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test transaction boundary control.
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::discard_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );

		try {
			return $callback();
		} finally {
			try {
				$wpdb->query( 'ROLLBACK' );
				After_Commit_Publications::discard_deferred( $wpdb );
				$wpdb->query( 'SET autocommit = 1' );
				if ( null !== $cleanup ) {
					$cleanup();
				}
			} finally {
				$wpdb->query( 'COMMIT' );
				After_Commit_Publications::discard_deferred( $wpdb );
				$wpdb->query( 'SET autocommit = 0' );
				$wpdb->query( 'START TRANSACTION' );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Initialize the REST server and plugin routes once per process.
	 */
	protected function ensure_rest_server(): WP_REST_Server {
		global $wp_rest_server;

		if ( ! $wp_rest_server instanceof WP_REST_Server ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Matches WP_Test_REST_Controller_Testcase setup.
			$wp_rest_server = rest_get_server();
		}

		if ( array() === $wp_rest_server->get_routes( 'pwmlang/v1' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
			do_action( 'rest_api_init', $wp_rest_server );
		}

		return $wp_rest_server;
	}

	/**
	 * Dispatch a JSON REST request against the shared REST server.
	 *
	 * @param array<string, mixed> $params     Query params for GET/HEAD or JSON body for mutating methods.
	 * @param bool                 $with_nonce Attach a valid `X-WP-Nonce` header for the current user.
	 */
	protected function rest_json(
		string $method,
		string $route,
		array $params = array(),
		bool $with_nonce = true
	): WP_REST_Response {
		$server  = $this->ensure_rest_server();
		$method  = strtoupper( $method );
		$request = new WP_REST_Request( $method, $route );

		if ( $with_nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}

		if ( in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			if ( array() !== $params ) {
				$request->set_query_params( $params );
			}
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return $server->dispatch( $request );
	}

	/**
	 * Reset plugin options, deferred publications, runtime language context, and current user.
	 */
	private function reset_plugin_state(): void {
		global $wpdb, $wp_rest_server, $wp_rest_additional_fields;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP_UnitTestCase::_restore_hooks() removes lazy Service_Group::REST hooks between tests, so REST server routes and fields must be re-initialized per test.
		$wp_rest_server = null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clear core REST field registrations between tests with differing content modes.
		$wp_rest_additional_fields = array();

		if ( isset( $wpdb ) && $wpdb instanceof wpdb ) {
			After_Commit_Publications::discard_deferred( $wpdb );
		}

		foreach ( self::PLUGIN_OPTIONS as $option ) {
			delete_option( $option );
			wp_cache_delete( $option, 'options' );
		}

		wp_cache_delete( 'registry', Test_Language_Runtime::CACHE_GROUP );

		$plugin = Plugin::initialized();
		if ( null !== $plugin ) {
			self::$api_context_property ??= new ReflectionProperty( Public_API::class, 'context' );
			$context                      = self::$api_context_property->getValue( $plugin->public_api() );
			if ( $context instanceof Scoped_Context ) {
				$context->replace( new Language_Context( null, false, 'default' ) );
			}
		}

		wp_set_current_user( 0 );
	}
}
