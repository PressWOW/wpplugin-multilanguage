<?php
/**
 * Bounded second-connection worker for source-anchor removal races.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 13 !== $argc ) {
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
	$object_type,
	$object_id,
	$delete_core,
	$ready_file,
	$result_file,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_DEBUG', false );
define( 'SAVEQUERIES', false );

function apply_filters( string $hook_name, mixed $value ): mixed {
	unset( $hook_name );
	return $value;
}

function is_multisite(): bool {
	return false;
}

function has_filter(): bool {
	return false;
}

function add_filter(): bool {
	return true;
}

function is_wp_error(): bool {
	return false;
}

function clean_post_cache(): void {}

function clean_term_cache(): void {}

function wp_cache_get(): false {
	return false;
}

function wp_cache_add(): bool {
	return true;
}

function wp_cache_incr(): int {
	return 2;
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$outcome = array( 'removed' => false );

try {
	$database = new wpdb( $db_user, $db_password, $db_name, $db_host );
	$database->set_prefix( $table_prefix );
	$checkpoint = static function ( string $name ) use ( $ready_file ): void {
		if ( 'group_locked' === $name ) {
			file_put_contents( $ready_file, 'locked' );
			usleep( 500000 );
		}
	};

	if ( 'post' === $object_type ) {
		$outcome['removed'] = array() !== ( new PressWOW\MultiLanguage\Database\Post_Translation_Repository(
			$database,
			new PressWOW\MultiLanguage\Database\Group_Lock( $database ),
			new PressWOW\MultiLanguage\Database\Cache_Versions(),
			null,
			$checkpoint
		) )->remove_member_with_outcome( (int) $object_id )->unlinked;
		if ( '1' === $delete_core ) {
			$database->delete( $database->posts, array( 'ID' => (int) $object_id ) );
		}
	} else {
		$outcome['removed'] = array() !== ( new PressWOW\MultiLanguage\Database\Term_Translation_Repository(
			$database,
			new PressWOW\MultiLanguage\Database\Group_Lock( $database ),
			new PressWOW\MultiLanguage\Database\Cache_Versions(),
			null,
			$checkpoint
		) )->remove_member_with_outcome( (int) $object_id )->unlinked;
		if ( '1' === $delete_core ) {
			$database->delete(
				$database->term_taxonomy,
				array( 'term_taxonomy_id' => (int) $object_id )
			);
		}
	}
} catch ( Throwable $error ) {
	$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $outcome, JSON_THROW_ON_ERROR ) );
