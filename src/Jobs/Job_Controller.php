<?php
/**
 * Language-operation job coordination.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Settings_Updater;
use Throwable;
use wpdb;

/**
 * Stages one registry mutation and one recoverable job as a single workflow.
 */
final class Job_Controller implements Hookable {

	public function __construct(
		private Language_Commands $language_commands,
		private Language_Mutation_Commands $language_mutations,
		private Language_Settings_Updater $language_settings,
		private Job_Store $jobs,
		private Job_Runner $job_runner,
		private New_Language_Attachment_Scheduler $attachment_scheduler,
		private wpdb $wpdb
	) {}

	public function register_hooks(): void {
		$this->recover_staged_operations();
	}

	public function change_code( string $old_code, string $new_code ): string {
		$job = Job::create(
			'language-code-change',
			array(
				'old_code'     => $old_code,
				'new_code'     => $new_code,
				'direction'    => 'forward',
				'phase'        => 0,
				'phase_cursor' => 0,
			),
			'language-code-' . $old_code . '-' . $new_code . '-' . wp_generate_uuid4()
		);
		$this->jobs->assert_can_save( array( $job ) );
		$this->language_mutations->plan_code_change(
			$old_code,
			$new_code,
			$job->id(),
			fn(): null => $this->persist_job_batch( array( $job ) )
		);
		$this->schedule();

		return $job->id();
	}

	public function delete_language( string $code, string $replacement ): string {
		$job = Job::create(
			'language-delete',
			array(
				'language'     => $code,
				'replacement'  => $replacement,
				'phase'        => Language_Delete_Handler::FIRST_PHASE,
				'phase_cursor' => 0,
			),
			'language-delete-' . $code . '-' . wp_generate_uuid4()
		);
		$this->jobs->assert_can_save( array( $job ) );
		$this->language_mutations->plan_delete(
			$code,
			$replacement,
			$job->id(),
			fn(): null => $this->persist_job_batch( array( $job ) )
		);
		$this->schedule();

		return $job->id();
	}

	/**
	 * Add one language and reserve required attachment work in the same commit.
	 *
	 * @param array<string, mixed> $data Validated by the registry.
	 */
	public function add_language( array $data ): Language {
		$language = $this->attachment_scheduler->without_observation(
			fn(): Language => $this->language_commands->add(
				$data,
				function ( Language $candidate ): void {
					if ( $candidate->active && $this->attachment_scheduler->schedules_linked_attachments() ) {
						$this->attachment_scheduler->reserve( $candidate->code );
					}
				}
			)
		);
		if ( $language->active && $this->attachment_scheduler->schedules_linked_attachments() ) {
			$this->schedule();
		}

		return $language;
	}

	/**
	 * Change active state while atomically reserving reactivation work.
	 */
	public function activate_language( string $code, bool $active ): void {
		if ( ! $active || ! $this->attachment_scheduler->schedules_linked_attachments() ) {
			$this->language_commands->activate( $code, $active );
			return;
		}

		$this->attachment_scheduler->without_observation(
			fn() => $this->language_commands->activate(
				$code,
				$active,
				function () use ( $code ): void {
					$this->attachment_scheduler->reserve( $code );
				}
			)
		);
		$this->schedule();
	}

	/**
	 * Commit a complete language settings form and all code-change jobs together.
	 *
	 * @param array<string, array<string, mixed>> $records      Metadata keyed by current code.
	 * @param array<int, string>                  $order        Complete ordered current codes.
	 * @param array<int, string>                  $active       Active current codes.
	 * @param string                              $default_code Active default code.
	 * @param array<string, string>               $code_changes Target code keyed by current code.
	 * @param string                              $submitted_snapshot Snapshot token rendered with the form.
	 */
	public function apply_language_settings(
		array $records,
		array $order,
		array $active,
		string $default_code,
		array $code_changes,
		string $submitted_snapshot
	): void {
		$jobs  = array();
		$plans = array();
		foreach ( $code_changes as $code => $target ) {
			$job            = Job::create(
				'language-code-change',
				array(
					'old_code'     => $code,
					'new_code'     => $target,
					'direction'    => 'forward',
					'phase'        => 0,
					'phase_cursor' => 0,
				),
				'language-code-' . $code . '-' . $target . '-' . wp_generate_uuid4()
			);
			$jobs[]         = $job;
			$plans[ $code ] = array(
				'target_code' => $target,
				'job_id'      => $job->id(),
			);
		}
		$attachment_jobs = $this->attachment_scheduler->jobs_for_newly_active( $active );
		$jobs            = array_merge( $jobs, $attachment_jobs );
		$unique_payload  = array() === $attachment_jobs
		? array()
		: array( 'new-language-attachment' => 'language' );
		$this->jobs->assert_can_save( $jobs, $unique_payload );
		$this->attachment_scheduler->without_observation(
			fn() => $this->language_commands->commit_language_settings(
				fn( array $settings ): array => $this->language_settings->build_candidate(
					$settings,
					$records,
					$order,
					$active,
					$default_code,
					$plans
				),
				$plans,
				$submitted_snapshot,
				array() === $jobs ? null : fn(): null => $this->persist_job_batch( $jobs, $unique_payload )
			)
		);
		if ( array() !== $jobs ) {
			$this->schedule();
		}
	}

