<?php
/**
 * Operations settings tab and form handler.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Jobs\Job_Controller;

final class Operations_Tab implements Settings_Tab {
	public function __construct( private Operations_Status $operations, private Job_Controller $jobs ) {}
	public function slug(): string {
		return 'operations';
	}
	public function label(): string {
		return __( 'Background Tasks', 'presswow-multilanguage' );
	}
	public function render(): void {
		$this->operations->render();
	}
	public function process( string $action ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$job_id = is_scalar( $_POST['job_id'] ?? null ) ? sanitize_text_field( wp_unslash( (string) $_POST['job_id'] ) ) : '';
		if ( 'cancel_job' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
			$this->jobs->cancel( is_scalar( $_POST['language_code'] ?? null ) ? sanitize_key( wp_unslash( (string) $_POST['language_code'] ) ) : '', $job_id );
		} elseif ( 'retry_job' !== $action || ! $this->operations->retry( $job_id ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( __( 'The requested operation action is invalid.', 'presswow-multilanguage' ) );
		}
	}
}
