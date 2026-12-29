<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use Closure;
use RuntimeException;
use wpdb;

final class Default_Language_Transition {

	private Option_CAS_Store $storage_store;

	public function __construct( private Option_Registry $registry, private wpdb $wpdb, private ?Closure $after_storage_lock = null ) {
		$this->storage_store = new Option_CAS_Store( $wpdb, Option_Value_Repository::OPTION );
	}

	/** @return callable(): void */
	public function prepare( string $old_default, string $new_default ): callable {
		if ( '' === $old_default || $old_default === $new_default ) {
			return static function (): void {};
		}
		$definitions = array();
		foreach ( $this->registry->all() as $definition ) {
			$definitions[ $definition->option() ][] = $definition;
		}
		$storage = $this->storage_store->snapshot( true );
		$values  = $storage['value'];
		if ( null !== $this->after_storage_lock ) {
			( $this->after_storage_lock )();
		}
		if ( isset( $values[ $new_default ] ) && ! is_array( $values[ $new_default ] ) ) {
			unset( $values[ $new_default ] );
		}
		foreach ( $definitions as $option => $option_definitions ) {
			$new_bucket = is_array( $values[ $new_default ] ?? null ) && is_array( $values[ $new_default ][ $option ] ?? null ) ? $values[ $new_default ][ $option ] : array();
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline with core table identifier.
			$raw_serialized = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $this->wpdb->options, $option ) );
			if ( null === $raw_serialized ) {
				foreach ( $option_definitions as $definition ) {
					if ( '' === $definition->path() && array_key_exists( '', $new_bucket ) && $definition->accepts( $new_bucket[''] ) ) {
						$this->exec_or_throw( $this->wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $this->wpdb->options, $option, maybe_serialize( $new_bucket[''] ), 'off' ), 'A default-language option was created concurrently.' );
						unset( $new_bucket[''] );
					}
				}
			} else {
				$previous = (string) $raw_serialized;
				$raw      = maybe_unserialize( $previous );
				$next_raw = $raw;
				foreach ( $option_definitions as $definition ) {
					$path                          = $definition->path();
					list( $old_found, $old_value ) = $definition->extract( $raw );
					if ( $old_found ) {
						$old_bucket             = is_array( $values[ $old_default ] ?? null ) ? $values[ $old_default ] : array();
						$old_entry              = is_array( $old_bucket[ $option ] ?? null ) ? $old_bucket[ $option ] : array();
						$old_entry[ $path ]     = $old_value;
						$old_bucket[ $option ]  = $old_entry;
						$values[ $old_default ] = $old_bucket;
					}
					if ( $old_found && array_key_exists( $path, $new_bucket ) && $definition->accepts( $new_bucket[ $path ] ) ) {
						$next_raw = $definition->inject( $next_raw, $new_bucket[ $path ] );
						unset( $new_bucket[ $path ] );
					}
				}
				$next_serialized = maybe_serialize( $next_raw );
				if ( $previous !== $next_serialized ) {
					$this->exec_or_throw( $this->wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s', $this->wpdb->options, $next_serialized, $option, $previous ), 'A default-language option changed concurrently.' );
				}
			}
			if ( is_array( $values[ $new_default ] ?? null ) ) {
				if ( array() === $new_bucket ) {
					unset( $values[ $new_default ][ $option ] );
				} else {
					$values[ $new_default ][ $option ] = $new_bucket;
				}
			}
		}
		if ( isset( $values[ $new_default ] ) && array() === $values[ $new_default ] ) {
			unset( $values[ $new_default ] );
		}
		$serialized = maybe_serialize( $values );
		if ( ( $storage['exists'] || array() !== $values ) && ! $this->storage_store->is_unchanged( $storage, $serialized ) && true !== $this->storage_store->write_snapshot( $storage, $serialized ) ) {
			throw new RuntimeException( 'The translated option store changed concurrently.' );
		}
		$cache_keys = array_merge( array_keys( $definitions ), array( Option_Value_Repository::OPTION, 'alloptions', 'notoptions' ) );
		return static function () use ( $cache_keys ): void {
			foreach ( $cache_keys as $key ) {
				wp_cache_delete( $key, 'options' );
			}
		};
	}

	private function exec_or_throw( string $query, string $message ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by caller.
		if ( 1 !== $this->wpdb->query( $query ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error message.
			throw new RuntimeException( $message );
		}
	}
}
