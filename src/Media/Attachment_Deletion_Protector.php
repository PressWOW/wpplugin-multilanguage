<?php
/**
 * Reference-aware attachment file deletion.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use Throwable;
use WP_Post;
use wpdb;

/** Coordinates WordPress deletion hooks, path locks, and final shared-file unlinks. */
final class Attachment_Deletion_Protector implements Hookable {

	/** @var array<string, int> */
	private array $occurrences = array();

	/** @var array<string, true> */
	private array $held = array();

	/** @var array<int, true> */
	private array $prepared = array();

	/** @var array<int, array<int, string>> */
	private array $explicit_paths = array();

	/** @var array<int, array<string, int>> */
	private array $core_occurrences = array();

	/** @var array<int, string> */
	private array $main_paths = array();

	/** @var array<int, int> */
	private array $core_queue = array();

	/** @var array<int, array<int, string>> */
	private array $reference_paths = array();

	/** @var array<int, array<string, bool>> */
	private array $reference_snapshots = array();

	private ?int $reference_context = null;

	public function __construct(
		private wpdb $database,
		private Attachment_Reference_Index $references
	) {
		register_shutdown_function( array( $this, 'release_all' ) );
	}

	public function register_hooks(): void {
		add_filter( 'pre_delete_attachment', array( $this, 'prepare_deletion' ), PHP_INT_MIN, 3 );
		add_action( 'delete_attachment', array( $this, 'capture_deletion' ), 1, 2 );
		$this->references->register_hooks();
		add_action( 'deleted_post', array( $this, 'finalize_deletion' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_delete_file', array( $this, 'delete_or_preserve' ), PHP_INT_MIN );
	}

	public static function lock_name( string $table_prefix, string $normalized_path ): string {
		return 'pwmlang_media_delete_' . md5( $table_prefix . '|' . $normalized_path );
	}

	public function retain_path( string $path, int $occurrences = 1 ): bool {
		$occurrences = max( 1, $occurrences );
		if ( isset( $this->held[ $path ] ) ) {
			$this->occurrences[ $path ] = ( $this->occurrences[ $path ] ?? 0 ) + $occurrences;
			return true;
		}

		$lock  = self::lock_name( $this->database->prefix, $path );
		$query = $this->database->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->database->get_var( $query ) ) {
			return false;
		}
		$this->held[ $path ]        = true;
		$this->occurrences[ $path ] = $occurrences;

		return true;
	}

	public function reservation_count( string $path ): int {
		return $this->occurrences[ $path ] ?? 0;
	}

	public function release_path( string $path ): void {
		$remaining = max( 0, ( $this->occurrences[ $path ] ?? 1 ) - 1 );
		if ( 0 < $remaining ) {
			$this->occurrences[ $path ] = $remaining;
			return;
		}
		unset( $this->occurrences[ $path ] );
		if ( ! isset( $this->held[ $path ] ) ) {
			return;
		}
		unset( $this->held[ $path ] );
		$lock    = self::lock_name( $this->database->prefix, $path );
		$release = $this->database->prepare( 'SELECT RELEASE_LOCK(%s)', $lock );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$this->database->get_var( $release );
	}

	public function prepare_deletion( mixed $delete, mixed $post = null, mixed $force_delete = false ): mixed {
		unset( $force_delete );
		if ( null !== $delete || ! $post instanceof WP_Post || isset( $this->prepared[ $post->ID ] ) ) {
			return $delete;
		}

		return $this->prepare_session( $post->ID ) ? $delete : false;
	}

	public function capture_deletion( mixed $attachment_id, mixed $post = null ): void {
		unset( $post );
		if ( is_numeric( $attachment_id ) ) {
			$attachment_id = (int) $attachment_id;
			if ( ! isset( $this->prepared[ $attachment_id ] ) ) {
				$this->capture_session( $attachment_id );
			}
		}
	}

	public function finalize_deletion( mixed $post_id, mixed $post = null ): void {
		if ( ! is_numeric( $post_id ) || ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}
		$post_id                 = (int) $post_id;
		$previous_context        = $this->reference_context;
		$this->reference_context = $post_id;
		try {
			$explicit = $this->explicit_paths[ $post_id ] ?? array();
			unset( $this->explicit_paths[ $post_id ] );
			foreach ( $explicit as $path ) {
				$this->delete_or_preserve( $path );
			}
		} finally {
			$this->reference_context = $previous_context;
		}
	}

	/**
	 * Atomically recheck attachment metadata and delete under the path lock.
	 *
	 * Core receives an empty path because this protector owns the unlink while
	 * holding the same lock as competing deletion requests.
	 */
	public function delete_or_preserve( mixed $file ): mixed {
		if ( ! is_string( $file ) ) {
			return $file;
		}
		$path = $this->references->normalize( $file );
		if ( null === $path || 1 > $this->reservation_count( $path ) ) {
			return $file;
		}

		$previous_context = $this->reference_context;
		$attachment_id    = $this->current_attachment();
		if ( null !== $attachment_id ) {
			$this->reference_context = $attachment_id;
		}
		try {
			$this->reconcile_before_main_callback( $path );
			$finished = $this->consume_core_callback( $path );
			$result   = $this->resolve_occurrence( $path );
			if ( null !== $finished ) {
				unset( $this->reference_paths[ $finished ], $this->reference_snapshots[ $finished ] );
			}

			return $result;
		} finally {
			$this->reference_context = $previous_context;
		}
	}

	public function release_all(): void {
		foreach ( array_keys( $this->held ) as $path ) {
			$this->occurrences[ $path ] = 1;
			$this->release_path( $path );
		}
		$this->prepared            = array();
		$this->explicit_paths      = array();
		$this->core_occurrences    = array();
		$this->main_paths          = array();
		$this->core_queue          = array();
		$this->reference_paths     = array();
		$this->reference_snapshots = array();
		$this->reference_context   = null;
	}

	/** Exact indexed reference lookup includes ungrouped and damaged groups. */
	public function path_is_referenced( string $path ): bool {
		$attachment_id   = $this->reference_context;
		$reference_paths = null === $attachment_id ? null : ( $this->reference_paths[ $attachment_id ] ?? null );

		return $this->is_path_referenced( $path, $attachment_id, $reference_paths );
	}

	private function prepare_session( int $attachment_id ): bool {
		$core     = $this->references->deletion_path_occurrences( $attachment_id );
		$explicit = $this->references->explicit_deletion_paths( $attachment_id, $core );
		$all      = $core;
		foreach ( $explicit as $path ) {
			$all[ $path ] = ( $all[ $path ] ?? 0 ) + 1;
		}
		ksort( $all );

		$retained = array();
		foreach ( $all as $path => $occurrences ) {
			if ( ! $this->retain_path( $path, $occurrences ) ) {
				$this->release_retained( $retained );
				return false;
			}
			$retained[ $path ] = $occurrences;
		}
		$this->remember( $attachment_id, $core, $explicit, array_keys( $all ) );

		return true;
	}

	private function capture_session( int $attachment_id ): void {
		$core     = $this->references->deletion_path_occurrences( $attachment_id );
		$explicit = $this->references->explicit_deletion_paths( $attachment_id, $core );
		$all      = $core;
		foreach ( $explicit as $path ) {
			$all[ $path ] = ( $all[ $path ] ?? 0 ) + 1;
		}
		foreach ( $all as $path => $occurrences ) {
			$this->retain_path( $path, $occurrences );
		}
		$this->remember( $attachment_id, $core, $explicit, array_keys( $all ) );
	}

	private function current_attachment(): ?int {
		$attachment_id = $this->core_queue[0] ?? null;

		return is_int( $attachment_id ) ? $attachment_id : null;
	}

	private function reconcile_before_main_callback( string $path ): void {
		$attachment_id = $this->current_attachment();
		if ( null === $attachment_id || ( $this->main_paths[ $attachment_id ] ?? null ) !== $path ) {
			return;
		}
		foreach ( $this->core_occurrences[ $attachment_id ] ?? array() as $candidate => $remaining ) {
			if ( $candidate === $path ) {
				continue;
			}
			for ( $index = 0; $index < $remaining; ++$index ) {
				if ( 1 > $this->reservation_count( $candidate ) ) {
					break;
				}
				$this->resolve_occurrence( $candidate );
			}
			$this->core_occurrences[ $attachment_id ][ $candidate ] = 0;
		}
	}

	private function consume_core_callback( string $path ): ?int {
		$attachment_id = $this->current_attachment();
		if ( null === $attachment_id ) {
			return null;
		}
		$remaining = $this->core_occurrences[ $attachment_id ][ $path ] ?? 0;
		if ( 0 < $remaining ) {
			$this->core_occurrences[ $attachment_id ][ $path ] = $remaining - 1;
		}
		if ( ( $this->main_paths[ $attachment_id ] ?? null ) !== $path ) {
			return null;
		}
		array_shift( $this->core_queue );
		unset(
			$this->core_occurrences[ $attachment_id ],
			$this->main_paths[ $attachment_id ],
			$this->prepared[ $attachment_id ]
		);

		return $attachment_id;
	}

	private function resolve_occurrence( string $path ): string {
		$attachment_id   = $this->reference_context;
		$reference_paths = null === $attachment_id ? null : ( $this->reference_paths[ $attachment_id ] ?? null );

		try {
			if ( 1 < $this->reservation_count( $path ) ) {
				return '';
			}
			if ( $this->is_path_referenced( $path, $attachment_id, $reference_paths ) ) {
				$this->publish( 'pwmlang_attachment_file_preserved', $path );
				return '';
			}

			$deleted = true;
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact, locked, upload-confined final reference.
				$deleted = unlink( $path );
			}
			if ( ! $deleted ) {
				$this->publish( 'pwmlang_attachment_file_preserved', $path );
				return '';
			}
			$this->publish( 'pwmlang_attachment_file_deleted', $path );

			return '';
		} finally {
			$this->release_path( $path );
		}
	}

