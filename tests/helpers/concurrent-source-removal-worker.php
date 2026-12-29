<?php
/**
 * Bounded second-connection worker for source-anchor removal races.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;

require_once __DIR__ . '/support/locked-group-worker.php';

pwmlang_run_locked_group_worker(
	pwmlang_worker_argv( array( 13 ) ),
	array( 'removed' => false ),
	static function ( wpdb $database, Post_Translation_Repository|Term_Translation_Repository $repository, string $object_type, int $object_id, string $delete_core, array $outcome ): array {
		$outcome['removed'] = array() !== $repository->remove_member_with_outcome( $object_id )->unlinked;
		if ( '1' === $delete_core ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolated race worker simulates core row deletion.
			$database->delete(
				'post' === $object_type ? $database->posts : $database->term_taxonomy,
				array( ( 'post' === $object_type ? 'ID' : 'term_taxonomy_id' ) => $object_id )
			);
		}

		return $outcome;
	}
);
