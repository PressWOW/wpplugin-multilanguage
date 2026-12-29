<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use Closure;
use PressWOW\MultiLanguage\Jobs\Option_Lease;
use RuntimeException;
use wpdb;

final class Pending_Remapping_Migrator {

	public const META_KEY = '_pwmlang_language_remapping';

	private ?Closure $persister;
	private ?Closure $deleter;

	public function __construct( private wpdb $wpdb, ?callable $persister = null, ?callable $deleter = null ) {
		$this->persister = null === $persister ? null : $persister( ... );
		$this->deleter   = null === $deleter ? null : $deleter( ... );
	}

	/** @return array<string, scalar>|null */
	public function read( int $post_id, ?int $meta_id = null ): ?array {
		$wpdb   = $this->wpdb;
		$stored = null !== $meta_id
		? $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_id = %d AND post_id = %d AND meta_key = %s', $wpdb->postmeta, $meta_id, $post_id, self::META_KEY ) )
		: $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1', $wpdb->postmeta, $post_id, self::META_KEY ) );
		$state  = is_string( $stored ) ? maybe_unserialize( $stored ) : null;
		return is_array( $state ) ? $state : null;
	}

	/** @param array<string, scalar> $state Pending operation. */
	public function create( int $post_id, array $state ): void {
		wp_cache_delete( $post_id, 'post_meta' );
		$persisted = null === $this->persister ? false !== update_post_meta( $post_id, self::META_KEY, $state ) : false !== ( $this->persister )( $post_id, $state );
		if ( ! $persisted || $state !== $this->read( $post_id ) ) {
			throw new RuntimeException( ! $persisted ? 'Post-language remapping state could not be persisted.' : 'Post-language remapping state could not be verified.' );
		}
	}

	/**
	 * @param array<string, scalar> $expected Expected operation state.
	 * @param array<string, scalar> $next     Advanced operation state.
	 */
	public function replace( int $post_id, array $expected, array $next ): bool {
		$operation_id = (string) ( $expected['operation_id'] ?? '' );
		if ( '' === $operation_id || (string) ( $next['operation_id'] ?? '' ) !== $operation_id ) {
			return false;
		}
		$updated = $this->cas_update( $post_id, $expected, $next, null );
		wp_cache_delete( $post_id, 'post_meta' );
		return 1 === $updated && $next === $this->read( $post_id );
	}

	/** @param array<string, scalar> $state Completed operation state. */
	public function delete( int $post_id, array $state ): bool {
		wp_cache_delete( $post_id, 'post_meta' );
		$deleted = null === $this->deleter ? delete_post_meta( $post_id, self::META_KEY, $state ) : false !== ( $this->deleter )( $post_id, $state );
		wp_cache_delete( $post_id, 'post_meta' );
		return $deleted && null === $this->read( $post_id );
	}

	/** @return array{cursor: int, scanned: int, migrated: int} */
	public function migrate_batch( string $source, string $target, int $cursor, int $limit ): array {
		$wpdb     = $this->wpdb;
		$raw      = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, post_id FROM %i WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d', $wpdb->postmeta, self::META_KEY, $cursor, $limit ), ARRAY_A );
		$rows     = is_array( $raw ) ? $raw : array();
		$migrated = 0;
		$last_id  = $cursor;
		foreach ( $rows as $row ) {
			$last_id = (int) $row['meta_id'];
			$post_id = (int) $row['post_id'];
			$lease   = Option_Lease::acquire( Pending_Remapping_Runner::lease_name( $post_id ), Pending_Remapping_Runner::LEASE_TTL, $wpdb );
			if ( null === $lease ) {
				continue;
			}
			try {
				$state = $this->read( $post_id, $last_id );
				if ( ! is_array( $state ) ) {
					continue;
				}
				$next = $state;
				foreach ( array( 'old_language', 'new_language' ) as $key ) {
					if ( ( $next[ $key ] ?? null ) === $source ) {
						$next[ $key ] = $target;
					}
				}
				if ( $next === $state ) {
					continue;
				}
				$updated = $this->cas_update( $post_id, $state, $next, $last_id );
				if ( false === $updated ) {
					throw new RuntimeException( 'Pending post-language remapping state could not be migrated.' );
				}
				if ( 1 === $updated ) {
					wp_cache_delete( $post_id, 'post_meta' );
					++$migrated;
				}
			} finally {
				$lease->release();
			}
		}
		return array(
			'cursor'   => $last_id,
			'scanned'  => count( $rows ),
			'migrated' => $migrated,
		);
	}

	public function has_reference( string $code ): bool {
		$wpdb = $this->wpdb;
		$len  = strlen( $code );
		$old  = '%' . $wpdb->esc_like( 's:12:"old_language";s:' . $len . ':"' . $code . '";' ) . '%';
		$new  = '%' . $wpdb->esc_like( 's:12:"new_language";s:' . $len . ':"' . $code . '";' ) . '%';
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s AND (meta_value LIKE %s OR meta_value LIKE %s) LIMIT 1', $wpdb->postmeta, self::META_KEY, $old, $new ) );
	}

	/**
	 * @param array<string, scalar> $expected Expected state.
	 * @param array<string, scalar> $next     Replacement state.
	 */
	private function cas_update( int $post_id, array $expected, array $next, ?int $meta_id ): int|false {
		$wpdb = $this->wpdb;
		return null !== $meta_id
		? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s', $wpdb->postmeta, maybe_serialize( $next ), $meta_id, $post_id, self::META_KEY, maybe_serialize( $expected ) ) )
		: $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s', $wpdb->postmeta, maybe_serialize( $next ), $post_id, self::META_KEY, maybe_serialize( $expected ) ) );
	}
}
