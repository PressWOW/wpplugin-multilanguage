<?php
/**
 * Durable attachment physical-reference index and upload-path resolver.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Schema;
use WP_Post;
use wpdb;

/**
 * Resolves upload-confined attachment paths and maintains the exact-path reference index.
 */
final class Attachment_Reference_Index implements Hookable {

	public const VERSION = '1';

	public const VERSION_OPTION    = 'pwmlang_attachment_reference_index_version';
	public const GENERATION_OPTION = 'pwmlang_attachment_reference_index_generation';

	public const META_KEYS = array(
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
		'_wp_original_image',
	);

	private string $basedir = '';

	public function __construct(
		private wpdb $wpdb,
		private Schema $schema
	) {}

	public function register_hooks(): void {
		add_action( 'add_attachment', array( $this, 'attachment_added' ) );
		add_action( 'added_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'metadata_changed' ), 10, 4 );
		add_action( 'deleted_post', array( $this, 'delete_index_rows' ), PHP_INT_MAX - 1, 2 );
	}

	public function attachment_added( mixed $attachment_id ): void {
		if ( is_numeric( $attachment_id ) && 0 < (int) $attachment_id ) {
			$this->index_attachment( (int) $attachment_id );
		}
	}

	public function metadata_changed( mixed $meta_id, mixed $object_id = 0, mixed $meta_key = '', mixed $value = null ): void {
		unset( $meta_id, $value );
		if ( ! is_numeric( $object_id ) || ! is_string( $meta_key ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( $this->supports_meta_key( $meta_key ) && 'attachment' === get_post_type( $object_id ) ) {
			$this->index_attachment( $object_id );
		}
	}

	public function delete_index_rows( mixed $post_id, mixed $post = null ): void {
		if ( is_numeric( $post_id ) && $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			$this->delete_attachment( (int) $post_id );
		}
	}

	public function supports_meta_key( string $key ): bool {
		return in_array( $key, self::META_KEYS, true );
	}

	/**
	 * Normalize an existing or future upload path without permitting traversal.
	 */
	public function normalize( string $path ): ?string {
		$basedir = $this->upload_basedir();
		if ( '' === $basedir || '' === $path || wp_is_stream( $path ) ) {
			return null;
		}
		if ( ! str_starts_with( $path, '/' ) ) {
			$path = trailingslashit( $basedir ) . $path;
		}

		$real_base  = realpath( $basedir );
		$real_path  = realpath( $path );
		$base       = false === $real_base ? $this->lexical_path( $basedir ) : wp_normalize_path( $real_base );
		$normalized = false === $real_path ? $this->lexical_path( $path ) : wp_normalize_path( $real_path );
		if ( null === $base || null === $normalized || ! str_starts_with( $normalized, trailingslashit( $base ) ) ) {
			return null;
		}

		return $normalized;
	}

	public function relative( string $path ): ?string {
		$normalized = $this->normalize( $path );
		$basedir    = $this->normalize( trailingslashit( $this->upload_basedir() ) . '.pwmlang-path-anchor' );
		if ( null === $normalized ) {
			return null;
		}
		$base = null === $basedir ? trailingslashit( wp_normalize_path( $this->upload_basedir() ) ) : trailingslashit( dirname( $basedir ) );
		if ( ! str_starts_with( $normalized, $base ) ) {
			return null;
		}

		return ltrim( substr( $normalized, strlen( $base ) ), '/' );
	}

	/**
	 * @return array<int, string>
	 */
	public function paths_for_attachment( int $attachment_id ): array {
		$paths = array();
		foreach ( self::META_KEYS as $key ) {
			$value = get_post_meta( $attachment_id, $key, true );
			$paths = array_merge( $paths, $this->paths_from_value( $attachment_id, $key, $value ) );
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Count the callbacks core is expected to issue, retaining duplicate paths.
	 *
	 * @return array<string, int>
	 */
	public function deletion_path_occurrences( int $attachment_id ): array {
		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$backups  = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$meta     = is_array( $metadata ) ? $metadata : array();
		$base     = is_string( $meta['file'] ?? null ) ? $meta['file'] : $attached;
		$relative = array( $attached );
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$relative[] = path_join( dirname( $base ), $size['file'] );
			}
		}
		if ( is_string( $meta['original_image'] ?? null ) && '' !== $meta['original_image'] ) {
			$relative[] = path_join( dirname( $base ), $meta['original_image'] );
		}
		foreach ( is_array( $backups ) ? $backups : array() as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$relative[] = path_join( dirname( $base ), $size['file'] );
			}
		}

		$paths = array();
		foreach ( $relative as $candidate ) {
			$path = $this->normalize( (string) $candidate );
			if ( null !== $path ) {
				$paths[ $path ] = ( $paths[ $path ] ?? 0 ) + 1;
			}
		}

		return $paths;
	}

	/**
	 * Resolve protected physical paths core does not pass to wp_delete_file().
	 *
	 * @param array<string, int> $core_paths Core callback occurrences.
	 * @return array<int, string>
	 */
	public function explicit_deletion_paths( int $attachment_id, array $core_paths ): array {
		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$meta     = is_array( $metadata ) ? $metadata : array();
		$base     = is_string( $meta['file'] ?? null )
		? $meta['file']
		: $attached;
		$values   = array(
			get_post_meta( $attachment_id, '_wp_original_image', true ),
			$meta['thumb'] ?? null,
		);
		$paths    = array();
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			$path = $this->normalize( path_join( dirname( $base ), $value ) );
			if ( null !== $path && ! isset( $core_paths[ $path ] ) ) {
				$paths[] = $path;
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Resolve one decoded metadata value without issuing context queries.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata context.
	 * @return array<int, string>
	 */
	public function paths_from_decoded_value(
		string $key,
		mixed $value,
		string $attached,
		array $metadata
	): array {
		$meta_file = is_string( $metadata['file'] ?? null ) ? $metadata['file'] : $attached;
		$directory = dirname( $meta_file );
		$relative  = array();

		if ( '_wp_attached_file' === $key && is_string( $value ) ) {
			$relative[] = $value;
		} elseif ( '_wp_attachment_metadata' === $key && is_array( $value ) ) {
			if ( is_string( $value['file'] ?? null ) ) {
				$relative[] = $value['file'];
			}
			foreach ( is_array( $value['sizes'] ?? null ) ? $value['sizes'] : array() as $size ) {
				if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
					$relative[] = path_join( dirname( (string) ( $value['file'] ?? $meta_file ) ), $size['file'] );
				}
			}
			foreach ( array( 'original_image', 'thumb' ) as $name ) {
				if ( is_string( $value[ $name ] ?? null ) ) {
					$relative[] = path_join( dirname( (string) ( $value['file'] ?? $meta_file ) ), $value[ $name ] );
				}
			}
		} elseif ( '_wp_attachment_backup_sizes' === $key && is_array( $value ) ) {
			foreach ( $value as $size ) {
				if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
					$relative[] = path_join( $directory, $size['file'] );
				}
			}
		} elseif ( '_wp_original_image' === $key && is_string( $value ) && '' !== $value ) {
			$relative[] = path_join( $directory, $value );
		}

		$paths = array();
		foreach ( $relative as $candidate ) {
			$normalized = $this->normalize( $candidate );
			if ( null !== $normalized ) {
				$paths[] = $normalized;
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Decode only scalar/array postmeta and reject object materialization.
	 */
	public function decode_meta_value( string $value ): mixed {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contain malformed legacy serialization warnings without global error suppression.
		set_error_handler( static fn(): bool => true );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Legacy core metadata, with all classes disabled and recursive scalar/array validation below.
			$decoded = unserialize( $value, array( 'allowed_classes' => false ) );
		} finally {
			restore_error_handler();
		}
		if ( false === $decoded && 'b:0;' !== $value ) {
			return $value;
		}

		return $this->is_safe_meta_value( $decoded ) ? $decoded : $value;
	}

	public function delete_attachment( int $attachment_id ): void {
		$this->wpdb->delete(
			$this->reference_table(),
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);
	}

	/**
	 * Query a bounded set of exact path hashes through the durable secondary index.
	 *
	 * @param array<int, string> $paths Normalized deletion candidates.
	 * @return array<string, bool>
	 */
	public function referenced_paths( array $paths, ?int $excluded_attachment_id = null ): array {
		$paths    = array_values( array_unique( $paths ) );
		$snapshot = array_fill_keys( $paths, false );
		if ( array() === $paths ) {
			return $snapshot;
		}
		$relative = array();
		foreach ( $paths as $candidate ) {
			$upload_path = $this->relative( $candidate );
			if ( null !== $upload_path ) {
				$relative[ hash( 'sha256', $upload_path ) ] = $candidate;
			}
		}
		if ( array() === $relative ) {
			return $snapshot;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $relative ), '%s' ) );
		$exclude      = null === $excluded_attachment_id ? '' : ' AND reference.attachment_id <> %d';
		$arguments    = array( $this->reference_table(), $this->wpdb->posts, ...array_keys( $relative ) );
		if ( null !== $excluded_attachment_id ) {
			$arguments[] = $excluded_attachment_id;
		}
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Dynamic placeholder count exactly matches the bounded path-hash arguments.
		$query = $this->wpdb->prepare(
			"SELECT reference.attachment_id, reference.path_hash, reference.path
				FROM %i AS reference
				INNER JOIN %i AS attachment ON attachment.ID = reference.attachment_id
				WHERE attachment.post_type = 'attachment'
				AND reference.path_hash IN ({$placeholders}){$exclude}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is derived from bounded candidate paths.
			...$arguments
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( $rows as $row ) {
			$hash = (string) $row['path_hash'];
			if ( isset( $relative[ $hash ] ) && (string) $row['path'] === $this->relative( $relative[ $hash ] ) ) {
				$snapshot[ $relative[ $hash ] ] = true;
			}
		}

		return $snapshot;
	}

	/**
	 * Rebuild one attachment's complete exact physical-reference set.
	 */
	public function index_attachment( int $attachment_id ): bool {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}
		$lock    = 'pwmlang_media_index_' . md5( $this->wpdb->prefix . '|' . $attachment_id );
		$acquire = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $acquire ) ) {
			$this->mark_incomplete();
			return false;
		}
		try {
			return $this->rebuild_attachment_index( $attachment_id );
		} finally {
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
	}

	public function generation(): int {
		return max( 0, (int) get_option( self::GENERATION_OPTION, 0 ) );
	}

	/** Invalidate completeness without allowing a concurrent backfill to overwrite it. */
	public function mark_incomplete(): void {
		$this->with_completeness_lock(
			function (): void {
				update_option( self::GENERATION_OPTION, $this->generation() + 1, false );
				delete_option( self::VERSION_OPTION );
			}
		);
	}

	/** Publish completeness only when no index failure happened during this backfill generation. */
	public function complete_generation( int $generation ): bool {
		return (bool) $this->with_completeness_lock(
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
			}
		);
	}

