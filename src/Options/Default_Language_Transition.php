<?php
/**
 * Atomic default-language option transition.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use RuntimeException;
use wpdb;

/**
 * Archives the old real values and promotes the new default's stored values.
 */
final class Default_Language_Transition {

	private wpdb $wpdb;

	private ?Closure $after_storage_lock;

	public function __construct(
		private Option_Registry $registry,
		wpdb $database,
		?Closure $after_storage_lock = null
	) {
		$this->wpdb               = $database;
		$this->after_storage_lock = $after_storage_lock;
	}

	/**
	 * Prepare all option rows inside the registry-owned database transaction.
	 *
	 * @return callable(): void Post-commit cache invalidation.
	 */
	public function prepare( string $old_default, string $new_default ): callable {
		if ( '' === $old_default || $old_default === $new_default ) {
			return static function (): void {};
		}

		$definitions = array();
		foreach ( $this->registry->all() as $definition ) {
			$definitions[ $definition->option() ][] = $definition;
		}

		$storage = $this->storage_snapshot();
		$values  = $storage['values'];
		if ( null !== $this->after_storage_lock ) {
			( $this->after_storage_lock )();
		}
		if ( isset( $values[ $new_default ] ) && ! is_array( $values[ $new_default ] ) ) {
			unset( $values[ $new_default ] );
		}
		foreach ( $definitions as $option => $option_definitions ) {
			$raw = $this->option_snapshot( $option );
			if ( ! $raw['exists'] ) {
				foreach ( $option_definitions as $definition ) {
					if ( '' !== $definition->path() ) {
						continue;
					}
					$new_found = isset( $values[ $new_default ][ $option ] )
					&& is_array( $values[ $new_default ][ $option ] )
					&& array_key_exists( '', $values[ $new_default ][ $option ] );
					$new_value = $new_found ? $values[ $new_default ][ $option ][''] : null;
					if ( $new_found && $definition->accepts( $new_value ) ) {
						$this->insert_option_snapshot( $option, maybe_serialize( $new_value ) );
						unset( $values[ $new_default ][ $option ][''] );
					}
				}
				$this->clean_empty_storage( $values, $new_default, $option );
				continue;
			}

			$next_raw = $raw['value'];
			foreach ( $option_definitions as $definition ) {
				list( $old_found, $old_value ) = $definition->extract( $raw['value'] );
				if ( $old_found ) {
					if ( ! isset( $values[ $old_default ] ) || ! is_array( $values[ $old_default ] ) ) {
						$values[ $old_default ] = array();
					}
					if ( ! isset( $values[ $old_default ][ $option ] ) || ! is_array( $values[ $old_default ][ $option ] ) ) {
						$values[ $old_default ][ $option ] = array();
					}
					$values[ $old_default ][ $option ][ $definition->path() ] = $old_value;
				}

				$new_found = isset( $values[ $new_default ][ $option ] )
				&& is_array( $values[ $new_default ][ $option ] )
				&& array_key_exists( $definition->path(), $values[ $new_default ][ $option ] );
				$new_value = $new_found ? $values[ $new_default ][ $option ][ $definition->path() ] : null;
				$promoted  = $old_found && $new_found && $definition->accepts( $new_value );
				if ( $promoted ) {
					$next_raw = $definition->inject( $next_raw, $new_value );
					unset( $values[ $new_default ][ $option ][ $definition->path() ] );
				}
			}
			$this->clean_empty_storage( $values, $new_default, $option );
			$this->update_option_snapshot( $option, $raw['serialized'], maybe_serialize( $next_raw ) );
		}

		$this->update_storage_snapshot( $storage, $values );
		$options = array_keys( $definitions );

		return static function () use ( $options ): void {
			foreach ( array_merge( $options, array( Option_Value_Repository::OPTION ) ) as $option ) {
				wp_cache_delete( $option, 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		};
	}

	/**
	 * @return array{exists: bool, serialized: string, value: mixed}
	 */
	private function option_snapshot( string $option ): array {
		$query = $this->wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE',
			$this->wpdb->options,
			$option
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$raw = $this->wpdb->get_var( $query );

		return null === $raw
		? array(
			'exists'     => false,
			'serialized' => '',
			'value'      => false,
		)
		: array(
			'exists'     => true,
			'serialized' => (string) $raw,
			'value'      => maybe_unserialize( (string) $raw ),
		);
	}

	/**
	 * @return array{exists: bool, serialized: string, values: array<string, mixed>}
	 */
	private function storage_snapshot(): array {
		$query = $this->wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE',
			$this->wpdb->options,
			Option_Value_Repository::OPTION
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$raw = $this->wpdb->get_var( $query );
		if ( null === $raw ) {
			return array(
				'exists'     => false,
				'serialized' => '',
				'values'     => array(),
			);
		}
		$values = maybe_unserialize( (string) $raw );

		return array(
			'exists'     => true,
			'serialized' => (string) $raw,
			'values'     => is_array( $values ) ? $values : array(),
		);
	}

	private function update_option_snapshot( string $option, string $previous, string $next ): void {
		if ( $previous === $next ) {
			return;
		}
		$query = $this->wpdb->prepare(
			'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
			$this->wpdb->options,
			$next,
			$option,
			$previous
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'A default-language option changed concurrently.' );
		}
	}

	private function insert_option_snapshot( string $option, string $value ): void {
		$query = $this->wpdb->prepare(
			'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
			$this->wpdb->options,
			$option,
			$value,
			'no'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'A default-language option was created concurrently.' );
		}
	}

	/**
	 * @param array{exists: bool, serialized: string, values: array<string, mixed>} $snapshot Snapshot.
	 * @param array<string, mixed>                                                 $values   Next values.
	 */
	private function update_storage_snapshot( array $snapshot, array $values ): void {
		$serialized = maybe_serialize( $values );
		if ( ! $snapshot['exists'] && array() === $values ) {
			return;
		}
		if ( $snapshot['exists'] && $serialized === $snapshot['serialized'] ) {
			return;
		}
		if ( ! $snapshot['exists'] ) {
			$query = $this->wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$this->wpdb->options,
				Option_Value_Repository::OPTION,
				$serialized,
				'no'
			);
		} else {
			$query = $this->wpdb->prepare(
				'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
				$this->wpdb->options,
				$serialized,
				'no',
				Option_Value_Repository::OPTION,
				$snapshot['serialized']
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== $this->wpdb->query( $query ) ) {
			throw new RuntimeException( 'The translated option store changed concurrently.' );
		}
	}

	/**
	 * @param array<string, mixed> $values Values.
	 */
	private function clean_empty_storage( array &$values, string $language, string $option ): void {
		if ( isset( $values[ $language ][ $option ] ) && array() === $values[ $language ][ $option ] ) {
			unset( $values[ $language ][ $option ] );
		}
		if ( isset( $values[ $language ] ) && array() === $values[ $language ] ) {
			unset( $values[ $language ] );
		}
	}
}
