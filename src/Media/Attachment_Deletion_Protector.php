<?php
/**
 * Reference-aware attachment file deletion.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\{After_Commit_Publications, Named_Lock};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use wpdb;

final class Attachment_Deletion_Protector implements Hookable {

	private Named_Lock $locks;
	private ?int $reference_context = null;
	/** @var array<string, int> */
	private array $occurrences = array();
	/** @var array<int, int> */
	private array $core_queue = array();
	/** @var array<int, array{0: bool, 1: array<int, string>, 2: array<int, string>|null, 3: array<string, bool>|null, 4: array<string, int>, 5: string|null}> */
	private array $sessions = array();

	public function __construct( private wpdb $database, private Attachment_Reference_Index $references, private ?Content_Mode_Registry $modes = null ) {
		$this->locks = new Named_Lock( $database, 5 );
	}

	public function register_hooks(): void {
		add_filter( 'pre_delete_attachment', array( $this, 'prepare_deletion' ), PHP_INT_MIN, 3 );
		add_action( 'delete_attachment', array( $this, 'capture_deletion' ), 1, 2 );
		$this->references->register_index_hooks();
		add_action( 'deleted_post', array( $this, 'finalize_deletion' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_delete_file', array( $this, 'delete_or_preserve' ), PHP_INT_MIN );
	}

	public static function lock_name( string $table_prefix, string $normalized_path ): string {
		return 'pwmlang_media_delete_' . md5( $table_prefix . '|' . $normalized_path );
	}

	public function retain_path( string $path, int $occurrences = 1 ): bool {
		if ( ! isset( $this->occurrences[ $path ] ) && ! $this->locks->acquire( self::lock_name( $this->database->prefix, $path ) ) ) {
			return false;
		}
		$this->occurrences[ $path ] = ( $this->occurrences[ $path ] ?? 0 ) + max( 1, $occurrences );
		return true;
	}

	public function reservation_count( string $path ): int {
		return $this->occurrences[ $path ] ?? 0;
	}

	public function release_path( string $path ): void {
		if ( ! isset( $this->occurrences[ $path ] ) || 0 < --$this->occurrences[ $path ] ) {
			return;
		}
		unset( $this->occurrences[ $path ] );
		$this->locks->release( self::lock_name( $this->database->prefix, $path ) );
	}

	public function prepare_deletion( mixed $delete, mixed $post = null, mixed $force_delete = false ): mixed {
		unset( $force_delete );
		return ! $this->is_active() || null !== $delete || ! $post instanceof WP_Post || ( $this->sessions[ $post->ID ][0] ?? false ) ? $delete : ( $this->acquire_session( $post->ID, true ) ? $delete : false );
	}

	public function capture_deletion( mixed $attachment_id, mixed $post = null ): void {
		unset( $post );
		if ( $this->is_active() && is_numeric( $attachment_id ) && ! ( $this->sessions[ (int) $attachment_id ][0] ?? false ) ) {
			$this->acquire_session( (int) $attachment_id, false );
		}
	}

	public function finalize_deletion( mixed $post_id, mixed $post = null ): void {
		if ( ! $this->is_active() || ! is_numeric( $post_id ) || ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}
		$id                      = (int) $post_id;
		$previous_context        = $this->reference_context;
		$this->reference_context = $id;
		try {
			$explicit = $this->sessions[ $id ][1] ?? array();
			if ( isset( $this->sessions[ $id ] ) ) {
				$this->sessions[ $id ][1] = array();
				if ( ! $this->sessions[ $id ][0] && null === $this->sessions[ $id ][2] ) {
					unset( $this->sessions[ $id ] );
				}
			}
			array_map( array( $this, 'delete_or_preserve' ), $explicit );
		} finally {
			$this->reference_context = $previous_context;
		}
	}

	public function delete_or_preserve( mixed $file ): mixed {
		$path = array() !== $this->occurrences && $this->is_active() && is_string( $file ) ? $this->references->normalize( $file ) : null;
		if ( null === $path || 1 > $this->reservation_count( $path ) ) {
			return $file;
		}
		$previous_context        = $this->reference_context;
		$id                      = $this->core_queue[0] ?? null;
		$this->reference_context = $id ?? $previous_context;
		try {
			$finished = null;
			if ( null !== $id && isset( $this->sessions[ $id ] ) ) {
				if ( $this->sessions[ $id ][5] === $path ) {
					foreach ( $this->sessions[ $id ][4] as $candidate => $remaining ) {
						while ( $candidate !== $path && 0 < $remaining && 0 < $this->reservation_count( $candidate ) ) {
							$this->resolve_occurrence( $candidate );
							--$remaining;
						}
					}
					array_shift( $this->core_queue );
					$this->sessions[ $id ][0] = false;
					$this->sessions[ $id ][4] = array();
					$this->sessions[ $id ][5] = null;
					$finished                 = $id;
				} elseif ( 0 < ( $this->sessions[ $id ][4][ $path ] ?? 0 ) ) {
					--$this->sessions[ $id ][4][ $path ];
				}
			}
			$result = $this->resolve_occurrence( $path );
			if ( null !== $finished ) {
				$this->sessions[ $finished ][2] = null;
				$this->sessions[ $finished ][3] = null;
			}
			return $result;
		} finally {
			$this->reference_context = $previous_context;
		}
	}

	public function release_all(): void {
		$this->locks->release_all();
		$this->occurrences       = array();
		$this->core_queue        = array();
		$this->sessions          = array();
		$this->reference_context = null;
	}

	public function path_is_referenced( string $path ): bool {
		$id = $this->reference_context;
		return $this->is_path_referenced( $path, $id, null === $id ? null : ( $this->sessions[ $id ][2] ?? null ) );
	}

	private function is_active(): bool {
		return null === $this->modes || $this->modes->is_linked_post_type( 'attachment' );
	}

	private function acquire_session( int $attachment_id, bool $abort_on_lock_failure ): bool {
		$core     = $this->references->deletion_path_occurrences( $attachment_id );
		$explicit = $this->references->explicit_deletion_paths( $attachment_id, $core );
		$all      = $core;
		foreach ( $explicit as $path ) {
			$all[ $path ] = ( $all[ $path ] ?? 0 ) + 1;
		}
		ksort( $all );
		$retained = array();
		foreach ( $all as $path => $occurrences ) {
			if ( $this->retain_path( $path, $occurrences ) ) {
				$retained[ $path ] = $occurrences;
			} elseif ( $abort_on_lock_failure ) {
				foreach ( $retained as $held => $count ) {
					for ( $i = 0; $i < $count; ++$i ) {
						$this->release_path( $held );
					}
				}
				return false;
			}
		}
		$main                             = $this->references->normalize( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		$this->sessions[ $attachment_id ] = array( true, $explicit, array_keys( $all ), null, null === $main ? array() : $core, $main );
		if ( null !== $main ) {
			$this->core_queue[] = $attachment_id;
		}
		return true;
	}

	private function resolve_occurrence( string $path ): string {
		$id = $this->reference_context;
		try {
			if ( 1 < $this->reservation_count( $path ) ) {
				return '';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact, locked, upload-confined final reference.
			$deleted = ! $this->is_path_referenced( $path, $id, null === $id ? null : ( $this->sessions[ $id ][2] ?? null ) ) && ( ( ! is_file( $path ) && ! is_link( $path ) ) || unlink( $path ) );
			After_Commit_Publications::dispatch_action( $deleted ? 'pwmlang_attachment_file_deleted' : 'pwmlang_attachment_file_preserved', array( $path ) );
			return '';
		} finally {
			$this->release_path( $path );
		}
	}

	/** @param array<int, string>|null $reference_paths */
	private function is_path_referenced( string $path, ?int $attachment_id = null, ?array $reference_paths = null ): bool {
		$normalized = $this->references->normalize( $path );
		if ( null === $normalized || Attachment_Reference_Index::VERSION !== get_option( Attachment_Reference_Index::VERSION_OPTION ) ) {
			return true;
		}
		if ( null !== $attachment_id && null !== $reference_paths && isset( $this->sessions[ $attachment_id ] ) ) {
			$this->sessions[ $attachment_id ][3] ??= $this->references->referenced_paths( $reference_paths, $attachment_id );
			return $this->sessions[ $attachment_id ][3][ $normalized ] ?? false;
		}
		return $this->references->referenced_paths( array( $normalized ) )[ $normalized ] ?? false;
	}
}
