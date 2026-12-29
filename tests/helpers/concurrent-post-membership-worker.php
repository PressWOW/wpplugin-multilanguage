<?php
/**
 * Independent post-membership mutation worker.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;

require_once __DIR__ . '/support/wpdb-worker-bootstrap.php';

$args = pwmlang_worker_argv( array( 16 ) );
[ $worker_mode, $worker_post_id, $group_id, $language, $ready_file, $result_file ] = array_slice( $args, 8, 6 );

pwmlang_worker_run_json(
	$result_file,
	static function ( array $outcome ) use ( $args, $worker_mode, $worker_post_id, $group_id, $language, $ready_file ): array {
		$database           = pwmlang_bootstrap_wpdb_worker( $args );
		[ , , $repository ] = pwmlang_worker_repos( $database );
		pwmlang_worker_write_file( $ready_file, 'ready' );
		$outcome['result'] = match ( $worker_mode ) {
			'remove'          => array() !== $repository->remove_member_with_outcome( (int) $worker_post_id )->unlinked,
			'change'          => null !== $repository->change_language( (int) $worker_post_id, $language )->language_change,
			'replace'         => null !== $repository->replace_member( $group_id, (int) $worker_post_id, $language )->current,
			'barrier_replace' => ( new Language_Mutation_Barrier( $database ) )->run(
				static fn(): bool => null !== $repository->replace_member( $group_id, (int) $worker_post_id, $language )->current
			),
			default           => throw new RuntimeException( 'Unknown membership worker mode.' ),
		};

		return $outcome;
	}
);
