<?php
/**
 * Independent type-enablement serialization worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! in_array( $argc, array( 10, 12, 13 ), true ) ) {
	exit( 2 );
}

$wp_root     = $argv[1];
$plugin_root = $argv[2];
$db_host     = $argv[3];
$db_user     = $argv[4];
$db_password = $argv[5];
$db_name     = $argv[6];
$table_prefix = $argv[7];

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_DEBUG', false );
define( 'SAVEQUERIES', false );

function is_multisite(): bool {
	return false;
}

function apply_filters( string $hook_name, mixed $value ): mixed {
	unset( $hook_name );
	return $value;
}

function has_filter(): bool {
	return false;
}

function add_filter(): bool {
	return true;
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$wpdb = new wpdb( $db_user, $db_password, $db_name, $db_host );
$wpdb->set_prefix( $table_prefix );
$result_file = match ( $argc ) {
	10 => $argv[9],
	12 => $argv[11],
	default => $argv[12],
};

function get_option( string $name, mixed $default = false ): mixed {
	global $wpdb;
	$query = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name );
	$value = $wpdb->get_var( $query );
	return null === $value ? $default : maybe_unserialize( $value );
}

function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	global $wpdb;
	unset( $autoload );
	$serialized = maybe_serialize( $value );
	$query      = $wpdb->prepare(
		'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
		$wpdb->options,
		$name,
		$serialized,
		'off'
	);
	return false !== $wpdb->query( $query );
}

function add_option( string $name, mixed $value = '', mixed $deprecated = '', mixed $autoload = null ): bool {
	global $wpdb;
	unset( $deprecated, $autoload );
	$query = $wpdb->prepare(
		'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
		$wpdb->options,
		$name,
		maybe_serialize( $value ),
		'off'
	);
	return 1 === $wpdb->query( $query );
}

function delete_option( string $name ): bool {
	global $wpdb;
	$query = $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $name );
	return false !== $wpdb->query( $query );
}

function maybe_serialize( mixed $value ): mixed {
	return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
}

function maybe_unserialize( mixed $value ): mixed {
	if ( ! is_string( $value ) || ! preg_match( '/^[aObis]:/', $value ) ) {
		return $value;
	}
	return unserialize( $value );
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function sanitize_locale_name( string $value ): string {
	return preg_replace( '/[^A-Za-z0-9_@.-]/', '', $value ) ?? '';
}

function sanitize_key( string $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ) ?? '';
}

function post_type_exists( string $post_type ): bool {
	return 'post' === $post_type;
}

function post_type_supports( string $post_type, string $feature ): bool {
	return 'post' === $post_type && in_array( $feature, array( 'editor', 'multilanguage' ), true );
}

function use_block_editor_for_post_type( string $post_type ): bool {
	return 'post' === $post_type;
}

function taxonomy_exists( string $taxonomy ): bool {
	return 'category' === $taxonomy;
}

function get_taxonomy( string $taxonomy ): object|false {
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return false;
	}

	return (object) array(
		'name'    => $taxonomy,
		'show_ui' => true,
	);
}

function wp_generate_uuid4(): string {
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
	$hex      = bin2hex( $bytes );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
}

function wp_next_scheduled(): false {
	return false;
}

function wp_schedule_single_event(): bool {
	return true;
}

function wp_cache_delete(): bool {
	return true;
}

function do_action(): void {}

$result = array();
try {
	$settings   = new PressWOW\MultiLanguage\Options\Settings_Repository( $wpdb );
	$languages  = new PressWOW\MultiLanguage\Languages\Language_Catalog(
		new PressWOW\MultiLanguage\Languages\Language_Validator(
			new PressWOW\MultiLanguage\Languages\Flag_Registry()
		),
		$settings
	);
	$post_types = new PressWOW\MultiLanguage\Modes\Configuration\Type_Registry();
	$taxonomies = new PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry();
	$modes      = new PressWOW\MultiLanguage\Modes\Content_Mode_Registry( $post_types, $taxonomies, $settings );
	$store      = new PressWOW\MultiLanguage\Jobs\Job_Store( $wpdb );
	if ( in_array( $argc, array( 10, 12 ), true ) ) {
		$kind        = 10 === $argc ? 'post' : $argv[8];
		$type        = 10 === $argc ? 'post' : $argv[9];
		$ready_file  = 10 === $argc ? $argv[8] : $argv[10];
		$coordination = new PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository(
			$settings,
			$store,
			new PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator()
		);
		$backfills   = new PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator(
			$modes,
			$coordination,
			$store,
			static fn(): ?string => $languages->default()?->code,
			static fn(): array => array_keys( $languages->all( true ) )
		);
		$activator   = new PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner(
			$modes,
			$post_types,
			$taxonomies,
			$wpdb,
			$backfills,
			static function () use ( $ready_file, $wpdb ): void {
				file_put_contents( $ready_file, (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
				usleep( 500000 );
			}
		);
		$object_type = 'post' === $kind
			? PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::post_type( $type )
			: PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::taxonomy( $type );
		$result['job_id'] = 'post' === $kind
		? $activator->activate( $object_type )
		: $activator->activate( $object_type );
	} else {
		$kind        = $argv[8];
		$type        = $argv[9];
		$ready_file  = $argv[10];
		$trigger_file = $argv[11];
		$coordination = new PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository(
			$settings,
			$store,
			new PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator()
		);
		$backfills   = new PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator(
			$modes,
			$coordination,
			$store,
			static fn(): ?string => $languages->default()?->code,
			static fn(): array => array_keys( $languages->all( true ) )
		);
		$activator   = new PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner(
			$modes,
			$post_types,
			$taxonomies,
			$wpdb,
			$backfills
		);
		file_put_contents( $ready_file, 'ready' );
		$deadline = microtime( true ) + 5;
		while ( ! file_exists( $trigger_file ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		if ( ! file_exists( $trigger_file ) ) {
			throw new RuntimeException( 'The cross-request trigger timed out.' );
		}

		$object_type = 'post' === $kind
			? PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::post_type( $type )
			: PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type::taxonomy( $type );
		$activator->leave( $object_type, null );
		$unrelated = PressWOW\MultiLanguage\Jobs\Job::create(
			'test-unrelated',
			array( 'kind' => $kind ),
			'cross-request-' . $kind
		);
		$store->save( $unrelated );
		$result['unrelated_job_id'] = $unrelated->id();
	}
} catch ( Throwable $error ) {
	$result['error'] = get_class( $error ) . ': ' . $error->getMessage();
}

file_put_contents( $result_file, json_encode( $result, JSON_THROW_ON_ERROR ) );
