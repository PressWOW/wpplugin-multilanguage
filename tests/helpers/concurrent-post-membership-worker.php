<?php
/**
 * Independent post-membership mutation worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 16 !== $argc ) {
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
	$mode,
	$post_id,
	$group_id,
	$language,
	$ready_file,
	$result_file,
	$unused_one,
	$unused_two,
] = $argv;

unset( $unused_one, $unused_two );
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

function wp_cache_get(): false {
	return false;
}

function wp_cache_add(): bool {
	return true;
}

function wp_cache_incr(): int {
	return 2;
}

function current_time(): string {
	return gmdate( 'Y-m-d H:i:s' );
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$outcome = array();
try {
	$database = new wpdb( $db_user, $db_password, $db_name, $db_host );
	$database->set_prefix( $table_prefix );
	$repository = new PressWOW\MultiLanguage\Database\Post_Translation_Repository(
		$database,
		new PressWOW\MultiLanguage\Database\Group_Lock( $database ),
		new PressWOW\MultiLanguage\Database\Cache_Versions()
	);
	file_put_contents( $ready_file, 'ready' );
	$outcome['result'] = match ( $mode ) {
		'remove'  => array() !== $repository->remove_member_with_outcome( (int) $post_id )->unlinked,
		'change'  => null !== $repository->change_language( (int) $post_id, $language )->language_change,
		'replace' => null !== $repository->replace_member( $group_id, (int) $post_id, $language )->current,
		'barrier_replace' => ( new PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $database ) )->run(
			static fn(): bool => null !== $repository->replace_member( $group_id, (int) $post_id, $language )->current
		),
		default   => throw new RuntimeException( 'Unknown membership worker mode.' ),
	};
} catch ( Throwable $error ) {
	$outcome['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $outcome, JSON_THROW_ON_ERROR ) );
