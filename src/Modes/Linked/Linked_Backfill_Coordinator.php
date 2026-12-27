<?php
/**
 * Linked-mode backfill application coordinator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

/** Creates, reserves, cancels, and revalidates linked backfill jobs. */
final class Linked_Backfill_Coordinator {

	private Closure $default_language;

	private Closure $active_language_codes;

	/**
	 * @param callable(): ?string          $default_language Active default code reader.
	 * @param callable(): array<int,string> $active_language_codes Active language code reader.
	 */
	public function __construct(
		private Content_Mode_Registry $modes,
		private Backfill_Coordination_Repository $coordination,
		private Job_Store $jobs,
		callable $default_language,
		callable $active_language_codes
	) {
		$this->default_language      = Closure::fromCallable( $default_language );
		$this->active_language_codes = Closure::fromCallable( $active_language_codes );
	}

	public function activate( Linked_Object_Type $type, bool $internal_gutenberg = false ): string {
		$this->modes->refresh();
		if ( $this->is_linked( $type ) ) {
			return $this->coordination->job_id( $type );
		}

		$default = ( $this->default_language )();
		if ( null === $default ) {
			throw new DomainException( 'An active default language is required before enabling a multilingual content type.' );
		}

		$generation = wp_generate_uuid4();
		$primary    = Job::create(
			'type-backfill',
			array(
				'object_kind' => $type->kind(),
				'object_type' => $type->identifier(),
				'language'    => $default,
				'generation'  => $generation,
			)
		);
		$jobs       = array( $primary );
		$unique     = array();
		if ( $type->is_post_type() && 'attachment' === $type->identifier() ) {
			foreach ( ( $this->active_language_codes )() as $language ) {
				$jobs[] = Job::create(
					'new-language-attachment',
					array( 'language' => $language ),
					'new-language-attachment-' . $language . '-' . wp_generate_uuid4()
				);
			}
			$unique['new-language-attachment'] = 'language';
		}

		$observer_error = null;
		try {
			$this->coordination->reserve(
				$type,
				$default,
				$generation,
				$jobs,
				$internal_gutenberg,
				$unique,
				array( $this, 'schedule' )
			);
		} catch ( \Throwable $error ) {
			if ( ! $this->coordination->committed( $type, $primary->id(), $generation ) ) {
				$this->coordination->clear( $type );
				foreach ( $jobs as $prepared_job ) {
					$this->jobs->delete( $prepared_job->id() );
				}
				throw $error;
			}
			$observer_error = $error;
		}

		$this->modes->refresh();
		if ( null !== $observer_error ) {
			throw $observer_error;
		}

		return $primary->id();
	}

	public function assert_activation_ready(): void {
		if ( null === ( $this->default_language )() ) {
			throw new DomainException( 'An active default language is required before enabling a multilingual content type.' );
		}
	}

	public function leave( Linked_Object_Type $type, ?Content_Mode $next ): void {
		$this->modes->refresh();
		$job_id = $this->coordination->leave( $type, $next );
		$this->modes->refresh();
		if ( '' !== $job_id ) {
			$this->jobs->delete( $job_id );
		}
	}

	public function generation_is_current( Linked_Object_Type $type, string $generation ): bool {
		$current = $this->coordination->generation( $type );

		return $this->is_linked( $type ) && '' !== $current && hash_equals( $current, $generation );
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( Job_Runner::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 1, Job_Runner::CRON_HOOK );
		}
	}

	private function is_linked( Linked_Object_Type $type ): bool {
		return $type->is_post_type()
		? $this->modes->is_linked_post_type( $type->identifier() )
		: $this->modes->is_linked_taxonomy( $type->identifier() );
	}
}
