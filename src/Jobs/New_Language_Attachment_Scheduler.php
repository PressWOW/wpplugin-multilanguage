<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\{Language_Availability, Language_Catalog};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;

final class New_Language_Attachment_Scheduler implements Hookable {

	private int $observation_suspensions = 0;

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private Job_Store $jobs, private Job_Runner $runner ) {}

	public function register_hooks(): void {
		add_action( 'added_option', array( $this, 'option_added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
	}
	public function option_added( mixed $option, mixed $value = null ): void {
		$this->handle_option_change( $option, array(), $value );
	}
	public function option_updated( mixed $option, mixed $old_value = null, mixed $value = null ): void {
		$this->handle_option_change( $option, $old_value, $value );
	}
	public function schedules_linked_attachments(): bool {
		return $this->types->is_linked_post_type( 'attachment' );
	}

	public function without_observation( callable $mutation ): mixed {
		++$this->observation_suspensions;
		try {
			return $mutation();
		} finally {
			--$this->observation_suspensions;
		}
	}

	public function reserve( string $language ): Job {
		$job = $this->job( $language );
		$this->jobs->save_batch( array( $job ), array( 'new-language-attachment' => 'language' ) );
		return $job;
	}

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
		return Job::create( 'new-language-attachment', array( 'language' => $language ), 'new-language-attachment-' . $language . '-' . wp_generate_uuid4() );
	}

	private function handle_option_change( mixed $option, mixed $old_value, mixed $new_value ): void {
		if ( Settings_Repository::OPTION !== $option || 0 !== $this->observation_suspensions || ! $this->schedules_linked_attachments() || ! is_array( $new_value['languages'] ?? null ) ) {
			return;
		}
		$old_languages = is_array( $old_value['languages'] ?? null ) ? $old_value['languages'] : array();
		foreach ( $new_value['languages'] as $code => $record ) {
			if ( is_string( $code ) && is_array( $record ) && ! empty( $record['active'] ) && empty( $old_languages[ $code ]['active'] ) ) {
				$this->schedule( $code );
			}
		}
	}
}
