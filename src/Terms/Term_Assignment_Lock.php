<?php
/**
 * Cross-request taxonomy-assignment serialization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Terms;

use WP_Error;
use WeakMap;
use wpdb;

/**
 * Owns one globally ordered family of post, term, and creator named locks.
 */
final class Term_Assignment_Lock {
	private static int $scope_sequence = 0;

	/** @var WeakMap<wpdb, array<string, array<string, true>>>|null */
	private static ?WeakMap $closed_scopes = null;

	/**
	 * @var array<string,int>
	 */
	private array $held = array();

	public function __construct( private wpdb $wpdb ) {}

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
	 * Acquire a complete logical scope in stable order.
	 *
	 * @param array<int,string> $keys Logical lock keys.
	 * @return array<int,string>|WP_Error Acquired normalized keys.
	 */
	public function acquire( array $keys ): array|WP_Error {
		$keys   = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		$scopes = null !== self::$closed_scopes && isset( self::$closed_scopes[ $this->wpdb ] )
		? self::$closed_scopes[ $this->wpdb ]
		: array();
		foreach ( $scopes as $allowed ) {
			if ( array() !== array_diff( $keys, array_keys( $allowed ) ) ) {
				return new WP_Error(
					'pwmlang_assignment_scope',
					__( 'A nested taxonomy assignment attempted to leave the active synchronization scope.', 'presswow-multilanguage' ),
					array( 'status' => 409 )
				);
			}
		}
		sort( $keys, SORT_STRING );
		if ( array() !== $scopes ) {
			return $keys;
		}
		$acquired = array();
		foreach ( $keys as $key ) {
			$name  = $this->name( $key );
			$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( '1' !== (string) $this->wpdb->get_var( $query ) ) {
				$this->release( $acquired );
				return new WP_Error(
					'pwmlang_assignment_busy',
					__( 'Another language or taxonomy assignment change is in progress. Please retry.', 'presswow-multilanguage' ),
					array( 'status' => 409 )
				);
			}
			$this->held[ $name ] = ( $this->held[ $name ] ?? 0 ) + 1;
			$acquired[]          = $key;
		}

		return $keys;
	}

	/**
	 * Prevent every assignment-lock instance on this database connection from expanding beyond a fixed union.
	 *
	 * The caller must already hold the complete union before activating the scope.
	 *
	 * @param array<int, string> $keys Allowed logical lock keys.
	 */
	public function begin_closed_scope( array $keys ): string {
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ) ) ) );
		++self::$scope_sequence;
		$token                              = 'scope-' . self::$scope_sequence;
		$scopes                             = null !== self::$closed_scopes && isset( self::$closed_scopes[ $this->wpdb ] )
		? self::$closed_scopes[ $this->wpdb ]
		: array();
		$scopes[ $token ]                   = array_fill_keys( $keys, true );
		self::$closed_scopes              ??= new WeakMap();
		self::$closed_scopes[ $this->wpdb ] = $scopes;

		return $token;
	}

	public function borrows_closed_scope(): bool {
		return null !== self::$closed_scopes && isset( self::$closed_scopes[ $this->wpdb ] );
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

	/**
	 * @param array<int,string> $keys Logical lock keys.
	 */
	public function release( array $keys ): void {
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		rsort( $keys, SORT_STRING );
		foreach ( $keys as $key ) {
			$name = $this->name( $key );
			if ( ! isset( $this->held[ $name ] ) ) {
				continue;
			}
			$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $query );
			--$this->held[ $name ];
			if ( 1 > $this->held[ $name ] ) {
				unset( $this->held[ $name ] );
			}
		}
	}

	public function release_all(): void {
		foreach ( $this->held as $name => $count ) {
			$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
			while ( 0 < $count ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				$this->wpdb->get_var( $query );
				--$count;
			}
		}
		$this->held = array();
	}

	private function name( string $key ): string {
		return 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 );
	}
}
