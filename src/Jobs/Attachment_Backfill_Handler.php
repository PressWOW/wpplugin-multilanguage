<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Languages\{Language_Catalog, Language_Validator};
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use RuntimeException;
use Throwable;
use wpdb;

final class Attachment_Backfill_Handler implements Job_Handler {

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Attachment_Translator $translator, private wpdb $database ) {}

	public function process( Job $job, int $batch_size ): Job {
		$language = (string) ( $job->payload()['language'] ?? '' );
		if ( '*' !== $language && ! Language_Validator::is_valid_code( $language ) ) {
			throw new RuntimeException( 'The attachment backfill payload is invalid.' );
		}
		if ( ! $this->types->is_linked_post_type( 'attachment' ) || ( '*' !== $language && true !== $this->languages->get( $language )?->active ) ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}
		$wpdb = $this->database;
		$ids  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d', $wpdb->posts, 'attachment', $job->cursor(), max( 1, min( 500, $batch_size ) ) ) ) );
		if ( array() === $ids ) {
			return $job->advance( $job->cursor(), 0, array(), true, 0 );
		}

		$succeeded = 0;
		$failed    = array();
		$required  = '*' === $language ? array_keys( $this->languages->all( true ) ) : array( $language );
		$targets   = '*' === $language ? null : array( $language );
		foreach ( $ids as $id ) {
			try {
				if ( ! $this->translator->should_translate( $id ) ) {
					++$succeeded;
				} elseif ( '' === (string) get_attached_file( $id, true ) || array() !== array_diff( $required, array_keys( $this->translator->ensure_translations( $id, $targets, true ) ) ) ) {
					$failed[] = $id;
				} else {
					++$succeeded;
				}
			} catch ( Throwable ) {
				$failed[] = $id;
			}
		}
		return $job->advance( max( $ids ), $succeeded, $failed, count( $ids ) < $batch_size, count( $ids ) );
	}
}
