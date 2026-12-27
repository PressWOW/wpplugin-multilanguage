<?php
/**
 * Behavioral bootstrap, structure, and audience-isolation tests.
 *
 * @package PressWOW\MultiLanguage\Tests\Unit
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Bootstrap\Service_Group;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Modes\Linked\Registration_Opt_In_Activator;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;

/**
 * Verifies bootstrap safety, uninstall retention, lazy audiences, and boundary helpers without source-grepping.
 */
final class Plugin_Structure_Test extends TestCase {

	private const REPO_ROOT = __DIR__ . '/../../..';

	public function test_missing_composer_dependencies_registers_admin_notice_loads_update_client_and_keeps_wrappers(): void {
		$plugin_dir = $this->create_isolated_plugin_copy( true );

		try {
			$result = $this->run_php_probe(
				<<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
$wp_version        = '7.2';
$actions           = array();
$filters           = array();
$lifecycle_hooks   = array();
function is_admin(): bool { return true; }
function wp_doing_cron(): bool { return false; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( string $file ): string { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function register_activation_hook( string $file, callable $callback ): void {
	global $lifecycle_hooks;
	$lifecycle_hooks['activate'] = $callback;
}
function register_deactivation_hook( string $file, callable $callback ): void {
	global $lifecycle_hooks;
	$lifecycle_hooks['deactivate'] = $callback;
}
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $actions;
	$actions[] = array( 'hook' => $hook, 'callback' => $callback );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $filters;
	$filters[] = $hook;
}
function do_action( string $hook ): void {
	global $actions;
	foreach ( $actions as $entry ) {
		if ( $hook === $entry['hook'] ) {
			( $entry['callback'] )();
		}
	}
}
function current_user_can( string $cap ): bool { return 'activate_plugins' === $cap; }
function esc_html( string $text ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return $text; }
function __( string $text, string $domain = 'default' ): string { return $text; }
require_once PLUGIN_ENTRY;
do_action( 'plugins_loaded' );
do_action( 'init' );
$notice_html = '';
foreach ( $actions as $entry ) {
	if ( 'admin_notices' === $entry['hook'] ) {
		ob_start();
		( $entry['callback'] )();
		$notice_html .= (string) ob_get_clean();
	}
}
$wrappers_ok = function_exists( 'pwmlang_check_requirements' )
	&& function_exists( 'pwmlang_load_autoloader' )
	&& function_exists( 'pwmlang_init' )
	&& function_exists( 'pwmlang_init_update_checker' )
	&& function_exists( 'pwmlang_activate' )
	&& function_exists( 'pwmlang_deactivate' );
foreach ( array( '', false, null, true ) as $network_wide ) {
	( $lifecycle_hooks['activate'] )( $network_wide );
	( $lifecycle_hooks['deactivate'] )( $network_wide );
}
echo wp_json_safe_encode(
	array(
		'autoload'    => pwmlang_load_autoloader(),
		'notice_html' => $notice_html,
		'filters'     => $filters,
		'wrappers_ok' => $wrappers_ok,
	)
);
PHP,
				$plugin_dir . '/presswow-multilanguage.php'
			);

			self::assertFalse( $result['autoload'] );
			self::assertStringContainsString(
				'PressWOW Multi-Language cannot start because its Composer dependencies are missing.',
				$result['notice_html']
			);
			self::assertContains( 'update_plugins_console.presswow.com', $result['filters'] );
			self::assertContains( 'plugins_api', $result['filters'] );
			self::assertContains( 'upgrader_pre_download', $result['filters'] );
			self::assertTrue( $result['wrappers_ok'] );
		} finally {
			$this->remove_directory( $plugin_dir );
		}
	}

	public function test_below_minimum_wordpress_fails_requirements_renders_notice_and_keeps_update_client(): void {
		$plugin_dir = $this->create_isolated_plugin_copy( true );

		try {
			$result = $this->run_php_probe(
				<<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
$wp_version = '7.1';
$actions    = array();
$filters    = array();
function is_admin(): bool { return true; }
function wp_doing_cron(): bool { return false; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( string $file ): string { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $actions;
	$actions[] = array( 'hook' => $hook, 'callback' => $callback );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $filters;
	$filters[] = $hook;
}
function do_action( string $hook ): void {
	global $actions;
	foreach ( $actions as $entry ) {
		if ( $hook === $entry['hook'] ) {
			( $entry['callback'] )();
		}
	}
}
function current_user_can( string $cap ): bool { return 'activate_plugins' === $cap; }
function esc_html( string $text ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return $text; }
function __( string $text, string $domain = 'default' ): string { return $text; }
require_once PLUGIN_ENTRY;
do_action( 'plugins_loaded' );
do_action( 'init' );
$requirements_default = pwmlang_check_requirements();
$notice_html          = '';
foreach ( $actions as $entry ) {
	if ( 'admin_notices' === $entry['hook'] ) {
		ob_start();
		( $entry['callback'] )();
		$notice_html .= (string) ob_get_clean();
	}
}
echo wp_json_safe_encode(
	array(
		'requirements_default' => $requirements_default,
		'requirements_ok'      => pwmlang_check_requirements( '8.5', '7.2' ),
		'requirements_php_low' => pwmlang_check_requirements( '8.4', '7.2' ),
		'requirements_wp_low'  => pwmlang_check_requirements( '8.5', '7.1' ),
		'notice_html'          => $notice_html,
		'filters'              => $filters,
	)
);
PHP,
				$plugin_dir . '/presswow-multilanguage.php'
			);

			self::assertFalse( $result['requirements_default'] );
			self::assertTrue( $result['requirements_ok'] );
			self::assertFalse( $result['requirements_php_low'] );
			self::assertFalse( $result['requirements_wp_low'] );
			self::assertStringContainsString(
				'PressWOW Multi-Language requires WordPress 7.2 or higher.',
				$result['notice_html']
			);
			self::assertContains( 'update_plugins_console.presswow.com', $result['filters'] );
			self::assertContains( 'plugins_api', $result['filters'] );
			self::assertContains( 'upgrader_pre_download', $result['filters'] );
		} finally {
			$this->remove_directory( $plugin_dir );
		}
	}

	public function test_frontend_request_skips_console_update_client(): void {
		$plugin_dir = $this->create_isolated_plugin_copy( true );

		try {
			$result = $this->run_php_probe(
				<<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
$wp_version = '7.2';
$filters    = array();
function is_admin(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( string $file ): string { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $actions;
	$actions[] = array( 'hook' => $hook, 'callback' => $callback );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $filters;
	$filters[] = $hook;
}
function current_user_can( string $cap ): bool { return false; }
function esc_html( string $text ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return $text; }
function __( string $text, string $domain = 'default' ): string { return $text; }
$actions = array();
require_once PLUGIN_ENTRY;
pwmlang_init_update_checker();
echo wp_json_safe_encode( array( 'filters' => $filters ) );
PHP,
				$plugin_dir . '/presswow-multilanguage.php'
			);

			self::assertSame( array(), $result['filters'] );
		} finally {
			$this->remove_directory( $plugin_dir );
		}
	}

	public function test_missing_console_update_client_is_fail_safe(): void {
		$plugin_dir = $this->create_isolated_plugin_copy( false );

		try {
			$result = $this->run_php_probe(
				<<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
$wp_version     = '7.2';
$autoload_calls = 0;
$filters        = array();
spl_autoload_register(
	static function () use ( &$autoload_calls ): void {
		++$autoload_calls;
	}
);
function is_admin(): bool { return true; }
function wp_doing_cron(): bool { return false; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( string $file ): string { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {}
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
	global $filters;
	$filters[] = $hook;
}
function current_user_can( string $cap ): bool { return false; }
function esc_html( string $text ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { return $text; }
function __( string $text, string $domain = 'default' ): string { return $text; }
require_once PLUGIN_ENTRY;
pwmlang_init_update_checker();
echo wp_json_safe_encode(
	array(
		'autoload_calls' => $autoload_calls,
		'filters'        => $filters,
	)
);
PHP,
				$plugin_dir . '/presswow-multilanguage.php'
			);

			self::assertSame( 0, $result['autoload_calls'] );
			self::assertSame( array(), $result['filters'] );
		} finally {
			$this->remove_directory( $plugin_dir );
		}
	}

	public function test_uninstall_exits_early_when_called_directly_and_preserves_data_on_uninstall(): void {
		$direct = $this->run_raw_php(
			sprintf(
				'require %s;',
				var_export( self::REPO_ROOT . '/uninstall.php', true )
			)
		);
		self::assertSame( 0, $direct['status'] );
		self::assertSame( '', $direct['output'] );

		$uninstalled = $this->run_php_probe(
			<<<'PHP'
define( 'WP_UNINSTALL_PLUGIN', 'presswow-multilanguage/presswow-multilanguage.php' );
$destructive_calls = array();
function delete_option( string $name ): bool { global $destructive_calls; $destructive_calls[] = $name; return true; }
function delete_site_option( string $name ): bool { global $destructive_calls; $destructive_calls[] = $name; return true; }
function wp_clear_scheduled_hook( string $hook ): void { global $destructive_calls; $destructive_calls[] = $hook; }
function wp_unschedule_hook( string $hook ): void { global $destructive_calls; $destructive_calls[] = $hook; }
require PLUGIN_ENTRY;
echo wp_json_safe_encode( array( 'destructive_calls' => $destructive_calls ) );
PHP,
			self::REPO_ROOT . '/uninstall.php'
		);
		self::assertSame( array(), $uninstalled['destructive_calls'] );
	}

	public function test_plugin_init_is_idempotent_and_defers_textdomain_to_init(): void {
		$result = $this->run_runtime_probe( 'frontend', true );

		self::assertTrue( $result['autoload_loaded'] );
		self::assertSame( 0, $result['textdomain_calls_before_init'] );
		self::assertSame( array( 'presswow-multilanguage' ), $result['textdomain_domains_on_init'] );
		self::assertSame( $result['hook_count_after_first_init'], $result['hook_count_after_repeated_init'] );
		self::assertSame( 0, $result['plugins_loaded_translation_calls'] );
	}

	public function test_runtime_service_groups_are_partitioned_lazily_across_request_audiences(): void {
		$frontend = $this->run_runtime_probe( 'frontend', false );
		self::assertSame(
			array( Service_Group::ALWAYS, Service_Group::FRONTEND, Service_Group::ALWAYS, Service_Group::JOBS, Service_Group::ADMIN, Service_Group::REST ),
			$frontend['audiences']
		);
		self::assertSame( array( true, true, true, false, false, false ), $frontend['resolved_before_rest'] );
		self::assertSame( array( true, true, true, false, false, true ), $frontend['resolved_after_rest'] );
		self::assertSame( array(), $frontend['forbidden_frontend_init_classes'] );
		self::assertSame( 0, $frontend['rewrite_maybe_flush_init_count'] );

		$cron = $this->run_runtime_probe( 'cron', false );
		self::assertSame( array( true, true, true, true, false, false ), $cron['resolved_before_rest'] );

		$admin = $this->run_runtime_probe( 'admin', false );
		self::assertSame( array( true, false, true, true, true, false ), $admin['resolved_before_rest'] );
		self::assertSame( array( true, false, true, true, true, true ), $admin['resolved_after_rest'] );
	}

	public function test_preference_cookie_store_enforces_strict_end_anchor_and_skips_matching_cookie(): void {
		$autoload = self::REPO_ROOT . '/vendor/autoload.php';
		$result   = $this->run_php_probe(
			sprintf(
				<<<'PHP'
function is_ssl(): bool { return false; }
require_once %s;
$cookie = new \PressWOW\MultiLanguage\Routing\Preference_Cookie();
unset( $_COOKIE[ \PressWOW\MultiLanguage\Routing\Preference_Cookie::NAME ] );
$newline_rejected = $cookie->store( "en\n" );
$fresh_written    = $cookie->store( 'en' );
$_COOKIE[ \PressWOW\MultiLanguage\Routing\Preference_Cookie::NAME ] = 'en';
$duplicate_skipped = $cookie->store( 'en' );
echo wp_json_safe_encode(
	array(
		'headers_sent'      => headers_sent(),
		'newline_rejected'  => $newline_rejected,
		'fresh_written'     => $fresh_written,
		'duplicate_skipped' => $duplicate_skipped,
	)
);
PHP,
				var_export( $autoload, true )
			),
			$autoload
		);

		self::assertFalse( $result['headers_sent'] );
		self::assertFalse( $result['newline_rejected'] );
		self::assertTrue( $result['fresh_written'] );
		self::assertFalse( $result['duplicate_skipped'] );
	}

	public function test_sitemap_gmt_lastmod_formats_valid_dates_and_returns_null_on_invalid_inputs(): void {
		$autoload = self::REPO_ROOT . '/vendor/autoload.php';
		$result   = $this->run_php_probe(
			sprintf(
				<<<'PHP'
function wp_date( string $format, ?int $timestamp = null, ?\DateTimeZone $timezone = null ): string {
	$dt = new \DateTimeImmutable( '@' . (string) ( $timestamp ?? time() ) );
	return $dt->setTimezone( $timezone ?? new \DateTimeZone( 'UTC' ) )->format( $format );
}
require_once %s;
echo wp_json_safe_encode(
	array(
		'valid'   => \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '2025-05-01 12:34:56' ),
		'empty'   => \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '' ),
		'zero'    => \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( '0000-00-00 00:00:00' ),
		'invalid' => \PressWOW\MultiLanguage\Routing\Sitemap_Integration::format_gmt_lastmod( 'not-a-timestamp' ),
	)
);
PHP,
				var_export( $autoload, true )
			),
			$autoload
		);

		self::assertSame( '2025-05-01T12:34:56+00:00', $result['valid'] );
		self::assertNull( $result['empty'] );
		self::assertNull( $result['zero'] );
		self::assertNull( $result['invalid'] );
	}

	/**
	 * Run the real plugin bootstrap and runtime composition under an isolated fake WordPress audience.
	 *
	 * @return array<string, mixed>
	 */
	private function run_runtime_probe( string $audience, bool $reinitialize ): array {
		$entry        = self::REPO_ROOT . '/presswow-multilanguage.php';
		$probe_script = <<<'PHP'
define( 'ABSPATH', __DIR__ . '/' );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'PWMLANG_PROBE_AUDIENCE', %s );
define( 'PWMLANG_PROBE_REINIT', %s );
$wp_version              = '7.2';
$pwmlang_actions         = array();
$pwmlang_did             = array();
$pwmlang_textdomains     = array();
$pwmlang_translation_log = 0;

if ( ! class_exists( 'wpdb', false ) ) {
	class wpdb {
		public string $prefix             = 'wp_';
		public string $options            = 'wp_options';
		public string $posts              = 'wp_posts';
		public string $postmeta           = 'wp_postmeta';
		public string $terms              = 'wp_terms';
		public string $term_taxonomy      = 'wp_term_taxonomy';
		public string $term_relationships = 'wp_term_relationships';
		public string $termmeta           = 'wp_termmeta';
		public string $comments           = 'wp_comments';
		public string $commentmeta        = 'wp_commentmeta';
		public string $last_error         = '';
		public function prepare( string $query, mixed ...$args ): string { return $query; }
		public function get_var( string $query ): mixed { return null; }
		public function get_row( string $query, string $output = 'OBJECT' ): mixed { return null; }
		public function get_results( string $query ): array { return array(); }
		public function get_col( string $query ): array { return array(); }
		public function query( string $query ): int|bool { return 0; }
	}
}
if ( ! class_exists( 'WP_REST_Controller', false ) ) {
	class WP_REST_Controller {
		protected $namespace;
		protected $rest_base;
		public function register_routes(): void {}
	}
}
if ( ! class_exists( 'WP_REST_Server', false ) ) {
	class WP_REST_Server {
		public const READABLE   = 'GET';
		public const CREATABLE  = 'POST';
		public const EDITABLE   = 'POST, PUT, PATCH';
		public const DELETABLE  = 'DELETE';
		public const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
	}
}
$wpdb = new wpdb();

function is_admin(): bool { return 'admin' === PWMLANG_PROBE_AUDIENCE; }
function wp_doing_cron(): bool { return 'cron' === PWMLANG_PROBE_AUDIENCE; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_basename( string $file ): string { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): void {
	global $pwmlang_actions;
	$pwmlang_actions[] = array( 'hook' => $hook, 'callback' => $callback, 'priority' => $priority );
}
function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): void {
	global $pwmlang_actions;
	$pwmlang_actions[] = array( 'hook' => $hook, 'callback' => $callback, 'priority' => $priority );
}
function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool { return true; }
function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool { return true; }
function has_action( string $hook, mixed $callback = false ): bool|int {
	global $pwmlang_actions;
	foreach ( $pwmlang_actions as $entry ) {
		if ( $hook !== $entry['hook'] ) {
			continue;
		}
		if ( false === $callback || $callback === $entry['callback'] ) {
			return (int) $entry['priority'];
		}
	}
	return false;
}
function did_action( string $hook ): int {
	global $pwmlang_did;
	return $pwmlang_did[ $hook ] ?? 0;
}
function do_action( string $hook ): void {
	global $pwmlang_actions, $pwmlang_did;
	$pwmlang_did[ $hook ] = ( $pwmlang_did[ $hook ] ?? 0 ) + 1;
	foreach ( $pwmlang_actions as $entry ) {
		if ( $hook === $entry['hook'] ) {
			( $entry['callback'] )();
		}
	}
}
function current_user_can( string $cap ): bool { return false; }
function esc_html( string $text ): string { return $text; }
function esc_html__( string $text, string $domain = 'default' ): string { global $pwmlang_translation_log; ++$pwmlang_translation_log; return $text; }
function __( string $text, string $domain = 'default' ): string { global $pwmlang_translation_log; ++$pwmlang_translation_log; return $text; }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function get_option( string $name, mixed $default_value = false ): mixed {
	if ( class_exists( \PressWOW\MultiLanguage\Database\Schema::class, false ) && \PressWOW\MultiLanguage\Database\Schema::VERSION_OPTION === $name ) {
		return \PressWOW\MultiLanguage\Database\Schema::VERSION;
	}
	return $default_value;
}
function update_option( string $name, mixed $value, string|bool|null $autoload = null ): bool { return true; }
function delete_option( string $name ): bool { return true; }
function flush_rewrite_rules( bool $hard = true ): void {}
function add_rewrite_tag( string $tag, string $regex, string $query = '' ): void {}
function add_rewrite_rule( string $regex, string|array $query, string $after = 'bottom' ): void {}
function wp_cache_get( string $key, string $group = '', bool $force = false, mixed &$found = null ): mixed { $found = false; return false; }
function wp_cache_set( string $key, mixed $data, string $group = '' ): bool { return true; }
function wp_cache_delete( string $key, string $group = '' ): bool { return true; }
function home_url( string $path = '' ): string { return 'https://example.test/' . ltrim( $path, '/' ); }
function wp_upload_dir( ?string $time = null, bool $create_dir = true ): array { return array( 'baseurl' => 'https://example.test/wp-content/uploads' ); }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function wp_unslash( mixed $value ): mixed { return $value; }
function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) ?? '' ); }
function sanitize_locale_name( string $locale ): string { return $locale; }
function sanitize_text_field( string $str ): string { return trim( $str ); }
function add_shortcode( string $tag, callable $callback ): void {}
function get_bloginfo( string $show = '' ): string { return 'en-US'; }
function is_rtl(): bool { return false; }
function esc_url_raw( string $url ): string { return $url; }
function wp_json_encode( mixed $data ): string { return (string) json_encode( $data, JSON_THROW_ON_ERROR ); }
function get_post_types( array|string $args = array(), string $output = 'names' ): array { return array(); }
function get_taxonomies( array|string $args = array(), string $output = 'names' ): array { return array(); }
function register_rest_route( string $namespace, string $route, array $args = array(), bool $override = false ): bool { return true; }
function register_rest_field( string|array $object_type, string $attribute, array $args = array() ): void {}
function wp_next_scheduled( string $hook, array $args = array() ): int|false { return time() + 60; }
function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array() ): bool { return true; }
function register_meta( string $object_type, string $meta_key, array $args = array() ): bool { return true; }
function load_plugin_textdomain( string $domain, mixed $deprecated = false, string $plugin_rel_path = '' ): bool {
	global $pwmlang_textdomains;
	$pwmlang_textdomains[] = $domain;
	return true;
}

