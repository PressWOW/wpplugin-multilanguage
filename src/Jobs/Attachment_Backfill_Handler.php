<?php
/**
 * Bounded attachment-member backfill.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use Throwable;
use wpdb;

/**
 * Schedules and processes idempotent missing attachment translations.
 */
final class Attachment_Backfill_Handler {

	private wpdb $wpdb;

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Attachment_Translator $translator,
		private Job_Store $jobs,
		wpdb $database
	) {
		$this->wpdb = $database;
	}

	/**
	 * Persist one bounded, retryable backfill.
	 */
	public function enqueue( string $language = '*' ): string {
		if ( '*' !== $language && 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			throw new \DomainException( 'The attachment backfill language is invalid.' );
		}
		$job = Job::create(
			'attachment-backfill',
			array( 'language' => $language ),
			'attachment-backfill-' . ( '*' === $language ? 'all' : $language ) . '-' . wp_generate_uuid4()
		);
		$this->jobs->save( $job );
		if ( ! wp_next_scheduled( Job_Runner::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 1, Job_Runner::CRON_HOOK );
		}

		return $job->id();
	}

	/**
	 * Process one keyset-paginated batch.
	 */
	public function process( Job $job, int $batch_size ): Job {
		$language = (string) ( $job->payload()['language'] ?? '' );
		if ( '*' !== $language && 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			throw new \RuntimeException( 'The attachment backfill payload is invalid.' );
		}
		if ( ! $this->types->is_linked_post_type( 'attachment' ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		if ( '*' !== $language ) {
			$record = $this->languages->get( $language );
			if ( null === $record || ! $record->active ) {
				return $job->advance( $job->cursor(), 0, array(), true, 0 );
			}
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
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		$succeeded = 0;
		$failed    = array();
		foreach ( $ids as $id ) {
			try {
				if ( ! $this->translator->should_translate( $id ) ) {
					++$succeeded;
					continue;
				}
				if ( '' === (string) get_attached_file( $id, true ) ) {
					$failed[] = $id;
					continue;
				}
				$required = '*' === $language
				? array_keys( $this->languages->all( true ) )
				: array( $language );
				$members  = $this->translator->ensure_translations(
					$id,
					'*' === $language ? null : array( $language ),
					true
				);
				if ( array() !== array_diff( $required, array_keys( $members ) ) ) {
					$failed[] = $id;
					continue;
				}
				++$succeeded;
			} catch ( Throwable ) {
				$failed[] = $id;
			}
		}

		return $job->advance( max( $ids ), $succeeded, $failed, count( $ids ) < $batch_size, count( $ids ) );
	}
}
