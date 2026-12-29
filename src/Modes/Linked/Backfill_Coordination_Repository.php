<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use RuntimeException;

final class Backfill_Coordination_Repository {

	/** @var array<string, mixed>|null */
	private ?array $cached_backfills = null;
	private int $cached_generation   = -1;

	public function __construct( private Settings_Repository $settings, private Job_Store $jobs, private Multilingual_Settings_Validator $validator ) {}

	public function job_id( Linked_Object_Type $type ): string {
		$value = $this->settings->read_fresh()['type_backfills'][ $type->kind() ][ $type->identifier() ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	public function generation( Linked_Object_Type $type ): string {
		$value = $this->settings->read_fresh()['type_generations'][ $type->kind() ][ $type->identifier() ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	public function is_internal_gutenberg_type( string $post_type ): bool {
		$items = $this->settings->read_fresh()['internal_gutenberg_post_types'] ?? null;
		return is_array( $items ) && in_array( $post_type, array_map( 'strval', $items ), true );
	}

	public function is_backfilling( Linked_Object_Type $type ): bool {
		return $this->job_incomplete( $this->job_id( $type ) );
	}

	public function is_backfilling_cached( Linked_Object_Type $type ): bool {
		$settings   = $this->settings->read();
		$generation = $this->settings->read_generation();
		if ( null === $this->cached_backfills || $generation !== $this->cached_generation ) {
			$this->cached_backfills  = is_array( $settings['type_backfills'] ?? null ) ? $settings['type_backfills'] : array();
			$this->cached_generation = $generation;
		}
		return $this->job_incomplete( $this->cached_backfills[ $type->kind() ][ $type->identifier() ] ?? '' );
	}

	/**
	 * @param array<int, Job>       $jobs           Prepared jobs.
	 * @param array<string, string> $unique_payload Unique payload keys.
	 */
	public function reserve( Linked_Object_Type $type, string $default_code, string $generation, array $jobs, bool $internal_gutenberg, array $unique_payload, callable $after_commit ): void {
		$primary = $jobs[0];
		$this->settings->mutate_with_companion(
			static function ( array $settings ) use ( $type, $default_code, $generation, $primary, $internal_gutenberg ): array {
				if ( ( $settings['default_language'] ?? '' ) !== $default_code ) {
					throw new RuntimeException( $type->is_post_type() ? 'The default language changed while enabling the content type.' : 'The default language changed while enabling the taxonomy.' );
				}
				if ( $type->is_post_type() && $internal_gutenberg ) {
					$items = is_array( $settings['internal_gutenberg_post_types'] ?? null ) ? array_map( 'strval', $settings['internal_gutenberg_post_types'] ) : array();
					$list  = array_values( array_unique( array_merge( $items, array( $type->identifier() ) ) ) );
					sort( $list );
					$settings['internal_gutenberg_post_types'] = $list;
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
		$this->mutate_clear( $type, true, $next );
		return $job_id;
	}

	public function committed( Linked_Object_Type $type, string $job_id, string $generation ): bool {
		$settings = $this->settings->read_fresh();
		return ( $settings['type_backfills'][ $type->kind() ][ $type->identifier() ] ?? null ) === $job_id
		&& ( $settings['type_generations'][ $type->kind() ][ $type->identifier() ] ?? null ) === $generation;
	}

	public function clear( Linked_Object_Type $type ): void {
		$this->mutate_clear( $type, false, null );
	}

	private function mutate_clear( Linked_Object_Type $type, bool $update_mode, ?Content_Mode $next ): void {
		$this->settings->mutate(
			static function ( array $settings ) use ( $type, $update_mode, $next ): array {
				unset( $settings['type_backfills'][ $type->kind() ][ $type->identifier() ], $settings['type_generations'][ $type->kind() ][ $type->identifier() ] );
				if ( $update_mode ) {
					if ( $type->is_post_type() ) {
						$items                                     = is_array( $settings['internal_gutenberg_post_types'] ?? null ) ? array_map( 'strval', $settings['internal_gutenberg_post_types'] ) : array();
						$settings['internal_gutenberg_post_types'] = array_values( array_diff( $items, array( $type->identifier() ) ) );
					}
					$modes = is_array( $settings[ $type->mode_section() ] ?? null ) ? $settings[ $type->mode_section() ] : array();
					if ( null === $next ) {
						unset( $modes[ $type->identifier() ] );
					} else {
						$modes[ $type->identifier() ] = $next->value;
					}
					$settings[ $type->mode_section() ] = $modes;
				}
				return array(
					'settings' => $settings,
					'result'   => null,
				);
			},
			array( $this->validator, 'validate' )
		);
	}

	private function job_incomplete( mixed $id ): bool {
		$job = is_string( $id ) && '' !== $id ? $this->jobs->get( $id ) : null;
		return null !== $job && 'complete' !== $job->status();
	}
}
