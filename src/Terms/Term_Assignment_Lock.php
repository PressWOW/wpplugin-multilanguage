<?php
/**
 * Cross-request taxonomy-assignment serialization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use PressWOW\MultiLanguage\Database\Named_Lock;
use WP_Error;
use WeakMap;
use wpdb;

final class Term_Assignment_Lock {

	private static int $scope_sequence = 0;

	/** @var WeakMap<wpdb, array<string, array<string, true>>>|null */
	private static ?WeakMap $closed_scopes = null;
	private Named_Lock $locks;

	public function __construct( private wpdb $wpdb ) {
		$this->locks = new Named_Lock( $wpdb, 5 );
	}

	public static function post_key( int $post_id, string $taxonomy ): string {
		return 'post:' . $post_id . ':' . strtolower( $taxonomy );
	}

	public static function term_key( int $term_id ): string {
		return 'term:' . $term_id;
	}

	public static function creation_key( int $source_term_taxonomy_id, string $language ): string {
		return 'create:' . $source_term_taxonomy_id . ':' . strtolower( $language );
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<int, string>|WP_Error
	 */
	public function acquire( array $keys ): array|WP_Error {
		$keys   = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		$scopes = self::$closed_scopes[ $this->wpdb ] ?? array();
		foreach ( $scopes as $allowed ) {
			if ( array() !== array_diff( $keys, array_keys( $allowed ) ) ) {
				return new WP_Error( 'pwmlang_assignment_scope', __( 'A nested taxonomy assignment attempted to leave the active synchronization scope.', 'presswow-multilanguage' ), array( 'status' => 409 ) );
			}
		}
		sort( $keys, SORT_STRING );
		if ( array() !== $scopes ) {
			return $keys;
		}
		$acquired = array();
		foreach ( $keys as $key ) {
			if ( ! $this->locks->acquire( 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 ) ) ) {
				$this->release( $acquired );
				return new WP_Error( 'pwmlang_assignment_busy', __( 'Another language or taxonomy assignment change is in progress. Please retry.', 'presswow-multilanguage' ), array( 'status' => 409 ) );
			}
			$acquired[] = $key;
		}
		return $keys;
	}

	/** @param array<int, string> $keys */
	public function begin_closed_scope( array $keys ): string {
		$token                              = 'scope-' . ( ++self::$scope_sequence );
		self::$closed_scopes              ??= new WeakMap();
		$scopes                             = self::$closed_scopes[ $this->wpdb ] ?? array();
		$scopes[ $token ]                   = array_fill_keys( array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) ), true );
		self::$closed_scopes[ $this->wpdb ] = $scopes;
		return $token;
	}

	public function borrows_closed_scope(): bool {
		return isset( self::$closed_scopes[ $this->wpdb ] );
	}

	public function end_closed_scope( string $token ): void {
		if ( null === self::$closed_scopes || ! isset( self::$closed_scopes[ $this->wpdb ] ) ) {
			return;
		}
		$scopes = self::$closed_scopes[ $this->wpdb ];
		unset( $scopes[ $token ] );
		if ( array() === $scopes ) {
			unset( self::$closed_scopes[ $this->wpdb ] );
		} else {
			self::$closed_scopes[ $this->wpdb ] = $scopes;
		}
	}

	/** @param array<int, string> $keys */
	public function release( array $keys ): void {
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		rsort( $keys, SORT_STRING );
		foreach ( $keys as $key ) {
			$this->locks->release( 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 ) );
		}
	}

	public function release_all(): void {
		$this->locks->release_all();
	}
}
