<?php
/**
 * Attachment reference-index data initialization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use wpdb;

/** Establishes the empty-site index baseline before bounded backfill scheduling. */
final class Attachment_Reference_Index_Initializer implements Hookable {

	private ?Closure $before_complete;

	public function __construct(
		private wpdb $wpdb,
		private Attachment_Reference_Index $index,
		?callable $before_complete = null
	) {
		$this->before_complete = null === $before_complete ? null : Closure::fromCallable( $before_complete );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'initialize' ), 2 );
	}

	public function initialize(): void {
		if ( Attachment_Reference_Index::VERSION === get_option( Attachment_Reference_Index::VERSION_OPTION ) ) {
			return;
		}
		$generation = $this->index->generation();
		$query      = $this->wpdb->prepare(
			'SELECT ID FROM %i WHERE post_type = %s LIMIT 1',
			$this->wpdb->posts,
			'attachment'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$attachment_id = (int) $this->wpdb->get_var( $query );
		if ( 0 === $attachment_id ) {
			if ( null !== $this->before_complete ) {
				( $this->before_complete )();
			}
			$this->index->complete_generation( $generation );

			return;
		}

		delete_option( Attachment_Reference_Index::VERSION_OPTION );
	}
}
