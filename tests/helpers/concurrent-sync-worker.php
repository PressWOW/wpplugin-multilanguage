<?php
/**
 * Independent synchronization race worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 16 !== $argc ) {
	fwrite( STDERR, 'Unexpected argument count: ' . $argc . PHP_EOL );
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
	$source_id,
	$taxonomy,
	$marker,
	$ready_file,
	$result_file,
	$mode,
	$field_key,
	$settings_option,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_DEBUG', false );
define( 'SAVEQUERIES', false );

$pwmlang_worker_filters = array();
$pwmlang_worker_actions = array();

function is_multisite(): bool {
	return false;
}

function add_filter( string $hook, callable $callback ): bool {
	$GLOBALS['pwmlang_worker_filters'][ $hook ][] = $callback;
	return true;
}

function remove_filter( string $hook, callable $callback ): bool {
	foreach ( $GLOBALS['pwmlang_worker_filters'][ $hook ] ?? array() as $index => $registered ) {
		if ( $registered === $callback ) {
			unset( $GLOBALS['pwmlang_worker_filters'][ $hook ][ $index ] );
		}
	}
	return true;
}

function has_filter( string $hook ): bool {
	return ! empty( $GLOBALS['pwmlang_worker_filters'][ $hook ] );
}

function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
	foreach ( $GLOBALS['pwmlang_worker_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$arguments );
	}
	return $value;
}

function add_action( string $hook, callable $callback ): bool {
	$GLOBALS['pwmlang_worker_actions'][ $hook ][] = $callback;
	return true;
}

function do_action( string $hook, mixed ...$arguments ): void {
	foreach ( $GLOBALS['pwmlang_worker_actions'][ $hook ] ?? array() as $callback ) {
		$callback( ...$arguments );
	}
}

require ABSPATH . WPINC . '/class-wpdb.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

$wpdb = new wpdb( $db_user, $db_password, $db_name, $db_host );
$wpdb->set_prefix( $table_prefix );

function maybe_serialize( mixed $value ): mixed {
	return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
}

function maybe_unserialize( mixed $value ): mixed {
	if ( ! is_string( $value ) || ! preg_match( '/^[aObis]:/', $value ) ) {
		return $value;
	}
	return unserialize( $value );
}

function get_option( string $name, mixed $default = false ): mixed {
	global $wpdb;

	$pre = apply_filters( 'pre_option_' . $name, false, $name, $default );
	if ( false !== $pre ) {
		return $pre;
	}
	$query = $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name );
	$value = $wpdb->get_var( $query );
	return null === $value ? $default : maybe_unserialize( $value );
}

function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	global $wpdb;

	unset( $autoload );
	$old_value = get_option( $name, null );
	$query     = $wpdb->prepare(
		'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)
		ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
		$wpdb->options,
		$name,
		maybe_serialize( $value ),
		'off'
	);
	$updated   = false !== $wpdb->query( $query );
	if ( $updated ) {
		do_action( 'updated_option', $name, $old_value, $value );
	}
	return $updated;
}

function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}

function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

function sanitize_locale_name( string $value ): string {
	return preg_replace( '/[^A-Za-z0-9_@.-]/', '', $value ) ?? '';
}

function wp_cache_delete(): bool {
	return true;
}

function wp_debug_backtrace_summary(): string {
	return '';
}

final class PWMLANG_Race_Term_Adapter {

	public function __construct( private wpdb $database ) {}

	public function read( int $object_id ): string {
		return (string) $this->database->get_var(
			$this->database->prepare(
				'SELECT description FROM %i WHERE term_taxonomy_id = %d',
				$this->database->term_taxonomy,
				$object_id
			)
		);
	}

	public function write( int $object_id, mixed $value ): void {
		$this->database->query(
			$this->database->prepare(
				'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d',
				$this->database->term_taxonomy,
				(string) $value,
				$object_id
			)
		);
	}
}

$result = array();
try {
	if ( 'stale' === $mode ) {
		$pre_option = null;
		$pre_option = static function () use ( &$pre_option, $marker, $ready_file, $wpdb ): array {
			remove_filter( 'pre_option_' . PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION, $pre_option );
			file_put_contents( $ready_file, 'ready' );
			$deadline = microtime( true ) + 1.0;
			do {
				$completed = $wpdb->get_var(
					$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $marker )
				);
				if ( null !== $completed ) {
					break;
				}
				usleep( 20000 );
			} while ( microtime( true ) < $deadline );

			return array();
		};
		add_filter( 'pre_option_' . PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION, $pre_option );
		add_action(
			'updated_option',
			static function ( string $option ) use ( $marker, $wpdb ): void {
				if ( PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION !== $option ) {
					return;
				}
				$completed = $wpdb->get_var(
					$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $marker )
				);
				if ( null !== $completed ) {
					throw new RuntimeException( 'A stale contender overwrote completed operation state.' );
				}
			}
		);
	} else {
		file_put_contents( $ready_file, 'boot:' . $wpdb->get_var( 'SELECT CONNECTION_ID()' ) . "\n" );
	}

	add_action(
		'pwmlang_object_synchronized',
		static function (
			string $_kind,
			int $event_source_id,
			array $event_targets,
			array $_fields,
			string $operation_id
		) use ( $marker, $mode, $wpdb ): void {
			if ( 'outer_wait' === $mode ) {
				$operations = maybe_unserialize(
					(string) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT option_value FROM %i WHERE option_name = %s',
							$wpdb->options,
							PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION
						)
					)
				);
				$source_value = (string) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT description FROM %i WHERE term_taxonomy_id = %d',
						$wpdb->term_taxonomy,
						$event_source_id
					)
				);
				foreach ( $event_targets as $event_target_id ) {
					$target_value = (string) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT description FROM %i WHERE term_taxonomy_id = %d',
							$wpdb->term_taxonomy,
							(int) $event_target_id
						)
					);
					if ( $source_value !== $target_value ) {
						throw new RuntimeException( 'Synchronization published before target data was durable.' );
					}
				}
				if (
					( new \PressWOW\MultiLanguage\Database\Transaction( $wpdb ) )->is_active()
					|| ! is_array( $operations )
					|| true !== ( $operations[ $operation_id ]['complete'] ?? false )
				) {
					throw new RuntimeException( 'Synchronization published before operation state was durable.' );
				}
			}
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)
					ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1',
					$wpdb->options,
					$marker,
					'1',
					'off'
				)
			);
		}
	);

	$adapter  = new PWMLANG_Race_Term_Adapter( $wpdb );
	$filter   = static function ( string $hook, array $fields ) use ( $adapter, $field_key ): array {
		if ( 'pwmlang_term_fields' === $hook ) {
			$fields[ $field_key ] = new PressWOW\MultiLanguage\Sync\Field_Definition(
				'term',
				$field_key,
				'Race value',
				$adapter,
				true,
				true
			);
		}
		return $fields;
	};
	$registry = new PressWOW\MultiLanguage\Sync\Field_Registry(
		$wpdb,
		new PressWOW\MultiLanguage\Database\Term_Identity_Reader( $wpdb ),
		$filter,
		allow_object_registrations: true
	);
	$settings_fixture = get_option( $settings_option, array() );
	add_filter(
		'pre_option_' . PressWOW\MultiLanguage\Options\Settings_Repository::OPTION,
		static fn(): array => is_array( $settings_fixture ) ? $settings_fixture : array()
	);
	$settings   = new PressWOW\MultiLanguage\Options\Settings_Repository( $wpdb );
	$plan       = new PressWOW\MultiLanguage\Sync\Sync_Plan( $registry, $settings );
	$group_lock = new PressWOW\MultiLanguage\Database\Group_Lock( $wpdb );
	$versions   = new PressWOW\MultiLanguage\Database\Cache_Versions();
	$terms      = new PressWOW\MultiLanguage\Database\Term_Translation_Repository( $wpdb, $group_lock, $versions );
	$posts      = new PressWOW\MultiLanguage\Database\Post_Translation_Repository( $wpdb, $group_lock, $versions );
	$language_settings = new PressWOW\MultiLanguage\Options\Settings_Repository( $wpdb );
	$languages  = new PressWOW\MultiLanguage\Languages\Language_Catalog(
		new PressWOW\MultiLanguage\Languages\Language_Validator(
			new PressWOW\MultiLanguage\Languages\Flag_Registry()
		),
		$language_settings
	);
	$availability = new PressWOW\MultiLanguage\Languages\Language_Availability( $language_settings );
	$engine     = new PressWOW\MultiLanguage\Sync\Sync_Engine(
		$plan,
		$posts,
		$terms,
		$languages,
		$availability,
		$group_lock,
		$wpdb
	);
	if ( 'fresh' === $mode ) {
		file_put_contents( $ready_file, "engine\n", FILE_APPEND );
	} elseif ( ! file_exists( $ready_file ) ) {
		file_put_contents( $ready_file, "engine\n" );
	}
	if (
		in_array(
			$mode,
			array( 'outer', 'outer_wait', 'outer_membership_wait', 'outer_group_wait', 'outer_rollback_wait', 'outer_unknown_wait' ),
			true
		)
	) {
		$wpdb->query( 'START TRANSACTION' );
		if ( 'outer_membership_wait' === $mode ) {
			$result['snapshot_membership'] = $terms->find_by_object( (int) $source_id );
		} elseif ( 'outer_group_wait' === $mode ) {
			$membership               = $terms->find_by_object( (int) $source_id );
			$result['snapshot_group'] = null === $membership ? array() : $terms->find_group( (string) $membership['group_id'] );
		} else {
			get_option( PressWOW\MultiLanguage\Sync\Sync_Engine::OPTION, array() );
		}
	}
	if (
		in_array(
			$mode,
			array( 'outer_wait', 'outer_membership_wait', 'outer_group_wait', 'outer_rollback_wait', 'outer_unknown_wait' ),
			true
		)
	) {
		file_put_contents( $ready_file, "snapshot\n", FILE_APPEND );
		$signal   = $ready_file . '.go';
		$deadline = microtime( true ) + 5.0;
		while ( ! file_exists( $signal ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		if ( ! file_exists( $signal ) ) {
			throw new RuntimeException( 'The synchronization worker was not released.' );
		}
	}
	$result['operation'] = $engine->synchronize_term_as_system( (int) $source_id, $taxonomy, array( $field_key ) );
	if ( in_array( $mode, array( 'outer_wait', 'outer_group_wait' ), true ) ) {
		$wpdb->query( 'COMMIT' );
		PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
	} elseif ( 'outer_rollback_wait' === $mode ) {
		$wpdb->query( 'ROLLBACK' );
		PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
	} elseif ( 'outer_unknown_wait' === $mode ) {
		PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
		$wpdb->query( 'ROLLBACK' );
	}
	if ( 'fresh' === $mode ) {
		file_put_contents( $ready_file, "synchronized\n", FILE_APPEND );
	}
	if ( null === $result['operation'] ) {
		$membership              = $terms->find_by_object( (int) $source_id );
		$result['membership']    = $membership;
		$result['group']         = null === $membership ? array() : $terms->find_group( (string) $membership['group_id'] );
		$result['linked_fields'] = array_keys( $plan->linked_fields( 'term', $taxonomy ) );
		$result['settings']      = $settings;
		$result['database']      = $wpdb->get_var( 'SELECT DATABASE()' );
		$result['prefix']        = $wpdb->prefix;
		$result['tables']        = $wpdb->get_col( 'SHOW TABLES' );
	}
} catch ( Throwable $error ) {
	if ( isset( $wpdb ) && $wpdb instanceof wpdb ) {
		$wpdb->query( 'ROLLBACK' );
		PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
	}
	$result['error'] = get_class( $error ) . ': ' . $error->getMessage();
	fwrite( STDERR, $result['error'] . PHP_EOL );
}

file_put_contents( $result_file, json_encode( $result, JSON_THROW_ON_ERROR ) );
