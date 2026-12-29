<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\{Language, Language_Commands, Language_Mutation_Commands};
use Throwable;
use wpdb;

final class Job_Controller implements Hookable {

	public function __construct( private Language_Commands $language_commands, private Language_Mutation_Commands $language_mutations, private Job_Store $jobs, private Job_Runner $job_runner, private New_Language_Attachment_Scheduler $attachment_scheduler, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		$this->recover_staged_operations();
	}
	public function change_code( string $old_code, string $new_code ): string {
		return $this->stage_job( $this->code_change_job( $old_code, $new_code ), fn( string $job_id, callable $save ) => $this->language_mutations->plan_code_change( $old_code, $new_code, $job_id, $save ) );
	}
	public function delete_language( string $code, string $replacement ): string {
		return $this->stage_job( $this->delete_job( $code, $replacement ), fn( string $job_id, callable $save ) => $this->language_mutations->plan_delete( $code, $replacement, $job_id, $save ) );
	}
	/** @param array<string, mixed> $data */
	public function add_language( array $data ): Language {
		$linked   = $this->attachment_scheduler->schedules_linked_attachments();
		$language = $this->attachment_scheduler->without_observation( fn(): Language => $this->language_commands->add( $data, fn( Language $c ) => ( $c->active && $linked ) ? $this->attachment_scheduler->reserve( $c->code ) : null ) );
		if ( $language->active && $linked ) {
			$this->job_runner->schedule();
		}
		return $language;
	}
	public function activate_language( string $code, bool $active ): void {
		if ( ! $active || ! $this->attachment_scheduler->schedules_linked_attachments() ) {
			$this->language_commands->activate( $code, $active );
			return;
		}
		$this->attachment_scheduler->without_observation( fn() => $this->language_commands->activate( $code, $active, fn() => $this->attachment_scheduler->reserve( $code ) ) );
		$this->job_runner->schedule();
	}

	public function cancel( string $code, string $job_id ): void {
		$lease = Option_Lease::acquire( Job_Runner::lock_name( $job_id ), Job_Runner::LOCK_TTL, $this->wpdb ) ?? throw new DomainException( 'The language operation is currently running. Try cancellation again.' );
		try {
			$job      = $this->jobs->get( $job_id );
			$mutation = $this->language_mutations->mutation( $code );
			if ( null === $job || ! is_array( $mutation ) || (string) ( $mutation['job_id'] ?? '' ) !== $job_id || ! in_array( $job->type(), array( 'language-code-change', 'language-delete' ), true ) || ! in_array( $code, array( $job->payload()['old_code'] ?? null, $job->payload()['language'] ?? null ), true ) ) {
				throw new DomainException( 'The staged language job does not match the requested cancellation.' );
			}
			if ( 'language-delete' === $job->type() && ( 0 < $job->processed() || Language_Delete_Handler::FIRST_PHASE !== (int) ( $job->payload()['phase'] ?? Language_Delete_Handler::FIRST_PHASE ) || 0 < (int) ( $job->payload()['phase_cursor'] ?? 0 ) ) ) {
				throw new DomainException( 'A language deletion cannot be cancelled after reassignment has started.' );
			}
			$this->language_mutations->cancel( $code );
			if ( $job->is_terminal() ) {
				$this->jobs->replace_if_matches( $job, $job->retry() );
			}
		} finally {
			$lease->release();
		}
		$this->job_runner->schedule();
	}

	public function recover_staged_operations(): void {
		foreach ( $this->language_mutations->mutations() as $code => $mutation ) {
			$job_id = (string) ( $mutation['job_id'] ?? '' );
			if ( '' === $job_id || null !== $this->jobs->get( $job_id ) ) {
				continue;
			}
			$job = match ( true ) {
				isset( $mutation['target_code'] )      => $this->code_change_job( (string) $code, (string) $mutation['target_code'], $job_id ),
				isset( $mutation['replacement_code'] ) => $this->delete_job( (string) $code, (string) $mutation['replacement_code'], $job_id ),
				default                                => null,
			};
			if ( null !== $job ) {
				try {
					$this->jobs->save( $job );
				} catch ( Throwable ) {
					continue;
				}
			}
		}
	}

	/** @param callable(string, callable(): void): void $plan */
	private function stage_job( Job $job, callable $plan ): string {
		$this->jobs->assert_can_save( array( $job ) );
		$plan( $job->id(), fn() => $this->jobs->save( $job ) );
		$this->job_runner->schedule();
		return $job->id();
	}
	private function code_change_job( string $old_code, string $new_code, ?string $id = null ): Job {
		$payload = array(
			'old_code'     => $old_code,
			'new_code'     => $new_code,
			'direction'    => 'forward',
			'phase'        => 0,
			'phase_cursor' => 0,
		);
		return Job::create( 'language-code-change', $payload, $id ?? 'language-code-' . $old_code . '-' . $new_code . '-' . wp_generate_uuid4() );
	}
	private function delete_job( string $code, string $replacement, ?string $id = null ): Job {
		$payload = array(
			'language'     => $code,
			'replacement'  => $replacement,
			'phase'        => Language_Delete_Handler::FIRST_PHASE,
			'phase_cursor' => 0,
		);
		return Job::create( 'language-delete', $payload, $id ?? 'language-delete-' . $code . '-' . wp_generate_uuid4() );
	}
}
