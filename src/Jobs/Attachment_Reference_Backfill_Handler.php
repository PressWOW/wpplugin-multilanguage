<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use RuntimeException;
use Throwable;
use wpdb;

final class Attachment_Reference_Backfill_Handler implements Hookable, Job_Handler {

	public function __construct( private Attachment_Reference_Index $index, private Job_Store $jobs, private wpdb $database, private ?Content_Mode_Registry $modes = null, private ?Job_Runner $runner = null ) {}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'ensure_scheduled' ), 103 );
	}

	public function ensure_scheduled(): void {
		if ( false === $this->modes?->is_linked_post_type( 'attachment' ) || Attachment_Reference_Index::VERSION === get_option( Attachment_Reference_Index::VERSION_OPTION ) ) {
			return;
		}
		try {
			$payload = array(
				'index_version'    => Attachment_Reference_Index::VERSION,
				'index_generation' => $this->index->generation(),
			);
			$this->jobs->save_batch( array( Job::create( 'attachment-reference-backfill', $payload ) ), array( 'attachment-reference-backfill' => 'index_version' ) );
			( $this->runner ?? new Job_Runner( $this->jobs, $this->database ) )->schedule();
		} catch ( Throwable ) {
			return;
		}
	}

	public function process( Job $job, int $batch_size ): Job {
		if ( Attachment_Reference_Index::VERSION !== (string) ( $job->payload()['index_version'] ?? '' ) ) {
			throw new RuntimeException( 'The attachment reference backfill payload is invalid.' );
		}
		$generation = filter_var( $job->payload()['index_generation'] ?? null, FILTER_VALIDATE_INT );
		if ( false === $generation || 0 > $generation ) {
			throw new RuntimeException( 'The attachment reference backfill generation is invalid.' );
		}
		if ( false === $this->modes?->is_linked_post_type( 'attachment' ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		$wpdb = $this->database;
		$ids  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d', $wpdb->posts, 'attachment', $job->cursor(), max( 1, min( 500, $batch_size ) ) ) ) );
		if ( array() === $ids ) {
			if ( 0 === $job->failed() ) {
				$this->index->complete_generation( $generation );
			}
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		$failed = array_values( array_filter( $ids, fn( int $id ): bool => ! $this->index->index_attachment( $id ) ) );
		return $job->advance( max( $ids ), count( $ids ) - count( $failed ), $failed, false, count( $ids ) );
	}
}
