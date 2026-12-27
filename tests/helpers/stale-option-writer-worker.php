<?php
/**
 * Wait behind the mutation barrier, then attempt one stale option write.
 */

declare( strict_types=1 );

if ( 7 !== $argc ) {
	exit( 2 );
}

$wp_root     = $argv[1];
$plugin_root = $argv[2];
$language    = $argv[3];
$prefix      = $argv[4];
$trigger     = $argv[5];
$result_file = $argv[6];

require rtrim( $wp_root, '/\\' ) . '/wp-load.php';
require_once rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';
global $wpdb;
$wpdb->set_prefix( $prefix );

while ( ! file_exists( $trigger ) ) {
	usleep( 10000 );
}

try {
	$languages = new PressWOW\MultiLanguage\Languages\Language_Availability(
		new PressWOW\MultiLanguage\Options\Settings_Repository( $wpdb )
	);
	$values = new PressWOW\MultiLanguage\Options\Option_Value_Repository(
		database: $wpdb,
		barrier: new PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $wpdb ),
		languages: $languages
	);
	$values->write( $language, 'blogname', '', 'stale' );
	file_put_contents( $result_file, 'written' );
} catch ( Throwable $error ) {
	file_put_contents( $result_file, get_class( $error ) );
}
