<?php
/**
 * Background operation status rendering.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Jobs\Language_Delete_Handler;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;

final class Operations_Status {

	public function __construct(
		private Job_Store $jobs,
		private Job_Runner $runner
	) {}

	public function render(): void {
		$jobs = array_reverse( $this->jobs->all() );
		if ( array() === $jobs ) {
			echo '<div class="pwmlang-empty-state"><span class="dashicons dashicons-update" aria-hidden="true"></span><h2>' . esc_html__( 'No background tasks', 'presswow-multilanguage' ) . '</h2><p>' . esc_html__( 'Language changes and content preparation will appear here.', 'presswow-multilanguage' ) . '</p></div>';
			return;
		}
		echo '<div class="pwmlang-table-wrap" tabindex="0" aria-label="' . esc_attr__( 'Background tasks', 'presswow-multilanguage' ) . '"><table class="widefat striped pwmlang-operations" aria-live="polite"><thead><tr><th scope="col">' . esc_html__( 'Task', 'presswow-multilanguage' ) . '</th><th scope="col">' . esc_html__( 'Status', 'presswow-multilanguage' ) . '</th><th scope="col">' . esc_html__( 'Progress', 'presswow-multilanguage' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'presswow-multilanguage' ) . '</th></tr></thead><tbody>';
		foreach ( $jobs as $job ) {
			$this->render_job( $job );
		}
		echo '</tbody></table></div>';
	}

	public function retry( string $job_id ): bool {
		$job = $this->jobs->get( $job_id );
		if ( null === $job || 'failed' !== $job->status() ) {
			return false;
		}
		$retry = $job->retry();
		if ( ! $this->jobs->replace_if_matches( $job, $retry ) ) {
			return false;
		}
		$this->runner->schedule();

		return true;
	}

	private function render_job( Job $job ): void {
		$state     = $job->to_array();
		$processed = (int) $state['processed'];
		printf(
			'<tr data-pwmlang-job-id="%1$s"><th scope="row">%2$s</th><td data-colname="%3$s"><span class="pwmlang-status pwmlang-status--%4$s">%5$s</span></td><td data-colname="%6$s">%7$s</td><td data-colname="%8$s"><div class="pwmlang-row-actions">',
			esc_attr( $job->id() ),
			esc_html( $this->job_label( $job ) ),
			esc_attr__( 'Status', 'presswow-multilanguage' ),
			esc_attr( sanitize_html_class( (string) $state['status'] ) ),
			esc_html( $this->status_label( (string) $state['status'] ) ),
			esc_attr__( 'Progress', 'presswow-multilanguage' ),
			/* translators: %d: Number of processed items. */
				esc_html( sprintf( _n( '%d item', '%d items', $processed, 'presswow-multilanguage' ), $processed ) ),
			esc_attr__( 'Actions', 'presswow-multilanguage' )
		);
		$has_action = false;
		if ( 'failed' === $state['status'] ) {
			$this->render_action_form( $job, 'retry_job', __( 'Retry', 'presswow-multilanguage' ) );
			$has_action = true;
		}
		$payload = $job->payload();
		$code    = (string) ( $payload['old_code'] ?? $payload['language'] ?? '' );
		if (
			'' !== $code
			&& $this->can_cancel( $job )
		) {
			$this->render_action_form( $job, 'cancel_job', __( 'Cancel', 'presswow-multilanguage' ), $code );
			$has_action = true;
		}
		if ( ! $has_action ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No actions available', 'presswow-multilanguage' ) . '</span>';
		}
		echo '</div></td></tr>';
	}

	private function job_label( Job $job ): string {
		$payload = $job->payload();

		return match ( $job->type() ) {
			/* translators: 1: Previous language code. 2: New language code. */
			'language-code-change' => sprintf( __( 'Change language code from %1$s to %2$s', 'presswow-multilanguage' ), strtoupper( (string) ( $payload['old_code'] ?? '' ) ), strtoupper( (string) ( $payload['new_code'] ?? '' ) ) ),
			/* translators: %s: Language code. */
			'language-delete' => sprintf( __( 'Remove %s', 'presswow-multilanguage' ), strtoupper( (string) ( $payload['language'] ?? '' ) ) ),
			'type-backfill' => __( 'Prepare existing content', 'presswow-multilanguage' ),
			'attachment-backfill' => __( 'Prepare media translations', 'presswow-multilanguage' ),
			/* translators: %s: Language code. */
			'new-language-attachment' => sprintf( __( 'Prepare media for %s', 'presswow-multilanguage' ), strtoupper( (string) ( $payload['language'] ?? '' ) ) ),
			'attachment-reference-backfill' => __( 'Index shared media files', 'presswow-multilanguage' ),
			default => __( 'Background maintenance', 'presswow-multilanguage' ),
		};
	}

	private function status_label( string $status ): string {
		return match ( $status ) {
			'pending' => __( 'Waiting', 'presswow-multilanguage' ),
			'running' => __( 'In progress', 'presswow-multilanguage' ),
			'complete' => __( 'Complete', 'presswow-multilanguage' ),
			'failed' => __( 'Failed', 'presswow-multilanguage' ),
			'cancelling' => __( 'Cancelling', 'presswow-multilanguage' ),
			'cancelled' => __( 'Cancelled', 'presswow-multilanguage' ),
			default => __( 'Waiting', 'presswow-multilanguage' ),
		};
	}

	private function render_action_form( Job $job, string $action, string $label, string $language_code = '' ): void {
		$accessible_label = sprintf(
			/* translators: 1: Action label. 2: Background operation type. */
			__( '%1$s %2$s operation', 'presswow-multilanguage' ),
			$label,
			str_replace( '-', ' ', $job->type() )
		);
		printf(
			'<form class="pwmlang-operations__action" method="post" action="%1$s"><input type="hidden" name="action" value="pwmlang_save_settings"><input type="hidden" name="tab" value="operations"><input type="hidden" name="job_id" value="%2$s"><input type="hidden" name="language_code" value="%3$s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $job->id() ),
			esc_attr( $language_code )
		);
		wp_nonce_field( Settings_Page::NONCE_ACTION );
		printf(
			'<button class="button-link" type="submit" name="pwmlang_action" value="%1$s" aria-label="%2$s">%3$s</button></form>',
			esc_attr( $action ),
			esc_attr( $accessible_label ),
			esc_html( $label )
		);
	}

	private function can_cancel( Job $job ): bool {
		if ( 'complete' === $job->status() ) {
			return false;
		}
		if ( 'language-code-change' === $job->type() ) {
			return true;
		}
		if ( 'language-delete' !== $job->type() || 0 !== $job->processed() ) {
			return false;
		}
		$payload = $job->payload();

		return Language_Delete_Handler::FIRST_PHASE === (int) ( $payload['phase'] ?? Language_Delete_Handler::FIRST_PHASE )
		&& 0 === (int) ( $payload['phase_cursor'] ?? 0 );
	}
}
