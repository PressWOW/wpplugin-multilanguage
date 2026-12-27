<?php
/**
 * Attachment language persistence.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use RuntimeException;
use wpdb;

/** Owns direct attachment-language reads and guarded writes. */
final class Attachment_Language_Store {

	public function __construct(
		private wpdb $database,
		private Language_Availability $availability,
		private Language_Mutation_Barrier $barrier
	) {}

	public function read( int $attachment_id ): string {
		$query = $this->database->prepare(
			'SELECT language FROM %i WHERE ID = %d',
			$this->database->posts,
			$attachment_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$value = $this->database->get_var( $query );

		return is_string( $value ) ? $value : '';
	}

	public function write( int $attachment_id, string $language ): void {
		$this->barrier->run(
			function () use ( $attachment_id, $language ): void {
				$canonical = $this->availability->canonical_code( $language );
				if ( $canonical !== $language || ! $this->availability->accepts_content_writes( $language ) ) {
					throw new RuntimeException( 'The attachment language became unavailable.' );
				}
				$query = $this->database->prepare(
					'UPDATE %i SET language = %s WHERE ID = %d',
					$this->database->posts,
					$language,
					$attachment_id
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				if ( false === $this->database->query( $query ) ) {
					throw new RuntimeException( 'The attachment language could not be persisted.' );
				}
			}
		);
		clean_post_cache( $attachment_id );
	}
}
