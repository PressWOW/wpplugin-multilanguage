<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use RuntimeException;
use wpdb;

final class Option_Value_Repository {

	public const OPTION = 'pwmlang_option_values';

	private Option_CAS_Store $store;

	public function __construct( wpdb $database, private Language_Mutation_Barrier $barrier, private Language_Availability $languages, private ?Closure $before_compare_and_swap = null, ?Closure $query_executor = null ) {
		$this->store = new Option_CAS_Store( $database, self::OPTION, $query_executor );
	}

	public function is_empty(): bool {
		return array() === $this->store->read_cached();
	}

	/** @return array{bool, mixed} */
	public function read( string $language, string $option, string $path ): array {
		$values = $this->store->read_cached();
		foreach ( array() === $values ? array() : $this->languages->storage_codes( $language ) as $code ) {
			if ( is_array( $values[ $code ] ?? null ) && is_array( $values[ $code ][ $option ] ?? null ) && array_key_exists( $path, $values[ $code ][ $option ] ) ) {
				return array( true, $values[ $code ][ $option ][ $path ] );
			}
		}
		return array( false, null );
	}

	public function read_generation(): int {
		return $this->store->read_generation();
	}

	/** @return array<string, mixed> */
	public function read_fresh(): array {
		return $this->store->snapshot( false, 'The language-aware option could not be read.' )['value'];
	}

	public function handle_option_change( mixed $option ): void {
		$this->store->handle_option_change( $option );
	}

	public function has_language( string $language ): bool {
		return array_key_exists( $language, $this->read_fresh() );
	}

	public function write( string $language, string $option, string $path, mixed $value ): bool {
		return $this->write_many( $language, $option, array( $path => $value ) );
	}

	/** @param array<string, mixed> $updates */
	public function write_many( string $language, string $option, array $updates ): bool {
		return $this->persist_many( $language, $option, $updates, false );
	}

	/** @param array<string, mixed> $updates */
	public function add_many( string $language, string $option, array $updates ): bool {
		return $this->persist_many( $language, $option, $updates, true );
	}

	public function migrate_language( string $old_code, ?string $new_code ): bool {
		return $this->cas_mutate(
			static function ( array $values ) use ( $old_code, $new_code ): ?array {
				if ( ! array_key_exists( $old_code, $values ) ) {
					return null;
				}
				if ( null !== $new_code ) {
					$values[ $new_code ] = array_replace_recursive( is_array( $values[ $old_code ] ) ? $values[ $old_code ] : array(), is_array( $values[ $new_code ] ?? null ) ? $values[ $new_code ] : array() );
				}
				unset( $values[ $old_code ] );
				return $values;
			},
			'The language-aware option could not be migrated.'
		);
	}

	/** @param array<string, mixed> $updates */
	private function persist_many( string $language, string $option, array $updates, bool $add_only ): bool {
		return $this->cas_mutate(
			array() === $updates ? null : static function ( array $values ) use ( $language, $option, $updates, $add_only ): ?array {
				$values[ $language ] = is_array( $values[ $language ] ?? null ) ? $values[ $language ] : array();
				$entry               = is_array( $values[ $language ][ $option ] ?? null ) ? $values[ $language ][ $option ] : array();
				if ( $add_only && array() !== array_intersect_key( $updates, $entry ) ) {
					return null;
				}
				$values[ $language ][ $option ] = array_replace( $entry, $updates );
				return $values;
			},
			'The language-aware option could not be persisted.',
			array( $language, $option, (string) array_key_first( $updates ) )
		);
	}

	/**
	 * @param (callable(array<string, mixed>): ?array<string, mixed>)|null $mutator
	 * @param array{0: string, 1: string, 2: string}|null                  $write_target
	 */
	private function cas_mutate( ?callable $mutator, string $write_error, ?array $write_target = null, bool $in_barrier = false ): bool {
		if ( ! $in_barrier && ( null === $write_target || null === $this->before_compare_and_swap ) ) {
			return $this->barrier->run( fn(): bool => $this->cas_mutate( $mutator, $write_error, $write_target, true ) );
		}
		if ( $in_barrier && null !== $write_target && ( $this->languages->canonical_code( $write_target[0] ) !== $write_target[0] || ! $this->languages->accepts_content_writes( $write_target[0] ) ) ) {
			throw new RuntimeException( 'The language-aware option target is unavailable.' );
		}
		if ( null === $mutator ) {
			return false;
		}
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$snapshot = $this->store->snapshot( false, 'The language-aware option could not be read.' );
			$next     = $mutator( $snapshot['value'] );
			if ( null === $next ) {
				return false;
			}
			$serialized = maybe_serialize( $next );
			$unchanged  = $this->store->is_unchanged( $snapshot, $serialized );
			if ( ! $unchanged && null !== $write_target && null !== $this->before_compare_and_swap ) {
				( $this->before_compare_and_swap )( $attempt, ...$write_target );
			}
			if ( $unchanged || $this->store->write_snapshot( $snapshot, $serialized, $write_error ) ) {
				$this->store->invalidate_cache();
				return ! $unchanged;
			}
		}
		throw new RuntimeException( 'The language-aware option changed concurrently. Try again.' );
	}
}