	/**
	 * Replace one attachment's index while its dedicated lifecycle lock is held.
	 */
	private function rebuild_attachment_index( int $attachment_id ): bool {
		$placeholders = implode( ', ', array_fill( 0, count( self::META_KEYS ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- The metadata key allowlist and placeholder count are fixed together.
		$query = $this->wpdb->prepare(
			"SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed metadata key count.
			$this->wpdb->postmeta,
			$attachment_id,
			...self::META_KEYS
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows   = $this->wpdb->get_results( $query, ARRAY_A );
		$values = array();
		foreach ( $rows as $row ) {
			$values[ (string) $row['meta_key'] ][] = $this->decode_meta_value( (string) $row['meta_value'] );
		}
		$attached_values = $values['_wp_attached_file'] ?? array();
		$metadata_values = $values['_wp_attachment_metadata'] ?? array();
		$attached        = is_string( $attached_values[0] ?? null ) ? $attached_values[0] : '';
		$metadata        = is_array( $metadata_values[0] ?? null ) ? $metadata_values[0] : array();
		$references      = array();
		foreach ( $values as $key => $key_values ) {
			foreach ( $key_values as $value ) {
				foreach ( $this->paths_from_decoded_value( $key, $value, $attached, $metadata ) as $path ) {
					$relative = $this->relative( $path );
					if ( null !== $relative ) {
						$references[ hash( 'sha256', $relative ) ] = $relative;
					}
				}
			}
		}

		foreach ( $references as $hash => $relative ) {
			$insert = $this->wpdb->prepare(
				'INSERT INTO %i (attachment_id, path_hash, path) VALUES (%d, %s, %s) ON DUPLICATE KEY UPDATE path = VALUES(path)',
				$this->reference_table(),
				$attachment_id,
				$hash,
				$relative
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$result = $this->wpdb->query( $insert );
			if ( false === $result ) {
				$this->mark_incomplete();
				return false;
			}
		}

		if ( array() === $references ) {
			$result = $this->wpdb->delete(
				$this->reference_table(),
				array( 'attachment_id' => $attachment_id ),
				array( '%d' )
			);
		} else {
			$hashes = implode( ', ', array_fill( 0, count( $references ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders -- Dynamic placeholder count exactly matches this attachment's bounded path hashes.
			$delete = $this->wpdb->prepare(
				"DELETE FROM %i WHERE attachment_id = %d AND path_hash NOT IN ({$hashes})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is derived from this attachment's bounded paths.
				$this->reference_table(),
				$attachment_id,
				...array_keys( $references )
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$result = $this->wpdb->query( $delete );
		}
		if ( false === $result ) {
			$this->mark_incomplete();
			return false;
		}

		return true;
	}

	/**
	 * @return array<int, string>
	 */
	private function paths_from_value( int $attachment_id, string $key, mixed $value ): array {
		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$metadata = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$metadata = is_array( $metadata ) ? $metadata : array();

		return $this->paths_from_decoded_value( $key, $value, $attached, $metadata );
	}

	private function is_safe_meta_value( mixed $value ): bool {
		if ( is_scalar( $value ) || null === $value ) {
			return true;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! $this->is_safe_meta_value( $item ) ) {
				return false;
			}
		}

		return true;
	}

	private function upload_basedir(): string {
		if ( '' === $this->basedir ) {
			$uploads       = wp_get_upload_dir();
			$this->basedir = wp_normalize_path( (string) $uploads['basedir'] );
		}

		return $this->basedir;
	}

	private function lexical_path( string $path ): ?string {
		$path  = wp_normalize_path( $path );
		$parts = explode( '/', $path );
		$stack = array();
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				if ( array() === $stack ) {
					return null;
				}
				array_pop( $stack );
				continue;
			}
			$stack[] = $part;
		}

		return '/' . implode( '/', $stack );
	}

	private function with_completeness_lock( callable $operation ): mixed {
		$lock    = 'pwmlang_media_index_state_' . md5( $this->wpdb->prefix );
		$acquire = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $acquire ) ) {
			update_option( self::GENERATION_OPTION, $this->generation() + 1, false );
			delete_option( self::VERSION_OPTION );
			return false;
		}
		try {
			return $operation();
		} finally {
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
	}

	private function reference_table(): string {
		return $this->schema->plugin_table( 'attachment_file_references' );
	}
}
