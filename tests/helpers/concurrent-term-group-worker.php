<?php
/**
 * Bounded second-connection worker for translation-group integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 12 !== $argc ) {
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
	$group_id,
	$term_taxonomy_id,
	$ready_file,
	$result_file,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_DEBUG', false );
define( 'SAVEQUERIES', false );

/**
 * Minimal WordPress filter seam needed by wpdb::query().
 *
 * @param string $hook_name Hook name.
 * @param mixed  $value     Filter value.
 * @return mixed
 */
function apply_filters( string $hook_name, mixed $value ): mixed {
	unset( $hook_name );
	return $value;
}

/**
 * The PHPUnit database uses a single-site prefix.
 */
function is_multisite(): bool {
	return false;
}

/**
 * No runtime filters are registered in the isolated worker.
 */
function has_filter(): bool {
	return false;
}

/**
 * Ignore wpdb's optional compatibility hooks in the isolated worker.
 */
function add_filter(): bool {
	return true;
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$outcome = array(
	'conflict' => false,
);

try {
	$database = new wpdb( $db_user, $db_password, $db_name, $db_host );
	$database->set_prefix( $table_prefix );
	$database->query( 'SET SESSION innodb_lock_wait_timeout = 3' );
	file_put_contents(
		$ready_file,
		json_encode( array( 'connection_id' => (int) $database->get_var( 'SELECT CONNECTION_ID()' ) ), JSON_THROW_ON_ERROR )
	);

	( new PressWOW\MultiLanguage\Database\Term_Translation_Repository(
		$database,
		new PressWOW\MultiLanguage\Database\Group_Lock( $database ),
		new PressWOW\MultiLanguage\Database\Cache_Versions()
	) )
		->insert_member( (int) $term_taxonomy_id, 900000001, 'post_tag', 'en', $group_id );
} catch ( PressWOW\MultiLanguage\Database\Repository_Conflict $error ) {
	$outcome['conflict'] = true;
	$outcome['message']  = $error->getMessage();
} catch ( Throwable $error ) {
	$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

$outcome['rows']    = $database->get_results(
	$database->prepare(
		'SELECT group_id, taxonomy, language FROM %i WHERE group_id = %s',
		$table_prefix . 'pwmlang_term_translations',
		$group_id
	),
	ARRAY_A
);
file_put_contents( $result_file, json_encode( $outcome, JSON_THROW_ON_ERROR ) );
