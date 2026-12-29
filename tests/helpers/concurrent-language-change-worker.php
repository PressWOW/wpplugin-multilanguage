<?php
/**
 * Bounded second-connection worker for group-slot serialization tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;

require_once __DIR__ . '/support/locked-group-worker.php';

pwmlang_run_locked_group_worker(
	pwmlang_worker_argv( array( 13 ) ),
	array( 'changed' => false ),
	static function ( wpdb $database, Post_Translation_Repository|Term_Translation_Repository $repository, string $object_type, int $object_id, string $language, array $outcome ): array {
		unset( $database, $object_type );
		$repository->change_language( $object_id, $language );
		$outcome['changed'] = true;

		return $outcome;
	}
);
