<?php
/**
 * Background operation settings form actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Jobs\Job_Controller;

final class Operations_Actions implements Tab_Action_Handler {

	public function __construct(
		private Operations_Status $operations,
		private Job_Controller $jobs
	) {}

	public function process( string $action ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$raw_job_id = $_POST['job_id'] ?? '';
		$job_id     = is_scalar( $raw_job_id ) ? sanitize_text_field( wp_unslash( (string) $raw_job_id ) ) : '';
		if ( 'retry_job' === $action && $this->operations->retry( $job_id ) ) {
			return;
		}
		if ( 'cancel_job' === $action ) {
			$raw_language = $_POST['language_code'] ?? '';
			$language     = is_scalar( $raw_language ) ? sanitize_key( wp_unslash( (string) $raw_language ) ) : '';
			$this->jobs->cancel(
				$language,
				$job_id
			);
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		throw new DomainException( esc_html__( 'The requested operation action is invalid.', 'presswow-multilanguage' ) );
	}
}