require_once PLUGIN_ENTRY;
$autoload_loaded          = pwmlang_load_autoloader();
$before_translation_calls = $pwmlang_translation_log;
pwmlang_init();
$plugins_loaded_translation_calls = $pwmlang_translation_log - $before_translation_calls;
$hook_count_after_first_init      = count( $pwmlang_actions );

if ( PWMLANG_PROBE_REINIT ) {
	pwmlang_init();
	\PressWOW\MultiLanguage\Plugin::instance()->init();
}
$hook_count_after_repeated_init = count( $pwmlang_actions );

$plugin = \PressWOW\MultiLanguage\Plugin::initialized();
if ( ! $plugin instanceof \PressWOW\MultiLanguage\Plugin ) {
	throw new \RuntimeException( 'Plugin did not initialize.' );
}
$runtime              = ( new \ReflectionProperty( \PressWOW\MultiLanguage\Plugin::class, 'runtime' ) )->getValue( $plugin );
$audiences            = array();
$resolved_before_rest = array();
foreach ( $runtime->service_groups as $group ) {
	$audiences[]            = $group->audience;
	$resolved_before_rest[] = $group->is_resolved();
}

$forbidden_init_targets          = array(
	Schema::class,
	Attachment_Reference_Index_Initializer::class,
	Registration_Opt_In_Activator::class,
	Job_Runner::class,
	Attachment_Reference_Backfill_Handler::class,
);
$forbidden_frontend_init_classes = array();
$rewrite_maybe_flush_init_count  = 0;
foreach ( $pwmlang_actions as $entry ) {
	if ( 'init' !== $entry['hook'] || ! is_array( $entry['callback'] ) || ! is_object( $entry['callback'][0] ?? null ) ) {
		continue;
	}
	$target_class = get_class( $entry['callback'][0] );
	if ( in_array( $target_class, $forbidden_init_targets, true ) ) {
		$forbidden_frontend_init_classes[] = $target_class . '::' . (string) ( $entry['callback'][1] ?? '' );
	}
	if ( Rewrite_Manager::class === $target_class && 'maybe_flush' === ( $entry['callback'][1] ?? '' ) ) {
		++$rewrite_maybe_flush_init_count;
	}
}

