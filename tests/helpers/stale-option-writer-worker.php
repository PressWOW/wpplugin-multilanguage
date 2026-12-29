<?php
/**
 * Wait behind the mutation barrier, then attempt one stale option write.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once __DIR__ . '/support/worker-barrier.php';

[ , $wp_root, $plugin_root, $language, $prefix, $trigger, $result_file ] = pwmlang_worker_argv( array( 7 ) );
require rtrim( $wp_root, '/\\' ) . '/wp-load.php';
require_once rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';
global $wpdb;
$wpdb->set_prefix( $prefix );
pwmlang_worker_wait_for_file( $trigger, 30.0 );

try {
	$values = new Option_Value_Repository(
		database: $wpdb,
		barrier: new Language_Mutation_Barrier( $wpdb ),
		languages: new Language_Availability( new Settings_Repository( $wpdb ) )
	);
	$values->write( $language, 'blogname', '', 'stale' );
	pwmlang_worker_write_file( $result_file, 'written' );
} catch ( Throwable $error ) {
	pwmlang_worker_write_file( $result_file, get_class( $error ) );
}
