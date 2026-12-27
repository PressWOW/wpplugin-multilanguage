<?php
/**
 * Full WordPress worker for term-assignment and creation races.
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
	$user_id,
	$operation_json,
	$ready_file,
	$release_file,
	$result_file,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'DB_NAME', $db_name );
define( 'DB_USER', $db_user );
define( 'DB_PASSWORD', $db_password );
define( 'DB_HOST', $db_host );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'assignment-race-auth-key' );
define( 'SECURE_AUTH_KEY', 'assignment-race-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'assignment-race-logged-in-key' );
define( 'NONCE_KEY', 'assignment-race-nonce-key' );
define( 'AUTH_SALT', 'assignment-race-auth-salt' );
define( 'SECURE_AUTH_SALT', 'assignment-race-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'assignment-race-logged-in-salt' );
define( 'NONCE_SALT', 'assignment-race-nonce-salt' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_USE_THEMES', false );

$GLOBALS['table_prefix'] = $table_prefix;
require ABSPATH . 'wp-settings.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';
require rtrim( $plugin_root, '/\\' ) . '/tests/phpunit/support/Translation_Service_Test_Factory.php';

$operation = json_decode( $operation_json, true, 512, JSON_THROW_ON_ERROR );
$outcome   = array();

/**
 * Wait for the coordinating process to release this worker.
 */
function pwmlang_assignment_race_wait( string $ready_file, string $release_file, string $phase ): void {
	file_put_contents( $ready_file, $phase );
	$deadline = microtime( true ) + 10;
	while ( ! file_exists( $release_file ) && microtime( true ) < $deadline ) {
		usleep( 10000 );
	}
	if ( ! file_exists( $release_file ) ) {
		throw new RuntimeException( 'The assignment race release timed out at ' . $phase . '.' );
	}
}

