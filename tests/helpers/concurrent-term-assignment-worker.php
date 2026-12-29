<?php
/**
 * Full WordPress worker for term-assignment and creation races.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use PressWOW\MultiLanguage\Terms\Term_Collision_Filter;
use PressWOW\MultiLanguage\Terms\Term_Language_Hooks;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;

require_once __DIR__ . '/support/worker-barrier.php';

$args = pwmlang_worker_argv( array( 13 ) );
[ $user_id, $operation_json, $ready_file, $release_file, $result_file ] = array_slice( $args, 8 );

$pwmlang_wp_worker = array(
	'args'              => $args,
	'salt_prefix'       => 'assignment-race',
	'load_test_factory' => true,
);
require __DIR__ . '/support/wp-worker-bootstrap.php';

$operation = json_decode( $operation_json, true, 512, JSON_THROW_ON_ERROR );
$wait      = static function ( string $phase ) use ( $ready_file, $release_file ): void {
	pwmlang_worker_barrier( $ready_file, $release_file, $phase, 10.0, 'The assignment race release timed out at ' . $phase . '.' );
};

pwmlang_worker_run_json(
	$result_file,
	static function ( array $outcome ) use ( $user_id, $operation, $ready_file, $wait ): array {
		global $wpdb;
		wp_set_current_user( (int) $user_id );
		[ $settings, $languages, $availability, $types ]         = pwmlang_worker_language_services( $wpdb );
		[ $group_lock, $cache_versions, $post_repo, $term_repo ] = pwmlang_worker_repos( $wpdb );
		$translations    = Translation_Service_Test_Factory::terms( $term_repo, $languages, $availability, $cache_versions, $wpdb );
		$mapper          = new Taxonomy_Assignment_Mapper( $wpdb, $availability );
		$assignment_lock = new Term_Assignment_Lock( $wpdb );
		$term_tx         = new Transaction( $wpdb, array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->prefix . 'pwmlang_term_translations' ) );
		$assignments     = new Term_Assignment_Coordinator(
			$types,
			$mapper,
			$languages,
			$availability,
			new Scoped_Context( new Language_Context( null, false, 'worker' ) ),
			$wpdb,
			$term_tx,
			$assignment_lock,
			new Authoritative_Relationship_Query_Authorization()
		);
		$assignments->register_hooks();

		if ( 'remap_success' === $operation['type'] ) {
			add_action(
				'delete_term_relationships',
				static function ( int $object_id ) use ( $operation, $wait ): void {
					if ( (int) $operation['post_id'] === $object_id ) {
						$wait( 'before_remove' );
					}
				},
				1
			);
			$assignments->remap_post( (int) $operation['post_id'], (string) $operation['old_language'], (string) $operation['new_language'] );
			$outcome['success'] = true;
		} elseif ( 'remap_failure' === $operation['type'] ) {
			add_action(
				'add_term_relationship',
				static function ( int $object_id, int $ttid ) use ( $operation, $wait ): void {
					if ( (int) $operation['post_id'] === $object_id && (int) $operation['fail_term_taxonomy_id'] === $ttid ) {
						$wait( 'before_failure' );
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
			pwmlang_worker_write_file( $ready_file, 'boot:' . pwmlang_worker_mysql_conn_id( $wpdb ) . "\nready" );
			$write  = static fn(): array|WP_Error => $assignments->assign( (int) $operation['post_id'], array_map( 'intval', $operation['term_ids'] ), (string) $operation['taxonomy'] );
			$result = ! empty( $operation['suppress_sync'] ) ? Sync_Engine::run_guarded( 'post', (int) $operation['post_id'], $write ) : $write();
			if ( $result instanceof WP_Error ) {
				$outcome['error_code'] = $result->get_error_code();
			} else {
				$outcome['success'] = true;
			}
		} else {
			$term_hooks = new Term_Language_Hooks( $types, $languages, $availability, new Language_Mutation_Barrier( $wpdb ), $translations, $term_tx, $assignment_lock, $assignments, $wpdb );
			$collisions = new Term_Collision_Filter( $types, $term_hooks );
			[ , $sync ] = pwmlang_worker_sync_engine( $wpdb, $settings, $languages, $availability, $group_lock, $post_repo, $term_repo );
			$creator    = new Term_Translation_Creation_Service( $types, $translations, $sync, $term_hooks, $assignment_lock );
			$mutations  = new Term_Translation_Mutation_Commands( $types, $translations, $term_repo, $assignments, $term_hooks, $assignment_lock );
			$term_hooks->register_hooks();
			$collisions->register_hooks();

			$pause_on_lock = static function ( string $needle, string $phase ) use ( $wait ): void {
				$paused = false;
				add_filter(
					'query',
					static function ( string $query ) use ( &$paused, $needle, $phase, $wait ): string {
						if ( ! $paused && str_contains( $query, 'GET_LOCK' ) && str_contains( $query, $needle ) ) {
							$paused = true;
							$wait( $phase );
						}
						return $query;
					}
				);
			};

			if ( 'unlink' === $operation['type'] ) {
				add_filter(
					'user_has_cap',
					static function ( array $all_caps, array $req_caps, array $cap_args ) use ( $operation ): array {
						unset( $req_caps );
						if ( isset( $cap_args[2] ) && (int) $operation['denied_term_id'] === (int) $cap_args[2] ) {
							$all_caps['manage_categories'] = false;
						}
						return $all_caps;
					},
					10,
					3
				);
				if ( ! empty( $operation['pause_before_member_lock'] ) ) {
					$pause_on_lock( 'pwmlang-assign-', 'before_member_lock' );
				}
				$result = $mutations->unlink( (int) $operation['term_taxonomy_id'] );
			} elseif ( 'change_language' === $operation['type'] ) {
				$pause_on_lock( 'pwmlang:', 'after_precheck' );
				$result = $mutations->change_language( (int) $operation['term_taxonomy_id'], (string) $operation['language'] );
			} else {
				$wait( 'ready' );
				$result = $creator->create( (int) $operation['term_taxonomy_id'], (string) $operation['language'] );
			}

			if ( $result instanceof WP_Error ) {
				$outcome['error_code'] = $result->get_error_code();
			} else {
				$outcome['success'] = true;
				$outcome['result']  = is_int( $result ) ? $result : $result->translations();
			}
		}

		return $outcome;
	},
	array(),
	'exception',
	true
);
