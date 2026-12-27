<?php
/**
 * Bounded attachment physical-reference index backfill.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use Throwable;
use wpdb;

/**
 * Completes the durable exact-path index before deletion may rely on it.
 */
final class Attachment_Reference_Backfill_Handler implements Hookable {

	private wpdb $wpdb;

	public function __construct(
		private Attachment_Reference_Index $index,
		private Job_Store $jobs,
		wpdb $database
	) {
		$this->wpdb = $database;
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'ensure_scheduled' ), 103 );
	}

	public function ensure_scheduled(): void {
		if ( Attachment_Reference_Index::VERSION === get_option( Attachment_Reference_Index::VERSION_OPTION ) ) {
			return;
		}
		try {
			$this->jobs->save_batch(
				array(
					Job::create(
						'attachment-reference-backfill',
						array(
							'index_version'    => Attachment_Reference_Index::VERSION,
							'index_generation' => $this->index->generation(),
						)
					),
				),
				array( 'attachment-reference-backfill' => 'index_version' )
			);
			if ( ! wp_next_scheduled( Job_Runner::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 1, Job_Runner::CRON_HOOK );
			}
		} catch ( Throwable $error ) {
			// The next init retries after bounded job-store contention or capacity pressure.
			unset( $error );
		}
	}

	public function process( Job $job, int $batch_size ): Job {
		if ( Attachment_Reference_Index::VERSION !== (string) ( $job->payload()['index_version'] ?? '' ) ) {
			throw new \RuntimeException( 'The attachment reference backfill payload is invalid.' );
		}
		$generation = filter_var( $job->payload()['index_generation'] ?? null, FILTER_VALIDATE_INT );
		if ( false === $generation || 0 > $generation ) {
			throw new \RuntimeException( 'The attachment reference backfill generation is invalid.' );
		}

		$query = $this->wpdb->prepare(
			'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d',
			$this->wpdb->posts,
			'attachment',
			$job->cursor(),
			max( 1, min( 500, $batch_size ) )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$ids = array_map( 'intval', $this->wpdb->get_col( $query ) );
		if ( array() === $ids ) {
			if ( 0 === (int) $job->to_array()['failed'] ) {
				$this->index->complete_generation( $generation );
			}

			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		$succeeded = 0;
		$failed    = array();
		foreach ( $ids as $id ) {
			if ( $this->index->index_attachment( $id ) ) {
				++$succeeded;
			} else {
				$failed[] = $id;
			}
		}

		return $job->advance( max( $ids ), $succeeded, $failed, false, count( $ids ) );
	}
}