try {
	global $wpdb;
	wp_set_current_user( (int) $user_id );
	$settings        = new PressWOW\MultiLanguage\Options\Settings_Repository( $wpdb );
	$languages       = new PressWOW\MultiLanguage\Languages\Language_Catalog(
		new PressWOW\MultiLanguage\Languages\Language_Validator(
			new PressWOW\MultiLanguage\Languages\Flag_Registry()
		),
		$settings
	);
	$availability    = new PressWOW\MultiLanguage\Languages\Language_Availability( $settings );
	$types           = new PressWOW\MultiLanguage\Modes\Content_Mode_Registry(
		new PressWOW\MultiLanguage\Modes\Configuration\Type_Registry(),
		new PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry(),
		$settings
	);
	$group_lock      = new PressWOW\MultiLanguage\Database\Group_Lock( $wpdb );
	$cache_versions  = new PressWOW\MultiLanguage\Database\Cache_Versions();
	$repository      = new PressWOW\MultiLanguage\Database\Term_Translation_Repository( $wpdb, $group_lock, $cache_versions );
	$translations    = Translation_Service_Test_Factory::terms(
		$repository,
		$languages,
		$availability,
		$cache_versions,
		$wpdb
	);
	$mapper          = new PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper( $wpdb, $availability );
	$assignment_lock = new PressWOW\MultiLanguage\Terms\Term_Assignment_Lock( $wpdb );
	$term_tx         = new PressWOW\MultiLanguage\Database\Transaction(
		$wpdb,
		array(
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			$wpdb->prefix . 'pwmlang_term_translations',
		)
	);
	$assignments     = new PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator(
		$types,
		$mapper,
		$languages,
		$availability,
		new PressWOW\MultiLanguage\Context\Scoped_Context(
			new PressWOW\MultiLanguage\Context\Language_Context( null, false, 'worker' )
		),
		$wpdb,
		$term_tx,
		$assignment_lock,
		new PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization()
	);
	$assignments->register_hooks();

	if ( 'remap_success' === $operation['type'] ) {
		add_action(
			'delete_term_relationships',
			static function ( int $object_id ) use ( $operation, $ready_file, $release_file ): void {
				if ( (int) $operation['post_id'] === $object_id ) {
					pwmlang_assignment_race_wait( $ready_file, $release_file, 'before_remove' );
				}
			},
			1
		);
		$assignments->remap_post( (int) $operation['post_id'], (string) $operation['old_language'], (string) $operation['new_language'] );
		$outcome['success'] = true;
	} elseif ( 'remap_failure' === $operation['type'] ) {
		add_action(
			'add_term_relationship',
			static function ( int $object_id, int $term_taxonomy_id ) use ( $operation, $ready_file, $release_file ): void {
				if (
					(int) $operation['post_id'] === $object_id
					&& (int) $operation['fail_term_taxonomy_id'] === $term_taxonomy_id
				) {
					pwmlang_assignment_race_wait( $ready_file, $release_file, 'before_failure' );
					throw new RuntimeException( 'Injected remap failure.' );
				}
			},
			1,
			2
		);
		try {
			$assignments->remap_post( (int) $operation['post_id'], (string) $operation['old_language'], (string) $operation['new_language'] );
		} catch ( Throwable $error ) {
			$outcome['failed'] = true;
			$outcome['class']  = get_class( $error );
		}
	} elseif ( 'assign' === $operation['type'] ) {
		$connection_id = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		file_put_contents( $ready_file, 'boot:' . $connection_id . "\nready" );
		$write  = static fn(): array|WP_Error => $assignments->assign(
			(int) $operation['post_id'],
			array_map( 'intval', $operation['term_ids'] ),
			(string) $operation['taxonomy']
		);
		$result = ! empty( $operation['suppress_sync'] )
		? PressWOW\MultiLanguage\Sync\Sync_Engine::run_guarded( 'post', (int) $operation['post_id'], $write )
		: $write();
		if ( $result instanceof WP_Error ) {
			$outcome['error_code'] = $result->get_error_code();
		} else {
			$outcome['success'] = true;
		}
	} else {
		$term_hooks = new PressWOW\MultiLanguage\Terms\Term_Language_Hooks(
			$types,
			$languages,
			$availability,
			new PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier( $wpdb ),
			$translations,
			$term_tx,
			$assignment_lock,
			$assignments,
			$wpdb
		);
		$collisions = new PressWOW\MultiLanguage\Terms\Term_Collision_Filter( $types, $term_hooks );

		$sync_plan       = new PressWOW\MultiLanguage\Sync\Sync_Plan(
			new PressWOW\MultiLanguage\Sync\Field_Registry(
				$wpdb,
				new PressWOW\MultiLanguage\Database\Term_Identity_Reader( $wpdb )
			),
			$settings
		);
		$post_repository = new PressWOW\MultiLanguage\Database\Post_Translation_Repository( $wpdb, $group_lock, $cache_versions );
		$sync            = new PressWOW\MultiLanguage\Sync\Sync_Engine(
			$sync_plan,
			$post_repository,
			$repository,
			$languages,
			$availability,
			$group_lock,
			$wpdb
		);
		$creator         = new PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service(
			$types,
			$translations,
			$sync,
			$term_hooks,
			$assignment_lock
		);
		$mutations       = new PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands(
			$types,
			$translations,
			$repository,
			$assignments,
			$term_hooks,
			$assignment_lock
		);
		$term_hooks->register_hooks();
		$collisions->register_hooks();

		if ( 'unlink' === $operation['type'] ) {
			add_filter(
				'user_has_cap',
				static function ( array $all_caps, array $required_caps, array $args ) use ( $operation ): array {
					unset( $required_caps );
					if (
						isset( $args[2] )
						&& (int) $operation['denied_term_id'] === (int) $args[2]
					) {
						$all_caps['manage_categories'] = false;
					}
					return $all_caps;
				},
				10,
				3
			);
			if ( ! empty( $operation['pause_before_member_lock'] ) ) {
				$paused = false;
				add_filter(
					'query',
					static function ( string $query ) use ( &$paused, $ready_file, $release_file ): string {
						if ( ! $paused && str_contains( $query, 'GET_LOCK' ) && str_contains( $query, 'pwmlang-assign-' ) ) {
							$paused = true;
							pwmlang_assignment_race_wait( $ready_file, $release_file, 'before_member_lock' );
						}
						return $query;
					}
				);
			}
			$result = $mutations->unlink( (int) $operation['term_taxonomy_id'] );
		} elseif ( 'change_language' === $operation['type'] ) {
			$paused = false;
			add_filter(
				'query',
				static function ( string $query ) use ( &$paused, $ready_file, $release_file ): string {
					if ( ! $paused && str_contains( $query, 'GET_LOCK' ) && str_contains( $query, 'pwmlang:' ) ) {
						$paused = true;
						pwmlang_assignment_race_wait( $ready_file, $release_file, 'after_precheck' );
					}
					return $query;
				}
			);
			$result = $mutations->change_language( (int) $operation['term_taxonomy_id'], (string) $operation['language'] );
		} else {
			file_put_contents( $ready_file, 'ready' );
			pwmlang_assignment_race_wait( $ready_file, $release_file, 'ready' );
			$result = $creator->create( (int) $operation['term_taxonomy_id'], (string) $operation['language'] );
		}
		if ( $result instanceof WP_Error ) {
			$outcome['error_code'] = $result->get_error_code();
		} else {
			$outcome['success'] = true;
			$outcome['result']  = is_int( $result ) ? $result : $result->translations();
		}
	}
} catch ( Throwable $error ) {
	$outcome['exception'] = get_class( $error ) . ': ' . $error->getMessage();
}

remove_all_actions( 'shutdown' );
file_put_contents( $result_file, wp_json_encode( $outcome, JSON_THROW_ON_ERROR ) );
