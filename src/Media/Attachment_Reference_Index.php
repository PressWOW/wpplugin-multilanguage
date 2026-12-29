<?php
/**
 * Durable attachment physical-reference index and upload-path resolver.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\{Named_Lock, Schema};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use wpdb;

final class Attachment_Reference_Index implements Hookable {

	public const VERSION           = '1';
	public const VERSION_OPTION    = 'pwmlang_attachment_reference_index_version';
	public const GENERATION_OPTION = 'pwmlang_attachment_reference_index_generation';
	public const META_KEYS         = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_original_image' );

	private Named_Lock $locks;
	private string $table;
	private ?Closure $before_complete;
	private string $basedir          = '';
	private ?string $resolved_base   = null;
	private bool $resolved_base_init = false;

	public function __construct( private wpdb $wpdb, Schema $schema, private ?Content_Mode_Registry $modes = null, ?callable $before_complete = null ) {
		$this->locks           = new Named_Lock( $wpdb, 5 );
		$this->table           = $schema->plugin_table( 'attachment_file_references' );
		$this->before_complete = null === $before_complete ? null : Closure::fromCallable( $before_complete );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'initialize' ), 2, 0 );
	}

	public function register_index_hooks(): void {
		add_action( 'add_attachment', array( $this, 'attachment_added' ) );
		add_action( 'added_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'deleted_post', array( $this, 'delete_index_rows' ), PHP_INT_MAX - 1, 2 );
	}

	public function initialize( ?callable $before_complete = null ): void {
		if ( ! $this->is_active() || self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		$generation = $this->generation();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		if ( 0 < (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s LIMIT 1', $this->wpdb->posts, 'attachment' ) ) ) {
			delete_option( self::VERSION_OPTION );
			return;
		}
		$hook = $before_complete ?? $this->before_complete;
		if ( null !== $hook ) {
			$hook();
		}
		$this->complete_generation( $generation );
	}

	public function attachment_added( mixed $attachment_id ): void {
		if ( $this->is_active() && is_numeric( $attachment_id ) && 0 < (int) $attachment_id ) {
			$this->index_attachment( (int) $attachment_id );
		}
	}

	public function metadata_changed( mixed $meta_id, mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id, $value );
		if ( $this->is_active() && is_numeric( $object_id ) && is_string( $meta_key ) && in_array( $meta_key, self::META_KEYS, true ) && 'attachment' === get_post_type( (int) $object_id ) ) {
			$this->index_attachment( (int) $object_id );
		}
	}

	public function delete_index_rows( mixed $post_id, mixed $post = null ): void {
		if ( $this->is_active() && is_numeric( $post_id ) && $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			$this->delete_attachment( (int) $post_id );
		}
	}

	public function normalize( string $path ): ?string {
		$base = $this->resolved_base();
		if ( null === $base || '' === $path || wp_is_stream( $path ) ) {
			return null;
		}
		$full       = str_starts_with( $path, '/' ) ? $path : trailingslashit( $this->basedir ) . $path;
		$real       = realpath( $full );
		$normalized = false === $real ? self::lexical_path( $full ) : wp_normalize_path( $real );
		return null !== $normalized && str_starts_with( $normalized, trailingslashit( $base ) ) ? $normalized : null;
	}

	public function relative( string $path ): ?string {
		$normalized = $this->normalize( $path );
		$base       = $this->resolved_base();
		return null === $normalized || null === $base ? null : ltrim( substr( $normalized, strlen( trailingslashit( $base ) ) ), '/' );
	}

	/** @return array<int, string> */
	public function paths_for_attachment( int $attachment_id ): array {
		return array_values( array_unique( $this->attachment_paths( $attachment_id, self::META_KEYS, true ) ) );
	}

	/** @return array<string, int> */
	public function deletion_path_occurrences( int $attachment_id ): array {
		return array_count_values( $this->attachment_paths( $attachment_id, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ), false ) );
	}

	/**
	 * @param array<string, int> $core_paths
	 * @return array<int, string>
	 */
	public function explicit_deletion_paths( int $attachment_id, array $core_paths ): array {
		return array_values( array_unique( array_filter( $this->attachment_paths( $attachment_id, array( '_wp_original_image', '_thumb' ), true ), static fn( string $path ): bool => ! isset( $core_paths[ $path ] ) ) ) );
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array<int, string>
	 */
	public function paths_from_decoded_value( string $key, mixed $value, string $attached, array $metadata ): array {
		$dir = dirname( is_string( $metadata['file'] ?? null ) ? $metadata['file'] : $attached );
		return array_values( array_unique( array_filter( array_map( array( $this, 'normalize' ), self::extract_relative_paths( $key, $value, $dir, true ) ), 'is_string' ) ) );
	}

	public function decode_meta_value( string $value ): mixed {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contain malformed legacy serialization warnings.
		set_error_handler( static fn(): bool => true );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Legacy core metadata, classes disabled.
			$decoded = unserialize( $value, array( 'allowed_classes' => false ) );
		} finally {
			restore_error_handler();
		}
		return ( false === $decoded && 'b:0;' !== $value ) || ( ! is_array( $decoded ) && ! is_scalar( $decoded ) && null !== $decoded ) ? $value : $decoded;
	}

	public function delete_attachment( int $attachment_id ): void {
		$this->wpdb->delete( $this->table, array( 'attachment_id' => $attachment_id ), array( '%d' ) );
	}

	/**
	 * @param array<int, string> $paths
	 * @return array<string, bool>
	 */
	public function referenced_paths( array $paths, ?int $excluded_attachment_id = null ): array {
		$paths    = array_values( array_unique( $paths ) );
		$snapshot = array_fill_keys( $paths, false );
		$relative = array();
		foreach ( $paths as $candidate ) {
			$upload_path = $this->relative( $candidate );
			if ( null !== $upload_path ) {
				$relative[ hash( 'sha256', $upload_path ) ] = array( $candidate, $upload_path );
			}
		}
		if ( array() === $relative ) {
			return $snapshot;
		}
		$args = array_merge( array( $this->table, $this->wpdb->posts ), array_keys( $relative ), null === $excluded_attachment_id ? array() : array( $excluded_attachment_id ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded candidate path hashes.
		foreach ( $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT reference.path_hash, reference.path FROM %i AS reference INNER JOIN %i AS attachment ON attachment.ID = reference.attachment_id WHERE attachment.post_type = \'attachment\' AND reference.path_hash IN (' . implode( ', ', array_fill( 0, count( $relative ), '%s' ) ) . ')' . ( null === $excluded_attachment_id ? '' : ' AND reference.attachment_id <> %d' ), ...$args ), ARRAY_A ) as $row ) {
			$hash = (string) $row['path_hash'];
			if ( isset( $relative[ $hash ] ) && (string) $row['path'] === $relative[ $hash ][1] ) {
				$snapshot[ $relative[ $hash ][0] ] = true;
			}
		}
		return $snapshot;
	}

	public function index_attachment( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id ) && (bool) $this->locks->run(
			'pwmlang_media_index_' . md5( $this->wpdb->prefix . '|' . $attachment_id ),
			fn(): bool => $this->rebuild_attachment_index( $attachment_id ),
			function (): bool {
				$this->mark_incomplete();
				return false;
			}
		);
	}

	public function generation(): int {
		return max( 0, (int) get_option( self::GENERATION_OPTION, 0 ) );
	}

	public function mark_incomplete(): void {
		$this->locks->run( 'pwmlang_media_index_state_' . md5( $this->wpdb->prefix ), fn(): bool => $this->bump_generation(), fn(): bool => $this->bump_generation() );
	}

	public function complete_generation( int $generation ): bool {
		return (bool) $this->locks->run(
			'pwmlang_media_index_state_' . md5( $this->wpdb->prefix ),
			function () use ( $generation ): bool {
				if ( $generation !== $this->generation() ) {
					return false;
				}
				update_option( self::VERSION_OPTION, self::VERSION, false );
				if ( $generation !== $this->generation() ) {
					delete_option( self::VERSION_OPTION );
					return false;
				}
				return true;
			},
			fn(): bool => $this->bump_generation()
		);
	}

	private function is_active(): bool {
		return null === $this->modes || $this->modes->is_linked_post_type( 'attachment' );
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<int, string>
	 */
	private function attachment_paths( int $attachment_id, array $keys, bool $include_extra ): array {
		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$raw      = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$meta     = is_array( $raw ) ? $raw : array();
		$dir      = dirname( is_string( $meta['file'] ?? null ) ? $meta['file'] : $attached );
		$relative = array();
		foreach ( $keys as $key ) {
			$val      = '_wp_attached_file' === $key ? $attached : ( '_wp_attachment_metadata' === $key ? $meta : ( '_thumb' === $key ? ( $meta['thumb'] ?? '' ) : get_post_meta( $attachment_id, $key, true ) ) );
			$relative = array_merge( $relative, self::extract_relative_paths( $key, $val, $dir, $include_extra ) );
		}
		return array_values( array_filter( array_map( array( $this, 'normalize' ), $relative ), 'is_string' ) );
	}

	/** @return array<int, string> */
	private static function extract_relative_paths( string $key, mixed $value, string $dir, bool $include_extra ): array {
		if ( in_array( $key, array( '_wp_attached_file', '_wp_original_image', '_thumb' ), true ) ) {
			return is_string( $value ) && '' !== $value ? array( '_wp_attached_file' === $key ? $value : path_join( $dir, $value ) ) : array();
		}
		if ( ! is_array( $value ) || ! in_array( $key, array( '_wp_attachment_backup_sizes', '_wp_attachment_metadata' ), true ) ) {
			return array();
		}
		$meta_dir = '_wp_attachment_metadata' === $key && is_string( $value['file'] ?? null ) ? dirname( $value['file'] ) : $dir;
		$relative = $include_extra && '_wp_attachment_metadata' === $key && is_string( $value['file'] ?? null ) ? array( $value['file'] ) : array();
		foreach ( '_wp_attachment_backup_sizes' === $key ? $value : ( is_array( $value['sizes'] ?? null ) ? $value['sizes'] : array() ) as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$relative[] = path_join( $meta_dir, $size['file'] );
			}
		}
		if ( '_wp_attachment_metadata' === $key ) {
			foreach ( $include_extra ? array( 'original_image', 'thumb' ) : array( 'original_image' ) as $field ) {
				if ( is_string( $value[ $field ] ?? null ) && '' !== $value[ $field ] ) {
					$relative[] = path_join( $meta_dir, $value[ $field ] );
				}
			}
		}
		return $relative;
	}

	private function rebuild_attachment_index( int $attachment_id ): bool {
		$ph     = implode( ', ', array_fill( 0, count( self::META_KEYS ), '%s' ) );
		$values = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Fixed metadata key allowlist.
		foreach ( $this->wpdb->get_results( $this->wpdb->prepare( "SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ({$ph})", $this->wpdb->postmeta, $attachment_id, ...self::META_KEYS ), ARRAY_A ) as $row ) {
			$values[ (string) $row['meta_key'] ][] = $this->decode_meta_value( (string) $row['meta_value'] );
		}
		$attached   = is_string( $values['_wp_attached_file'][0] ?? null ) ? $values['_wp_attached_file'][0] : '';
		$metadata   = is_array( $values['_wp_attachment_metadata'][0] ?? null ) ? $values['_wp_attachment_metadata'][0] : array();
		$dir        = dirname( is_string( $metadata['file'] ?? null ) ? $metadata['file'] : $attached );
		$references = array();
		foreach ( $values as $key => $key_values ) {
			foreach ( $key_values as $value ) {
				foreach ( self::extract_relative_paths( $key, $value, $dir, true ) as $candidate ) {
					$relative = $this->relative( $candidate );
					if ( null !== $relative ) {
						$references[ hash( 'sha256', $relative ) ] = $relative;
					}
				}
			}
		}
		if ( array() === $references ) {
			$result = $this->wpdb->delete( $this->table, array( 'attachment_id' => $attachment_id ), array( '%d' ) );
		} else {
			$tuples = implode( ', ', array_fill( 0, count( $references ), '(%d, %s, %s)' ) );
			$args   = array( $this->table );
			foreach ( $references as $hash => $relative ) {
				array_push( $args, $attachment_id, $hash, $relative );
			}
			$hashes = implode( ', ', array_fill( 0, count( $references ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded tuple placeholders.
			$ok = false !== $this->wpdb->query( $this->wpdb->prepare( "INSERT INTO %i (attachment_id, path_hash, path) VALUES {$tuples} ON DUPLICATE KEY UPDATE path = VALUES(path)", ...$args ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded hash placeholders.
			$result = $ok ? $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM %i WHERE attachment_id = %d AND path_hash NOT IN ({$hashes})", $this->table, $attachment_id, ...array_keys( $references ) ) ) : false;
		}
		if ( false === $result ) {
			$this->mark_incomplete();
		}
		return false !== $result;
	}

	private function resolved_base(): ?string {
		if ( ! $this->resolved_base_init ) {
			$this->resolved_base_init = true;
			$this->basedir            = wp_normalize_path( (string) wp_get_upload_dir()['basedir'] );
			$real                     = '' === $this->basedir ? false : realpath( $this->basedir );
			$this->resolved_base      = '' === $this->basedir ? null : ( false === $real ? self::lexical_path( $this->basedir ) : wp_normalize_path( $real ) );
		}
		return $this->resolved_base;
	}

	private static function lexical_path( string $path ): ?string {
		$stack = array();
		foreach ( explode( '/', wp_normalize_path( $path ) ) as $part ) {
			if ( '..' === $part ) {
				if ( array() === $stack ) {
					return null;
				}
				array_pop( $stack );
			} elseif ( '' !== $part && '.' !== $part ) {
				$stack[] = $part;
			}
		}
		return '/' . implode( '/', $stack );
	}

	private function bump_generation(): bool {
		update_option( self::GENERATION_OPTION, $this->generation() + 1, false );
		delete_option( self::VERSION_OPTION );
		return false;
	}
}
