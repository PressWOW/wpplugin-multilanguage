<?php
/**
 * PHPUnit bootstrap for WordPress integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/qa/phpunittests/Support/php-worker-command.php';
require_once __DIR__ . '/phpunit/support/Test_Language_Runtime.php';
require_once __DIR__ . '/phpunit/support/Test_Linked_Mode_Runtime.php';
require_once __DIR__ . '/phpunit/support/Test_Mode_Runtime.php';
require_once __DIR__ . '/phpunit/support/Test_Service_Factory.php';
require_once __DIR__ . '/phpunit/support/Job_Test_Runtime.php';
require_once __DIR__ . '/phpunit/support/Job_Runtime_Factory.php';
require_once __DIR__ . '/phpunit/support/Job_Store_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Link_Resolver_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Attachment_Deletion_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Translation_Service_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Explicit_Dependency_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Request_Router_Test_Factory.php';
require_once __DIR__ . '/phpunit/support/Settings_Page_Factory.php';
require_once __DIR__ . '/phpunit/support/After_Commit_Assertion_Trait.php';
require_once __DIR__ . '/phpunit/support/Process_Race_Test_Trait.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$wp_phpunit_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = getenv( 'WP_PHPUNIT_DIR' );
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define( 'WP_TESTS_CONFIG_FILE_PATH', dirname( __DIR__ ) . '/tests/wp-config.php' );
	}
}

if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

if ( ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_env_config  = $wp_phpunit_dir . '/wp-tests-config.php';
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define(
			'WP_TESTS_CONFIG_FILE_PATH',
			is_readable( $wp_env_config ) ? $wp_env_config : dirname( __DIR__ ) . '/tests/wp-config.php'
		);
	}
}

require_once $wp_phpunit_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/presswow-multilanguage.php';
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/phpunit/support/Integration_Test_Case.php';

( new \PressWOW\MultiLanguage\Database\Schema( $GLOBALS['wpdb'] ) )->maybe_install();

/**
 * Return every composed runtime hook service for integration-test inspection.
 *
 * @return array<int,\PressWOW\MultiLanguage\Contracts\Hookable>
 */
function pwmlang_test_runtime_services(): array {
	$plugin = \PressWOW\MultiLanguage\Plugin::initialized();
	if ( null === $plugin ) {
		return array();
	}

	$runtime_property = new ReflectionProperty( \PressWOW\MultiLanguage\Plugin::class, 'runtime' );
	$runtime          = $runtime_property->getValue( $plugin );

	return array_merge(
		...array_map(
			static fn( \PressWOW\MultiLanguage\Bootstrap\Service_Group $group ): array => $group->services(),
			$runtime->service_groups
		)
	);
}

/* The WordPress test bootstrap is frontend-shaped; register admin adapters for tests that simulate admin requests. */
$runtime_property = new ReflectionProperty( \PressWOW\MultiLanguage\Plugin::class, 'runtime' );
$runtime          = $runtime_property->getValue( \PressWOW\MultiLanguage\Plugin::initialized() );
foreach ( $runtime->service_groups as $group ) {
	if ( \PressWOW\MultiLanguage\Bootstrap\Service_Group::ADMIN !== $group->audience ) {
		continue;
	}
	foreach ( $group->services() as $service ) {
		$service->register_hooks();
	}
}
