<?php
/**
 * Durable linked-mode backfill coordination.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Owns settings and job-store coordination state for linked backfills. */
final class Backfill_Coordination_Repository {

	/** @var array<string, mixed>|null */
	private ?array $cached_backfills = null;

	private int $cached_generation = -1;

	public function __construct(
		private Settings_Repository $settings,
		private Job_Store $jobs,
		private Multilingual_Settings_Validator $validator
	) {}

	public function job_id( Linked_Object_Type $type ): string {
		$value = $this->snapshot()['type_backfills'][ $type->kind() ][ $type->identifier() ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	public function generation( Linked_Object_Type $type ): string {
		$value = $this->snapshot()['type_generations'][ $type->kind() ][ $type->identifier() ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	public function is_internal_gutenberg_type( string $post_type ): bool {
		$value = $this->snapshot()['internal_gutenberg_post_types'] ?? array();
		$list  = is_array( $value ) ? array_map( 'strval', $value ) : array();

		return in_array( $post_type, $list, true );
	}

	public function is_backfilling( Linked_Object_Type $type ): bool {
		$id = $this->job_id( $type );
		if ( '' === $id ) {
			return false;
		}

		$job = $this->jobs->get( $id );

		return null !== $job && 'complete' !== $job->status();
	}

	/**
	 * Read-path backfill check keyed by Settings_Repository::read_generation().
	 */
	public function is_backfilling_cached( Linked_Object_Type $type ): bool {
		$id = $this->cached_type_backfills()[ $type->kind() ][ $type->identifier() ] ?? '';
		if ( ! is_string( $id ) || '' === $id ) {
			return false;
		}

		$job = $this->jobs->get( $id );

		return null !== $job && 'complete' !== $job->status();
	}

	/**
	 * Atomically reserve settings state and prepared jobs.
	 *
	 * The schedule callback is part of the companion's after-commit publication,
	 * so an unconfirmed outer transaction never exposes runnable work.
	 *
	 * @param array<int, Job>       $jobs Prepared jobs.
	 * @param array<string, string> $unique_payload Unique payload keys.
	 */
	public function reserve(
		Linked_Object_Type $type,
		string $default_code,
		string $generation,
		array $jobs,
		bool $internal_gutenberg,
		array $unique_payload,
		callable $after_commit
	): void {
		$primary = $jobs[0];
		$this->settings->mutate_with_companion(
			function ( array $settings ) use ( $type, $default_code, $generation, $primary, $internal_gutenberg ): array {
				if ( ( $settings['default_language'] ?? '' ) !== $default_code ) {
					throw new \RuntimeException( $type->is_post_type() ? 'The default language changed while enabling the content type.' : 'The default language changed while enabling the taxonomy.' );
				}
				if ( $type->is_post_type() && $internal_gutenberg ) {
					$settings['internal_gutenberg_post_types'] = self::add_to_list( $settings['internal_gutenberg_post_types'] ?? array(), $type->identifier() );
				}
				$settings['type_backfills'][ $type->kind() ][ $type->identifier() ]   = $primary->id();
				$settings['type_generations'][ $type->kind() ][ $type->identifier() ] = $generation;
				$settings[ $type->mode_section() ][ $type->identifier() ]             = Content_Mode::LINKED->value;

				return array(
					'settings' => $settings,
					'result'   => null,
				);
			},
			array( $this->validator, 'validate' ),
			function () use ( $jobs, $unique_payload, $after_commit ): callable {
				$publish_jobs = $this->jobs->reserve_batch_transactionally( $jobs, $unique_payload );

				return static function () use ( $publish_jobs, $after_commit ): void {
					try {
						$publish_jobs();
					} finally {
						$after_commit();
					}
				};
			}
		);
	}

	public function leave( Linked_Object_Type $type, ?Content_Mode $next ): string {
		$job_id = $this->job_id( $type );
		$this->settings->mutate(
			function ( array $settings ) use ( $type, $next ): array {
				if ( $type->is_post_type() ) {
					$settings['internal_gutenberg_post_types'] = self::remove_from_list( $settings['internal_gutenberg_post_types'] ?? array(), $type->identifier() );
				}
				unset( $settings['type_backfills'][ $type->kind() ][ $type->identifier() ] );
				unset( $settings['type_generations'][ $type->kind() ][ $type->identifier() ] );
				self::set_mode( $settings[ $type->mode_section() ], $type->identifier(), $next );

				return array(
					'settings' => $settings,
					'result'   => null,
				);
			},
			array( $this->validator, 'validate' )
		);

		return $job_id;
	}

	public function committed( Linked_Object_Type $type, string $job_id, string $generation ): bool {
		$settings = $this->snapshot();

		return ( $settings['type_backfills'][ $type->kind() ][ $type->identifier() ] ?? null ) === $job_id
		&& ( $settings['type_generations'][ $type->kind() ][ $type->identifier() ] ?? null ) === $generation;
	}

	public function clear( Linked_Object_Type $type ): void {
		$this->settings->mutate(
			function ( array $settings ) use ( $type ): array {
				unset( $settings['type_backfills'][ $type->kind() ][ $type->identifier() ] );
				unset( $settings['type_generations'][ $type->kind() ][ $type->identifier() ] );

				return array(
					'settings' => $settings,
					'result'   => null,
				);
			},
			array( $this->validator, 'validate' )
		);
	}

	/** @return array<string, mixed> */
	private function snapshot(): array {
		return $this->settings->read_fresh();
	}

	/** @return array<string, mixed> */
	private function cached_type_backfills(): array {
		$settings   = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( null === $this->cached_backfills || $generation !== $this->cached_generation ) {
			$backfills               = $settings['type_backfills'] ?? array();
			$this->cached_backfills  = is_array( $backfills ) ? $backfills : array();
			$this->cached_generation = $generation;
		}

		return $this->cached_backfills;
	}

	/** @return array<int, string> */
	private static function add_to_list( mixed $items, string $item ): array {
		$list   = is_array( $items ) ? array_map( 'strval', $items ) : array();
		$list[] = $item;
		$list   = array_values( array_unique( $list ) );
		sort( $list );

		return $list;
	}

	/** @return array<int, string> */
	private static function remove_from_list( mixed $items, string $item ): array {
		$list = is_array( $items ) ? array_map( 'strval', $items ) : array();

		return array_values( array_diff( $list, array( $item ) ) );
	}

	private static function set_mode( mixed &$modes, string $identifier, ?Content_Mode $mode ): void {
		$modes = is_array( $modes ) ? $modes : array();
		if ( null === $mode ) {
			unset( $modes[ $identifier ] );
			return;
		}

		$modes[ $identifier ] = $mode->value;
	}
}
