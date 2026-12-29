<?php
/**
 * Independent type-enablement serialization worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args        = pwmlang_worker_argv( array( 10, 12, 13 ) );
$argc        = count( $args );
$database    = pwmlang_bootstrap_wpdb_worker( $args );
$result_file = $args[ $argc - 1 ];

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
	return taxonomy_exists( $taxonomy ) ? (object) array(
		'name'    => $taxonomy,
		'show_ui' => true,
	) : false;
}

pwmlang_worker_run_json(
	$result_file,
	static function ( array $result ) use ( $args, $argc, $database ): array {
		[ $settings, $languages, , $modes, $post_types, $taxonomies ] = pwmlang_worker_language_services( $database );
		$store        = new Job_Store( $database );
		$coordination = new Backfill_Coordination_Repository( $settings, $store, new Multilingual_Settings_Validator() );
		$backfills    = new Linked_Backfill_Coordinator(
			$modes,
			$coordination,
			$store,
			static fn(): ?string => $languages->default()?->code,
			static fn(): array => array_keys( $languages->all( true ) )
		);
		$kind         = 10 === $argc ? 'post' : $args[8];
		$worker_type  = 10 === $argc ? 'post' : $args[9];
		$ready_file   = 10 === $argc ? $args[8] : $args[10];
		$object_type  = 'post' === $kind ? Linked_Object_Type::post_type( $worker_type ) : Linked_Object_Type::taxonomy( $worker_type );

		if ( 13 !== $argc ) {
			$activator        = new Linked_Mode_Transitioner(
				$modes,
				$post_types,
				$taxonomies,
				$database,
				$backfills,
				static function () use ( $ready_file, $database ): void {
					pwmlang_worker_write_file( $ready_file, (string) pwmlang_worker_mysql_conn_id( $database ) );
					usleep( 500000 );
				}
			);
			$result['job_id'] = $activator->activate( $object_type );
		} else {
			$activator = new Linked_Mode_Transitioner( $modes, $post_types, $taxonomies, $database, $backfills );
			pwmlang_worker_barrier( $ready_file, $args[11], 'ready', 5.0, 'The cross-request trigger timed out.' );
			$activator->leave( $object_type, null );
			$unrelated = Job::create( 'test-unrelated', array( 'kind' => $kind ), 'cross-request-' . $kind );
			$store->save( $unrelated );
			$result['unrelated_job_id'] = $unrelated->id();
		}

		return $result;
	}
);
