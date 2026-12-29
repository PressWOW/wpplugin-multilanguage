<?php
/**
 * Independent synchronization race worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Adapters\Field_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Sync_Engine;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args = pwmlang_worker_argv( array( 16 ), true );
[ $source_id, $worker_taxonomy, $marker, $ready_file, $result_file, $worker_mode, $field_key, $settings_option ] = array_slice( $args, 8 );
$database = pwmlang_bootstrap_wpdb_worker( $args );

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated synchronization race worker queries live DB state.

final class PWMLANG_Race_Term_Adapter implements Field_Adapter {

	public function __construct( private wpdb $database ) {}

	public function read( int $object_id ): string {
		return (string) $this->database->get_var( $this->database->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $this->database->term_taxonomy, $object_id ) );
	}

	public function write( int $object_id, mixed $value ): void {
		$this->database->query( $this->database->prepare( 'UPDATE %i SET description = %s WHERE term_taxonomy_id = %d', $this->database->term_taxonomy, (string) $value, $object_id ) );
	}
}

$result   = array();
$adapter  = new PWMLANG_Race_Term_Adapter( $database );
$read_opt = static fn( string $name ): mixed => $database->get_var( $database->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $database->options, $name ) );

try {
	if ( 'stale' === $worker_mode ) {
		$pre_option = null;
		$pre_option = static function () use ( &$pre_option, $marker, $ready_file, $read_opt ): array {
			remove_filter( 'pre_option_' . Sync_Engine::OPTION, $pre_option );
			pwmlang_worker_write_file( $ready_file, 'ready' );
			$deadline = microtime( true ) + 1.0;
			do {
				if ( null !== $read_opt( $marker ) ) {
					break;
				}
				usleep( 5000 );
			} while ( microtime( true ) < $deadline );

			return array();
		};
		add_filter( 'pre_option_' . Sync_Engine::OPTION, $pre_option );
		add_action(
			'updated_option',
			static function ( string $option ) use ( $marker, $read_opt ): void {
				if ( Sync_Engine::OPTION === $option && null !== $read_opt( $marker ) ) {
					throw new RuntimeException( 'A stale contender overwrote completed operation state.' );
				}
			}
		);
	} else {
		pwmlang_worker_write_file( $ready_file, 'boot:' . pwmlang_worker_mysql_conn_id( $database ) . "\n" );
	}

	add_action(
		'pwmlang_object_synchronized',
		static function ( string $_kind, int $event_source_id, array $event_targets, array $_fields, string $operation_id ) use ( $marker, $worker_mode, $database, $adapter, $read_opt ): void {
			if ( 'outer_wait' === $worker_mode ) {
				$operations   = maybe_unserialize( (string) $read_opt( Sync_Engine::OPTION ) );
				$source_value = $adapter->read( $event_source_id );
				foreach ( $event_targets as $event_target_id ) {
					if ( $source_value !== $adapter->read( (int) $event_target_id ) ) {
						throw new RuntimeException( 'Synchronization published before target data was durable.' );
					}
				}
				if ( ( new Transaction( $database ) )->is_active() || ! is_array( $operations ) || true !== ( $operations[ $operation_id ]['complete'] ?? false ) ) {
					throw new RuntimeException( 'Synchronization published before operation state was durable.' );
				}
			}
			$database->query( $database->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1', $database->options, $marker, '1', 'off' ) );
		}
	);

	$filter           = static function ( string $hook, array $fields ) use ( $adapter, $field_key ): array {
		if ( 'pwmlang_term_fields' === $hook ) {
			$fields[ $field_key ] = new Field_Definition( 'term', $field_key, 'Race value', $adapter, true, true );
		}
		return $fields;
	};
	$settings_fixture = get_option( $settings_option, array() );
	add_filter(
		'pre_option_' . Settings_Repository::OPTION,
		static fn(): array => is_array( $settings_fixture ) ? $settings_fixture : array()
	);

	[ $settings, $languages, $availability ] = pwmlang_worker_language_services( $database );
	[ $group_lock, , $post_repo, $terms ]    = pwmlang_worker_repos( $database );
	[ $plan, $engine ]                       = pwmlang_worker_sync_engine( $database, $settings, $languages, $availability, $group_lock, $post_repo, $terms, $filter, true );

	if ( 'fresh' === $worker_mode ) {
		pwmlang_worker_write_file( $ready_file, "engine\n", FILE_APPEND );
	} elseif ( ! file_exists( $ready_file ) ) {
		pwmlang_worker_write_file( $ready_file, "engine\n" );
	}

	$outer_wait = in_array( $worker_mode, array( 'outer_wait', 'outer_membership_wait', 'outer_group_wait', 'outer_rollback_wait', 'outer_unknown_wait' ), true );
	if ( 'outer' === $worker_mode || $outer_wait ) {
		$database->query( 'START TRANSACTION' );
		if ( 'outer_membership_wait' === $worker_mode ) {
			$result['snapshot_membership'] = $terms->find_by_object( (int) $source_id );
		} elseif ( 'outer_group_wait' === $worker_mode ) {
			$membership               = $terms->find_by_object( (int) $source_id );
			$result['snapshot_group'] = null === $membership ? array() : $terms->find_group( (string) $membership['group_id'] );
		} else {
			get_option( Sync_Engine::OPTION, array() );
		}
	}

	if ( $outer_wait ) {
		pwmlang_worker_barrier( $ready_file, $ready_file . '.go', "snapshot\n", 5.0, 'The synchronization worker was not released.', FILE_APPEND );
	}

	$result['operation'] = $engine->synchronize_term_as_system( (int) $source_id, $worker_taxonomy, array( $field_key ) );
	if ( in_array( $worker_mode, array( 'outer_wait', 'outer_group_wait' ), true ) ) {
		$database->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $database );
	} elseif ( 'outer_rollback_wait' === $worker_mode ) {
		$database->query( 'ROLLBACK' );
		After_Commit_Publications::discard_deferred( $database );
	} elseif ( 'outer_unknown_wait' === $worker_mode ) {
		After_Commit_Publications::finish_request();
		$database->query( 'ROLLBACK' );
	}

	if ( 'fresh' === $worker_mode ) {
		pwmlang_worker_write_file( $ready_file, "synchronized\n", FILE_APPEND );
	}

	if ( null === $result['operation'] ) {
		$membership              = $terms->find_by_object( (int) $source_id );
		$result['membership']    = $membership;
		$result['group']         = null === $membership ? array() : $terms->find_group( (string) $membership['group_id'] );
		$result['linked_fields'] = array_keys( $plan->linked_fields( 'term', $worker_taxonomy ) );
		$result['settings']      = $settings;
		$result['database']      = $database->get_var( 'SELECT DATABASE()' );
		$result['prefix']        = $database->prefix;
		$result['tables']        = $database->get_col( 'SHOW TABLES' );
	}
} catch ( Throwable $error ) {
	$database->query( 'ROLLBACK' );
	After_Commit_Publications::discard_deferred( $database );
	$result['error'] = pwmlang_worker_error( $error );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI worker diagnostic output.
	fwrite( STDERR, $result['error'] . PHP_EOL );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

pwmlang_worker_write_json( $result_file, $result );