$textdomain_calls_before_init = count( $pwmlang_textdomains );
do_action( 'init' );
$textdomain_domains_on_init = $pwmlang_textdomains;

do_action( 'rest_api_init' );
$resolved_after_rest = array();
foreach ( $runtime->service_groups as $group ) {
	$resolved_after_rest[] = $group->is_resolved();
}

echo wp_json_safe_encode(
	array(
		'autoload_loaded'                  => $autoload_loaded,
		'plugins_loaded_translation_calls' => $plugins_loaded_translation_calls,
		'hook_count_after_first_init'      => $hook_count_after_first_init,
		'hook_count_after_repeated_init'   => $hook_count_after_repeated_init,
		'textdomain_calls_before_init'     => $textdomain_calls_before_init,
		'textdomain_domains_on_init'       => $textdomain_domains_on_init,
		'audiences'                        => $audiences,
		'resolved_before_rest'             => $resolved_before_rest,
		'resolved_after_rest'              => $resolved_after_rest,
		'forbidden_frontend_init_classes'  => $forbidden_frontend_init_classes,
		'rewrite_maybe_flush_init_count'   => $rewrite_maybe_flush_init_count,
	)
);
PHP;

		return $this->run_php_probe(
			sprintf( $probe_script, var_export( $audience, true ), $reinitialize ? 'true' : 'false' ),
			$entry
		);
	}

	private function create_isolated_plugin_copy( bool $with_update_client ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated temporary plugin bootstrap fixture.
		$container = sys_get_temp_dir() . '/pwmlang-structure-' . bin2hex( random_bytes( 8 ) );
		$directory = $container . '/presswow-multilanguage';
		self::assertTrue( mkdir( $directory . '/src/Generated', 0700, true ) );
		self::assertTrue( copy( self::REPO_ROOT . '/presswow-multilanguage.php', $directory . '/presswow-multilanguage.php' ) );
		self::assertTrue( copy( self::REPO_ROOT . '/src/Generated/Plugin_Kernel.php', $directory . '/src/Generated/Plugin_Kernel.php' ) );
		if ( $with_update_client ) {
			self::assertTrue( copy( self::REPO_ROOT . '/src/Generated/Console_Update_Client.php', $directory . '/src/Generated/Console_Update_Client.php' ) );
		}

		// phpcs:enable
		return $directory;
	}

	private function remove_directory( string $directory ): void {
		$container = dirname( $directory );
		$target    = basename( $directory ) === 'presswow-multilanguage' ? $container : $directory;
		$this->delete_tree( $target );
	}

	private function delete_tree( string $directory ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Isolated temporary fixture cleanup.
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$items = scandir( $directory );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $directory . '/' . $item;
				if ( is_dir( $path ) ) {
					$this->delete_tree( $path );
				} else {
					unlink( $path );
				}
			}
		}
		rmdir( $directory );
		// phpcs:enable
	}

	/**
	 * Execute a temporary PHP probe script defining PLUGIN_ENTRY and returning decoded JSON output.
	 *
	 * @return array<string, mixed>
	 */
	private function run_php_probe( string $script, string $entry_path ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI subprocess probe.
		$probe_file = tempnam( sys_get_temp_dir(), 'pwmlang-probe-' );
		self::assertIsString( $probe_file );

		$preamble = sprintf(
			"<?php\ndeclare( strict_types=1 );\ndefine( 'PLUGIN_ENTRY', %s );\nfunction wp_json_safe_encode( array \$value ): string { return (string) json_encode( \$value, JSON_THROW_ON_ERROR ); }\n",
			var_export( $entry_path, true )
		);
		file_put_contents( $probe_file, $preamble . $script );

		try {
			$result = $this->run_raw_php_file( $probe_file );
			self::assertSame( 0, $result['status'], 'Probe failed: ' . $result['output'] );
			$decoded = json_decode( trim( $result['output'] ), true, 512, JSON_THROW_ON_ERROR );
			self::assertIsArray( $decoded );

			return $decoded;
		} finally {
			if ( file_exists( $probe_file ) ) {
				unlink( $probe_file );
			}
		}
		// phpcs:enable
	}

	/**
	 * @return array{status:int,output:string}
	 */
	private function run_raw_php( string $code ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Isolated CLI subprocess probe.
		$probe_file = tempnam( sys_get_temp_dir(), 'pwmlang-raw-' );
		self::assertIsString( $probe_file );
		file_put_contents( $probe_file, "<?php\n" . $code );

		try {
			return $this->run_raw_php_file( $probe_file );
		} finally {
			if ( file_exists( $probe_file ) ) {
				unlink( $probe_file );
			}
		}
		// phpcs:enable
	}

	/**
	 * @return array{status:int,output:string}
	 */
	private function run_raw_php_file( string $file ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Isolated CLI subprocess probe.
		$command    = \pwmlang_php_worker_command( $file );
		$descriptor = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process    = proc_open( $command, $descriptor, $pipes );
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		return array(
			'status' => proc_close( $process ),
			'output' => $output,
		);
		// phpcs:enable
	}
}
