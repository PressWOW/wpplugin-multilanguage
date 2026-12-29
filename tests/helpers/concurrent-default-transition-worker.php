<?php
/**
 * Independent production-owned default-language transition worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Default_Language_Transition;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args                                        = pwmlang_worker_argv( array( 11 ) );
[ $ready_file, $trigger_file, $result_file ] = array_slice( $args, 8 );
$worker_database                             = pwmlang_bootstrap_wpdb_worker( $args );

pwmlang_worker_run_json(
	$result_file,
	static function ( array $result ) use ( $worker_database, $ready_file, $trigger_file ): array {
		$transition = new Default_Language_Transition(
			new Option_Registry(),
			$worker_database,
			static function () use ( $ready_file, $trigger_file ): void {
				pwmlang_worker_barrier( $ready_file, $trigger_file, 'ready', 5.0, 'The transition trigger timed out.' );
			}
		);
		$registry   = new Language_Commands(
			new Language_Validator( new Flag_Registry() ),
			new Settings_Repository( $worker_database ),
			new Multilingual_Settings_Validator(),
			array( $transition, 'prepare' )
		);
		$registry->set_default( 'en' );
		$result['ok'] = true;

		return $result;
	}
);
