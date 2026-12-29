<?php
/**
 * Full WordPress worker for concurrent post-language changer tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Content\Post_Language_Change_Exception;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Integration\Post_Language_Change_Error_Mapper;

require_once __DIR__ . '/support/worker-barrier.php';

$args        = pwmlang_worker_argv( array( 14, 16 ) );
$worker_mode = 16 === count( $args ) ? $args[14] : 'change';
$call_file   = 16 === count( $args ) ? $args[15] : '';
[ $user_id, $worker_post_id, $language, $hold, $ready_file, $result_file ] = array_slice( $args, 8, 6 );

$pwmlang_wp_worker = array(
	'args'              => $args,
	'load_test_factory' => true,
);
require __DIR__ . '/support/wp-worker-bootstrap.php';

$outcome = array();

try {
	wp_set_current_user( (int) $user_id );
	[ , $languages, $availability, $types ] = pwmlang_worker_language_services( $GLOBALS['wpdb'] );
	$checkpoint                             = static function ( string $name ) use ( $hold, $ready_file ): void {
		if ( '1' === $hold && 'membership_language_updated' === $name ) {
			pwmlang_worker_write_file( $ready_file, 'pending-written' );
			usleep( 800000 );
		}
	};
	[ , $versions, $repository ]            = pwmlang_worker_repos( $GLOBALS['wpdb'], $checkpoint );
	$translations                           = Translation_Service_Test_Factory::posts( $repository, $languages, $availability, $versions, $GLOBALS['wpdb'] );
	$remapper                               = static function () use ( $worker_mode, $hold, $ready_file, $call_file ): void {
		if ( 'retry' !== $worker_mode ) {
			throw new RuntimeException( 'leave remapping pending' );
		}
		pwmlang_worker_write_file( $call_file, getmypid() . PHP_EOL, FILE_APPEND | LOCK_EX );
		if ( '1' === $hold ) {
			pwmlang_worker_write_file( $ready_file, 'remapping' );
			usleep( 800000 );
		}
	};
	$remapper_contract                      = new class( $remapper ) implements Post_Language_Remapper {
		private Closure $callback;

		public function __construct( callable $callback ) {
			$this->callback = Closure::fromCallable( $callback );
		}

		public function remap_post( int $changed_post_id, string $old_language, string $new_language ): void {
			( $this->callback )( $changed_post_id, $old_language, $new_language );
		}
	};
	$runner                                 = new Pending_Remapping_Runner( $translations, new Pending_Remapping_Migrator( $GLOBALS['wpdb'] ), $types, $GLOBALS['wpdb'], $remapper_contract );
	$changer                                = new Post_Language_Changer( $translations, $runner, $types );
	$result                                 = 'retry' === $worker_mode ? $runner->retry( (int) $worker_post_id ) : $changer->change( (int) $worker_post_id, $language );

	$outcome['old_language']       = $result->old_language();
	$outcome['new_language']       = $result->new_language();
	$outcome['remapping_complete'] = $result->remapping_complete();
} catch ( Post_Language_Change_Exception $error ) {
	$mapped                = Post_Language_Change_Error_Mapper::map( $error );
	$outcome['error_code'] = $mapped->get_error_code();
	$outcome['status']     = $mapped->get_error_data()['status'] ?? null;
} catch ( Throwable $error ) {
	$outcome['exception'] = pwmlang_worker_error( $error );
}

pwmlang_worker_write_json( $result_file, $outcome );
