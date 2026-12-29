<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use RuntimeException;
use Throwable;
use wpdb;

final class Settings_Repository {

	public const OPTION     = 'pwmlang_settings';
	private const SAVEPOINT = 'pwmlang_settings_companion';

	private Option_CAS_Store $store;
	private Transaction $transaction;
	private After_Commit_Publications $publications;

	public function __construct( private wpdb $wpdb, private ?Closure $before_compare_and_swap = null, ?Closure $control_query_executor = null, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null ) {
		$this->store        = new Option_CAS_Store( $wpdb, self::OPTION, default_extra_cache_keys: array( array( 'registry', 'pwmlang_languages' ) ) );
		$this->transaction  = $transaction ?? new Transaction( $wpdb, query_executor: $control_query_executor );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
	}

	/** @return array<string, mixed> */
	public function read(): array {
		return $this->store->read_cached();
	}

	public function read_generation(): int {
		return $this->store->read_generation();
	}

	public function handle_option_change( mixed $option ): void {
		$this->store->handle_option_change( $option );
	}

	/** @return array<string, mixed> */
	public function read_fresh(): array {
		return $this->store->snapshot( false, 'The plugin settings could not be read.' )['value'];
	}

	/**
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation
	 * @param callable(array<string, mixed>): void|null                                        $validator
	 * @return T
	 */
	public function mutate( callable $operation, ?callable $validator = null, bool $require_existing = false ): mixed {
		return $this->run_mutation( $operation, $validator, $require_existing, null );
	}

	/**
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation
	 * @param callable(array<string, mixed>): void                                             $validator
	 * @param callable(array<string, mixed>, array<string, mixed>): (callable(): void)          $companion
	 * @return T
	 */
	public function mutate_with_companion( callable $operation, callable $validator, callable $companion ): mixed {
		return $this->run_mutation( $operation, $validator, false, $companion );
	}

	/**
	 * @template T
	 * @param callable(array<string, mixed>): array{settings: array<string, mixed>, result: T} $operation
	 * @param callable(array<string, mixed>): void|null                                        $validator
	 * @param callable(array<string, mixed>, array<string, mixed>): (callable(): void)|null     $companion
	 * @return T
	 */
	private function run_mutation( callable $operation, ?callable $validator, bool $require_existing, ?callable $companion ): mixed {
		$caller_owns = null !== $companion && $this->transaction->is_active();
		$owns_tx     = null !== $companion && ! $caller_owns;
		if ( $caller_owns && ! $this->transaction->create_savepoint( self::SAVEPOINT ) ) {
			throw new RuntimeException( 'The settings transition could not create a savepoint.' );
		}
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			if ( $owns_tx && ! $this->transaction->start() ) {
				throw new RuntimeException( 'The settings transition could not start.' );
			}
			try {
				$snapshot = $this->store->snapshot( false, 'The plugin settings could not be read.' );
				if ( $require_existing && ! $snapshot['exists'] ) {
					throw new RuntimeException( 'Plugin settings must exist before they can be changed.' );
				}
				list( 'settings' => $settings, 'result' => $result ) = $operation( $snapshot['value'] );
				if ( null !== $validator ) {
					$validator( $settings );
				}
				$serialized = maybe_serialize( $settings );
				if ( $this->store->is_unchanged( $snapshot, $serialized ) ) {
					$this->finish_tx( true, $owns_tx, $caller_owns );
					return $result;
				}
				$after_commit = null !== $companion ? $companion( $snapshot['value'], $settings ) : null;
				if ( null !== $this->before_compare_and_swap ) {
					( $this->before_compare_and_swap )( $attempt, $snapshot['value'] );
				}
				if ( ! $this->store->write_snapshot( $snapshot, $serialized, 'The plugin settings could not be persisted.' ) ) {
					if ( $caller_owns ) {
						throw new RuntimeException( 'The settings transition conflicted inside a caller-owned transaction.' );
					}
					$this->finish_tx( false, $owns_tx, false );
					continue;
				}
				$this->finish_tx( true, $owns_tx, $caller_owns );
				if ( $caller_owns ) {
					$this->store->set_unpublished( $settings );
					$this->publications->defer_semantic( 'settings-companion-' . md5( $snapshot['raw'] . $serialized ), fn() => $this->publish( $snapshot['exists'], $snapshot['value'], $settings, $after_commit ), fn() => $this->store->invalidate_cache() );
				} else {
					$this->publish( $snapshot['exists'], $snapshot['value'], $settings, $after_commit );
				}
				return $result;
			} catch ( Throwable $error ) {
				$this->finish_tx( false, $owns_tx, $caller_owns );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the original internal error.
				throw $error;
			}
		}
		throw new RuntimeException( 'The plugin settings changed concurrently too many times.' );
	}

	/**
	 * @param array<string, mixed> $previous
	 * @param array<string, mixed> $next
	 */
	private function publish( bool $existed, array $previous, array $next, ?callable $after_commit ): void {
		$this->store->invalidate_cache();
		if ( null !== $after_commit ) {
			$after_commit();
		}
		if ( $existed ) {
			do_action( 'update_option_' . self::OPTION, $previous, $next, self::OPTION );
			do_action( 'updated_option', self::OPTION, $previous, $next );
		} else {
			do_action( 'add_option_' . self::OPTION, self::OPTION, $next );
			do_action( 'added_option', self::OPTION, $next );
		}
		$this->store->remember_committed( $next );
	}

	private function finish_tx( bool $commit, bool $owns_tx, bool $caller_owns ): void {
		if ( $owns_tx && $commit && ! $this->transaction->commit() ) {
			throw new RuntimeException( 'The settings transition could not commit.' );
		}
		if ( $owns_tx && ! $commit ) {
			$previous = $this->wpdb->suppress_errors( true );
			$this->transaction->rollback();
			$this->wpdb->suppress_errors( $previous );
		} elseif ( $caller_owns ) {
			$commit || $this->transaction->rollback_to_savepoint( self::SAVEPOINT );
			$this->transaction->release_savepoint( self::SAVEPOINT );
		}
	}
}
