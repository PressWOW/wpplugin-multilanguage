<?php
/**
 * Shared physical attachment edit coordination.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use WP_Error;
use wpdb;

/**
 * Serializes physical edits and applies their final metadata to every member.
 */
final class Attachment_Edit_Coordinator implements Hookable {

	private wpdb $wpdb;

	/**
	 * Core workflows hold one path lock until request completion.
	 *
	 * @var array<string, true>
	 */
	private array $core_paths = array();

	/**
	 * @param callable|null $normalizer Exact-path normalizer.
	 */
	public function __construct(
		private Post_Translations $translations,
		private Attachment_Metadata_Synchronizer $metadata,
		wpdb $database,
		private mixed $normalizer = null
	) {
		$this->wpdb = $database;
		register_shutdown_function( array( $this, 'release_core_locks' ) );
	}

	public function register_hooks(): void {
		add_action( 'wp_ajax_image-editor', array( $this, 'guard_image_editor_request' ), 0 );
		add_action( 'wp_ajax_media-create-image-subsizes', array( $this, 'guard_subsize_request' ), 0 );
		add_filter( 'wp_save_image_editor_file', array( $this, 'before_editor_save' ), PHP_INT_MIN, 5 );
		add_filter( 'update_attached_file', array( $this, 'before_file_update' ), PHP_INT_MIN, 2 );
	}

	/**
	 * Run one image replacement/crop/rotate/regeneration under the file lock.
	 *
	 * The callback receives the deterministic lowest member ID and must return
	 * the final attachment metadata array.
	 *
	 * @param callable(int): array<string, mixed> $operation Physical operation.
	 * @return array<string, mixed>
	 */
	public function coordinate( int $attachment_id, callable $operation ): array {
		$members = $this->translations->get_map( $attachment_id )->translations();
		$editor  = array() === $members ? $attachment_id : min( $members );
		$file    = get_attached_file( $editor, true );
		$path    = is_callable( $this->normalizer )
		? ( $this->normalizer )( (string) $file )
		: wp_normalize_path( (string) $file );
		if ( ! is_string( $path ) || '' === $path ) {
			throw new RuntimeException( 'The attachment file cannot be edited safely.' );
		}

		$lock  = Attachment_Deletion_Protector::lock_name( $this->wpdb->prefix, $path );
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			throw new RuntimeException( 'The attachment file is already being edited.' );
		}

		try {
			$result = $operation( $editor );
			$this->metadata->synchronize_physical_edit( $editor, $result );

			return $result;
		} finally {
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
	}

	public function before_editor_save(
		mixed $override,
		mixed $filename = '',
		mixed $image = null,
		mixed $mime_type = '',
		mixed $attachment_id = 0
	): mixed {
		unset( $filename, $image, $mime_type );
		if ( null !== $override || ! is_numeric( $attachment_id ) ) {
			return $override;
		}

		return $this->retain_core_attachment( (int) $attachment_id ) ? null : false;
	}

	public function before_file_update( mixed $file, mixed $attachment_id = 0 ): mixed {
		if ( ! is_string( $file ) || ! is_numeric( $attachment_id ) ) {
			return $file;
		}
		$attachment_id = (int) $attachment_id;
		$current       = (string) get_attached_file( $attachment_id, true );
		if ( ! $this->retain_core_attachment( $attachment_id, $current ) ) {
			return $current;
		}

		return $this->retain_core_attachment( $attachment_id, $file ) ? $file : $current;
	}

	public function guard_image_editor_request(): void {
		$result = $this->prepare_image_editor_request();
		if ( $result instanceof WP_Error ) {
			$message = $result->get_error_message();
			wp_send_json_error(
				array(
					'error'   => $message,
					'message' => array( 'error' => $message ),
				),
				409
			);
		}
	}

	public function guard_subsize_request(): void {
		$result = $this->prepare_subsize_request();
		if ( $result instanceof WP_Error ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}
	}

	/**
	 * Verify the same image-editor request core will authorize, then lock before
	 * core loads or transforms the file.
	 */
	public function prepare_image_editor_request(): bool|WP_Error {
		$attachment_id = isset( $_POST['postid'] ) && is_scalar( $_POST['postid'] ) ? absint( wp_unslash( (string) $_POST['postid'] ) ) : 0;
		$operation     = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$nonce         = isset( $_POST['_ajax_nonce'] ) && is_string( $_POST['_ajax_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_ajax_nonce'] ) ) : '';
		if (
			1 > $attachment_id
			|| ! in_array( $operation, array( 'save', 'scale', 'restore' ), true )
			|| ! current_user_can( 'edit_post', $attachment_id )
			|| ! wp_verify_nonce( $nonce, 'image_editor-' . $attachment_id )
		) {
			return false;
		}

		return $this->retain_core_attachment( $attachment_id )
		? true
		: new WP_Error( 'pwmlang_attachment_frozen', __( 'This shared attachment is already being edited. Reload it and try again.', 'presswow-multilanguage' ) );
	}

	public function prepare_subsize_request(): bool|WP_Error {
		$attachment_id = isset( $_POST['attachment_id'] ) && is_scalar( $_POST['attachment_id'] ) ? absint( wp_unslash( (string) $_POST['attachment_id'] ) ) : 0;
		$nonce         = isset( $_POST['_ajax_nonce'] ) && is_string( $_POST['_ajax_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_ajax_nonce'] ) ) : '';
		if (
			1 > $attachment_id
			|| ! current_user_can( 'upload_files' )
			|| ! wp_verify_nonce( $nonce, 'media-form' )
		) {
			return false;
		}

		return $this->retain_core_attachment( $attachment_id )
		? true
		: new WP_Error( 'pwmlang_attachment_frozen', __( 'This shared attachment is already being processed. Reload it and try again.', 'presswow-multilanguage' ) );
	}

	public function release_core_locks(): void {
		foreach ( array_keys( $this->core_paths ) as $path ) {
			$lock    = Attachment_Deletion_Protector::lock_name( $this->wpdb->prefix, $path );
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
		$this->core_paths = array();
	}

	private function retain_core_attachment( int $attachment_id, ?string $candidate = null ): bool {
		$members = $this->translations->get_map( $attachment_id )->translations();
		if ( 2 > count( $members ) ) {
			return true;
		}
		$file = $candidate ?? (string) get_attached_file( $attachment_id, true );
		$path = is_callable( $this->normalizer )
		? ( $this->normalizer )( $file )
		: wp_normalize_path( $file );
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}
		if ( isset( $this->core_paths[ $path ] ) ) {
			return true;
		}

		$lock  = Attachment_Deletion_Protector::lock_name( $this->wpdb->prefix, $path );
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			return false;
		}
		$this->core_paths[ $path ] = true;

		return true;
	}
}
