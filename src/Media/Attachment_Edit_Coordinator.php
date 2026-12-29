<?php
/**
 * Shared physical attachment edit coordination.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Named_Lock;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use WP_Error;
use wpdb;

final class Attachment_Edit_Coordinator implements Hookable {

	private Named_Lock $locks;
	/** @var array<string, true> */
	private array $core_paths = array();

	/** @param callable|null $normalizer */
	public function __construct( private Post_Translations $translations, private Attachment_Metadata_Synchronizer $metadata, private wpdb $database, private mixed $normalizer = null, private ?Content_Mode_Registry $modes = null ) {
		$this->locks = new Named_Lock( $database, 5 );
	}

	public function register_hooks(): void {
		add_action( 'wp_ajax_image-editor', array( $this, 'guard_image_editor_request' ), 0 );
		add_action( 'wp_ajax_media-create-image-subsizes', array( $this, 'guard_subsize_request' ), 0 );
		add_filter( 'wp_save_image_editor_file', array( $this, 'before_editor_save' ), PHP_INT_MIN, 5 );
		add_filter( 'update_attached_file', array( $this, 'before_file_update' ), PHP_INT_MIN, 2 );
	}

	/**
	 * @param callable(int): array<string, mixed> $operation
	 * @return array<string, mixed>
	 */
	public function coordinate( int $attachment_id, callable $operation ): array {
		$members = $this->translations->get_map( $attachment_id )->translations();
		$editor  = array() === $members ? $attachment_id : min( $members );
		$path    = $this->normalize_path( (string) get_attached_file( $editor, true ) );
		if ( null === $path ) {
			throw new RuntimeException( 'The attachment file cannot be edited safely.' );
		}
		return $this->locks->run(
			Attachment_Deletion_Protector::lock_name( $this->database->prefix, $path ),
			function () use ( $editor, $operation ): array {
				$result = $operation( $editor );
				$this->metadata->synchronize_physical_edit( $editor, $result );
				return $result;
			},
			static fn(): never => throw new RuntimeException( 'The attachment file is already being edited.' ),
			5
		);
	}

	public function before_editor_save( mixed $override, mixed $filename = '', mixed $image = null, mixed $mime_type = '', mixed $attachment_id = 0 ): mixed {
		unset( $filename, $image, $mime_type );
		return $this->is_active() && null === $override && is_numeric( $attachment_id ) ? ( $this->retain_core_attachment( (int) $attachment_id ) ? null : false ) : $override;
	}

	public function before_file_update( mixed $file, mixed $attachment_id = 0 ): mixed {
		$current = $this->is_active() && is_string( $file ) && is_numeric( $attachment_id ) ? (string) get_attached_file( (int) $attachment_id, true ) : null;
		return null === $current || ( $this->retain_core_attachment( (int) $attachment_id, $current ) && $this->retain_core_attachment( (int) $attachment_id, $file ) ) ? $file : $current;
	}

	public function guard_image_editor_request(): void {
		$result = $this->prepare_image_editor_request();
		if ( $result instanceof WP_Error ) {
			$payload            = array( 'error' => $result->get_error_message() );
			$payload['message'] = $payload;
			wp_send_json_error( $payload, 409 );
		}
	}

	public function guard_subsize_request(): void {
		$result = $this->prepare_subsize_request();
		if ( $result instanceof WP_Error ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}
	}

	public function prepare_image_editor_request(): bool|WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce is verified inside prepare_ajax_lock().
		$id = $this->is_active() && isset( $_POST['postid'] ) && is_scalar( $_POST['postid'] ) ? absint( wp_unslash( (string) $_POST['postid'] ) ) : 0;
		$op = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return 0 < $id && in_array( $op, array( 'save', 'scale', 'restore' ), true ) && current_user_can( 'edit_post', $id ) ? $this->prepare_ajax_lock( $id, 'image_editor-' . $id, __( 'This shared attachment is already being edited. Reload it and try again.', 'presswow-multilanguage' ) ) : false;
	}

	public function prepare_subsize_request(): bool|WP_Error {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified inside prepare_ajax_lock().
		$id = $this->is_active() && isset( $_POST['attachment_id'] ) && is_scalar( $_POST['attachment_id'] ) ? absint( wp_unslash( (string) $_POST['attachment_id'] ) ) : 0;
		return 0 < $id && current_user_can( 'upload_files' ) ? $this->prepare_ajax_lock( $id, 'media-form', __( 'This shared attachment is already being processed. Reload it and try again.', 'presswow-multilanguage' ) ) : false;
	}

	public function release_core_locks(): void {
		$this->locks->release_all();
		$this->core_paths = array();
	}

	private function is_active(): bool {
		return null === $this->modes || $this->modes->is_linked_post_type( 'attachment' );
	}

	private function prepare_ajax_lock( int $attachment_id, string $nonce_action, string $busy_message ): bool|WP_Error {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line.
		$nonce = isset( $_POST['_ajax_nonce'] ) && is_string( $_POST['_ajax_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_ajax_nonce'] ) ) : '';
		return wp_verify_nonce( $nonce, $nonce_action ) ? ( $this->retain_core_attachment( $attachment_id ) ? true : new WP_Error( 'pwmlang_attachment_frozen', $busy_message ) ) : false;
	}

	private function retain_core_attachment( int $attachment_id, ?string $candidate = null ): bool {
		if ( 2 > count( $this->translations->get_map( $attachment_id )->translations() ) ) {
			return true;
		}
		$path = $this->normalize_path( $candidate ?? (string) get_attached_file( $attachment_id, true ) );
		if ( null === $path || ( ! isset( $this->core_paths[ $path ] ) && ! $this->locks->acquire( Attachment_Deletion_Protector::lock_name( $this->database->prefix, $path ), 0 ) ) ) {
			return false;
		}
		$this->core_paths[ $path ] = true;
		return true;
	}

	private function normalize_path( string $file ): ?string {
		$path = is_callable( $this->normalizer ) ? ( $this->normalizer )( $file ) : wp_normalize_path( $file );
		return is_string( $path ) && '' !== $path ? $path : null;
	}
}