	/**
	 * @param array<int, string>|null $reference_paths Reference paths captured before deletion.
	 */
	private function is_path_referenced( string $path, ?int $attachment_id = null, ?array $reference_paths = null ): bool {
		$normalized = $this->references->normalize( $path );
		if ( null === $normalized ) {
			return true;
		}
		if ( Attachment_Reference_Index::VERSION !== get_option( Attachment_Reference_Index::VERSION_OPTION ) ) {
			return true;
		}
		if ( null !== $attachment_id && null !== $reference_paths ) {
			if ( ! isset( $this->reference_snapshots[ $attachment_id ] ) ) {
				$this->reference_snapshots[ $attachment_id ] = $this->references->referenced_paths(
					$reference_paths,
					$attachment_id
				);
			}

			return $this->reference_snapshots[ $attachment_id ][ $normalized ] ?? false;
		}

		$snapshot = $this->references->referenced_paths( array( $normalized ) );

		return $snapshot[ $normalized ] ?? false;
	}

	/** @param array<string, int> $retained */
	private function release_retained( array $retained ): void {
		foreach ( $retained as $path => $occurrences ) {
			for ( $index = 0; $index < $occurrences; ++$index ) {
				$this->release_path( $path );
			}
		}
	}

	/**
	 * @param array<string, int> $core Core callback occurrences.
	 * @param array<int, string> $explicit Paths core never deletes.
	 * @param array<int, string> $references All paths protected by the deletion.
	 */
	private function remember( int $attachment_id, array $core, array $explicit, array $references ): void {
		$this->prepared[ $attachment_id ]        = true;
		$this->explicit_paths[ $attachment_id ]  = $explicit;
		$this->reference_paths[ $attachment_id ] = $references;

		$attached = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$main     = $this->references->normalize( $attached );
		if ( null === $main ) {
			return;
		}
		$this->core_occurrences[ $attachment_id ] = $core;
		$this->main_paths[ $attachment_id ]       = $main;
		$this->core_queue[]                       = $attachment_id;
	}

	private function publish( string $hook, string $path ): void {
		try {
			/**
			 * Fires after a shared attachment path receives its final deletion decision.
			 *
			 * The hook is `pwmlang_attachment_file_preserved` or
			 * `pwmlang_attachment_file_deleted`.
			 *
			 * @param string $path Normalized upload path.
			 */
			do_action( $hook, $path );
		} catch ( Throwable $error ) {
			try {
				/**
				 * Fires when a lifecycle observer throws after a durable mutation.
				 *
				 * @param string    $hook  Failed lifecycle hook.
				 * @param Throwable $error Observer failure.
				 */
				do_action( 'pwmlang_lifecycle_observer_failed', $hook, $error );
			} catch ( Throwable ) {
				return;
			}
		}
	}
}
