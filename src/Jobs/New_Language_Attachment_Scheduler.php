<?php
/**
 * New-language attachment job scheduling.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/**
 * Observes language settings and reserves missing attachment work.
 */
final class New_Language_Attachment_Scheduler implements Hookable {

	private int $observation_suspensions = 0;

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Job_Store $jobs,
		private Job_Runner $runner
	) {}

	public function register_hooks(): void {
		add_action( 'added_option', array( $this, 'option_added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
	}

	/**
	 * Schedule active languages introduced with the initial settings row.
	 */
	public function option_added( mixed $option, mixed $value = null ): void {
		if ( Settings_Repository::OPTION === $option && 0 === $this->observation_suspensions ) {
			$this->schedule_newly_active_languages( array(), $value );
		}
	}

	/**
	 * Schedule only newly added or reactivated attachment languages.
	 */
	public function option_updated( mixed $option, mixed $old_value = null, mixed $value = null ): void {
		if ( Settings_Repository::OPTION === $option && 0 === $this->observation_suspensions ) {
			$this->schedule_newly_active_languages( $old_value, $value );
		}
	}

	public function schedules_linked_attachments(): bool {
		return $this->types->is_linked_post_type( 'attachment' );
	}

	/**
	 * Run one atomic settings mutation without observing its intermediate option write.
	 */
	public function without_observation( callable $mutation ): mixed {
		++$this->observation_suspensions;
		try {
			return $mutation();
		} finally {
			--$this->observation_suspensions;
		}
	}

	/**
	 * Persist one unique reservation as part of a surrounding settings commit.
	 */
	public function reserve( string $language ): Job {
		$job = $this->job( $language );
		$this->jobs->save_batch(
			array( $job ),
			array( 'new-language-attachment' => 'language' )
		);

		return $job;
	}

	/**
	 * Build attachment work for languages activated by a complete settings form.
	 *
	 * @param array<int, string> $active Submitted active codes.
	 * @return array<int, Job>
	 */
	public function jobs_for_newly_active( array $active ): array {
		if ( ! $this->schedules_linked_attachments() ) {
			return array();
		}

		$jobs      = array();
		$languages = $this->languages->all();
		foreach ( $active as $code ) {
			$language = $languages[ $code ] ?? null;
			if ( null === $language || $language->active ) {
				continue;
			}
			$jobs[] = $this->job( $code );
		}

		return $jobs;
	}

	/**
	 * Reserve and schedule attachment work for one active available language.
	 */
	public function schedule( string $language ): string {
		if ( ! $this->schedules_linked_attachments() ) {
			throw new DomainException( 'Attachment backfill requires linked attachment mode.' );
		}
		$record = $this->languages->get( $language );
		if ( null === $record || ! $record->active || $this->availability->is_frozen( $language ) ) {
			throw new DomainException( 'Attachment backfill requires an active available language.' );
		}
		$job = $this->jobs->reserve_unique( $this->job( $language ), 'language', $language );
		$this->runner->schedule();

		return $job->id();
	}

	private function job( string $language ): Job {
		return Job::create(
			'new-language-attachment',
			array( 'language' => $language ),
			'new-language-attachment-' . $language . '-' . wp_generate_uuid4()
		);
	}

	private function schedule_newly_active_languages( mixed $old_value, mixed $new_value ): void {
		if (
			! $this->schedules_linked_attachments()
			|| ! is_array( $new_value )
			|| ! isset( $new_value['languages'] )
			|| ! is_array( $new_value['languages'] )
		) {
			return;
		}
		$old_languages = is_array( $old_value ) && isset( $old_value['languages'] ) && is_array( $old_value['languages'] )
		? $old_value['languages']
		: array();
		foreach ( $new_value['languages'] as $code => $record ) {
			if (
				! is_string( $code )
				|| ! is_array( $record )
				|| empty( $record['active'] )
				|| (
					isset( $old_languages[ $code ] )
					&& is_array( $old_languages[ $code ] )
					&& ! empty( $old_languages[ $code ]['active'] )
				)
			) {
				continue;
			}
			$this->schedule( $code );
		}
	}
}
