<?php
/**
 * Full WordPress worker for concurrent post-language changer tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! in_array( $argc, array( 14, 16 ), true ) ) {
	exit( 2 );
}

[
	,
	$wp_root,
	$plugin_root,
	$db_host,
	$db_user,
	$db_password,
	$db_name,
	$table_prefix,
	$user_id,
	$post_id,
	$language,
	$hold,
	$ready_file,
	$result_file,
] = $argv;
$mode      = 16 === $argc ? $argv[14] : 'change';
$call_file = 16 === $argc ? $argv[15] : '';

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'DB_NAME', $db_name );
define( 'DB_USER', $db_user );
define( 'DB_PASSWORD', $db_password );
define( 'DB_HOST', $db_host );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'worker-auth-key' );
define( 'SECURE_AUTH_KEY', 'worker-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'worker-logged-in-key' );
define( 'NONCE_KEY', 'worker-nonce-key' );
define( 'AUTH_SALT', 'worker-auth-salt' );
define( 'SECURE_AUTH_SALT', 'worker-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'worker-logged-in-salt' );
define( 'NONCE_SALT', 'worker-nonce-salt' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_USE_THEMES', false );

$GLOBALS['table_prefix'] = $table_prefix;
require ABSPATH . 'wp-settings.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';
require rtrim( $plugin_root, '/\\' ) . '/tests/phpunit/support/Translation_Service_Test_Factory.php';

$outcome = array();

try {
	wp_set_current_user( (int) $user_id );
	$settings     = new PressWOW\MultiLanguage\Options\Settings_Repository( $GLOBALS['wpdb'] );
	$languages    = new PressWOW\MultiLanguage\Languages\Language_Catalog(
		new PressWOW\MultiLanguage\Languages\Language_Validator(
			new PressWOW\MultiLanguage\Languages\Flag_Registry()
		),
		$settings
	);
	$availability = new PressWOW\MultiLanguage\Languages\Language_Availability( $settings );
	$types        = new PressWOW\MultiLanguage\Modes\Content_Mode_Registry(
		new PressWOW\MultiLanguage\Modes\Configuration\Type_Registry(),
		new PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry(),
		$settings
	);
	$checkpoint   = static function ( string $name ) use ( $hold, $ready_file ): void {
		if ( '1' === $hold && 'membership_language_updated' === $name ) {
			file_put_contents( $ready_file, 'pending-written' );
			usleep( 800000 );
		}
	};
	$repository   = new PressWOW\MultiLanguage\Database\Post_Translation_Repository(
		$GLOBALS['wpdb'],
		new PressWOW\MultiLanguage\Database\Group_Lock( $GLOBALS['wpdb'] ),
		new PressWOW\MultiLanguage\Database\Cache_Versions(),
		null,
		$checkpoint
	);
	$translations = Translation_Service_Test_Factory::posts(
		$repository,
		$languages,
		$availability,
		new PressWOW\MultiLanguage\Database\Cache_Versions(),
		$GLOBALS['wpdb']
	);
	$remapper     = static function () use ( $mode, $hold, $ready_file, $call_file ): void {
		if ( 'retry' !== $mode ) {
			throw new RuntimeException( 'leave remapping pending' );
		}
		file_put_contents( $call_file, getmypid() . PHP_EOL, FILE_APPEND | LOCK_EX );
		if ( '1' === $hold ) {
			file_put_contents( $ready_file, 'remapping' );
			usleep( 800000 );
		}
	};
	$remapper_contract = new class( $remapper ) implements PressWOW\MultiLanguage\Contracts\Post_Language_Remapper {
		private Closure $callback;

		public function __construct( callable $callback ) {
			$this->callback = Closure::fromCallable( $callback );
		}

		public function remap_post( int $changed_post_id, string $old_language, string $new_language ): void {
			( $this->callback )( $changed_post_id, $old_language, $new_language );
		}
	};
	$pending_store      = new PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator( $GLOBALS['wpdb'] );
	$runner             = new PressWOW\MultiLanguage\Content\Pending_Remapping_Runner(
		$translations,
		$pending_store,
		$types,
		$GLOBALS['wpdb'],
		$remapper_contract
	);
	$changer            = new PressWOW\MultiLanguage\Content\Post_Language_Changer(
		$translations,
		$runner,
		$types
	);
	$result       = 'retry' === $mode
		? $runner->retry( (int) $post_id )
		: $changer->change( (int) $post_id, $language );
	if ( $result instanceof WP_Error ) {
		$outcome['error_code'] = $result->get_error_code();
		$outcome['status']     = $result->get_error_data()['status'] ?? null;
	} else {
		$outcome['old_language']       = $result->old_language();
		$outcome['new_language']       = $result->new_language();
		$outcome['remapping_complete'] = $result->remapping_complete();
	}
} catch ( PressWOW\MultiLanguage\Content\Post_Language_Change_Exception $error ) {
	$mapped                = PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper::map( $error );
	$outcome['error_code'] = $mapped->get_error_code();
	$outcome['status']     = $mapped->get_error_data()['status'] ?? null;
} catch ( Throwable $error ) {
	$outcome['exception'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $outcome, JSON_THROW_ON_ERROR ) );