	public function cancel( string $code, string $job_id ): void {
		$lease = Option_Lease::acquire( Job_Runner::lock_name( $job_id ), Job_Runner::LOCK_TTL, $this->wpdb );
		if ( null === $lease ) {
			throw new DomainException( 'The language operation is currently running. Try cancellation again.' );
		}
		try {
			$job      = $this->jobs->get( $job_id );
			$mutation = $this->language_mutations->mutation( $code );
			if (
				null === $job
				|| ! is_array( $mutation )
				|| (string) ( $mutation['job_id'] ?? '' ) !== $job_id
				|| ! in_array( $job->type(), array( 'language-code-change', 'language-delete' ), true )
				|| ! in_array( $code, array( $job->payload()['old_code'] ?? null, $job->payload()['language'] ?? null ), true )
			) {
				throw new DomainException( 'The staged language job does not match the requested cancellation.' );
			}
			if (
				'language-delete' === $job->type()
				&& (
					0 < $job->processed()
					|| Language_Delete_Handler::FIRST_PHASE !== (int) ( $job->payload()['phase'] ?? Language_Delete_Handler::FIRST_PHASE )
					|| 0 < (int) ( $job->payload()['phase_cursor'] ?? 0 )
				)
			) {
				throw new DomainException( 'A language deletion cannot be cancelled after reassignment has started.' );
			}
			$this->language_mutations->cancel( $code );
			if ( $job->is_terminal() ) {
				$this->jobs->replace_if_matches( $job, $job->retry() );
			}
		} finally {
			$lease->release();
		}
		$this->schedule();
	}

	public function backfill_new_language_attachments( string $language ): string {
		return $this->attachment_scheduler->schedule( $language );
	}

	private function schedule(): void {
		$this->job_runner->schedule();
	}

	/**
	 * @param array<int, Job>       $jobs           Jobs to persist.
	 * @param array<string, string> $unique_payload Payload key keyed by job type.
	 */
	private function persist_job_batch( array $jobs, array $unique_payload = array() ): null {
		$this->jobs->save_batch( $jobs, $unique_payload );

		return null;
	}

	/**
	 * Recreate work reserved in the registry if a request died before job persistence.
	 */
	public function recover_staged_operations(): void {
		foreach ( $this->language_mutations->mutations() as $code => $mutation ) {
			$job_id = (string) ( $mutation['job_id'] ?? '' );
			if ( '' === $job_id || null !== $this->jobs->get( $job_id ) ) {
				continue;
			}
			if ( isset( $mutation['target_code'] ) ) {
				$job = Job::create(
					'language-code-change',
					array(
						'old_code'     => (string) $code,
						'new_code'     => (string) $mutation['target_code'],
						'direction'    => 'forward',
						'phase'        => 0,
						'phase_cursor' => 0,
					),
					$job_id
				);
			} elseif ( isset( $mutation['replacement_code'] ) ) {
				$job = Job::create(
					'language-delete',
					array(
						'language'     => (string) $code,
						'replacement'  => (string) $mutation['replacement_code'],
						'phase'        => Language_Delete_Handler::FIRST_PHASE,
						'phase_cursor' => 0,
					),
					$job_id
				);
			} else {
				continue;
			}
			try {
				$this->jobs->save( $job );
			} catch ( Throwable ) {
				// A full or temporarily unavailable store must not break bootstrap.
				continue;
			}
		}
	}
}
