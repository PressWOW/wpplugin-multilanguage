<?php
/**
 * Featured-image attachment language boundary.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Content\Reference\{Reference_Candidate, Reference_Failure_Mode, Reference_Kind, Reference_Outcome, Reference_Resolution_Policy};
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_REST_Request;

final class Featured_Image_Language_Boundary implements Hookable {

	private bool $writing_mapped_value = false;
	private Reference_Resolution_Policy $references;

	public function __construct(
		private Content_Mode_Registry $modes,
		private Post_Language_Reader $languages,
		private Post_Translations $translations,
		?Reference_Resolution_Policy $references = null
	) {
		$availability     = $translations->availability();
		$this->references = $references ?? new Reference_Resolution_Policy( array( $availability, 'canonical_code' ), array( $availability, 'is_registered_storage_readable' ) );
	}

	public function register_hooks(): void {
		add_filter( 'ajax_query_attachments_args', array( $this, 'scope_picker_query' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guard_rest_write' ), 5, 3 );
		add_filter( 'add_post_metadata', array( $this, 'guard_add' ), 10, 5 );
		add_filter( 'update_post_metadata', array( $this, 'guard_update' ), 10, 5 );
		add_filter( 'update_post_metadata_by_mid', array( $this, 'guard_update_by_mid' ), 10, 4 );
	}

	public function scope_picker_query( mixed $query ): mixed {
		if ( ! is_array( $query ) || ! $this->modes->is_linked_post_type( 'attachment' ) ) {
			return $query;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only request context after core media nonce boundary.
		$raw     = $_POST['post_id'] ?? 0;
		$post_id = is_scalar( $raw ) ? absint( wp_unslash( (string) $raw ) ) : 0;
		if ( $this->protects_post( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
			$language = $this->languages->language( $post_id );
			if ( '' !== $language ) {
				$query['language'] = $language;
			}
		}
		return $query;
	}

	public function guard_rest_write( mixed $response, mixed $_handler = null, mixed $request = null ): mixed {
		unset( $_handler );
		if ( ! $request instanceof WP_REST_Request || ! $this->modes->is_linked_post_type( 'attachment' ) || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) || ! $request->has_param( 'featured_media' ) ) {
			return $response;
		}
		$post_id = $this->post_id_for_rest_route( $request );
		if ( 1 > $post_id ) {
			return $response;
		}
		$requested = (int) $request->get_param( 'featured_media' );
		$mapped    = $this->mapped_value( $post_id, '_thumbnail_id', $requested );
		if ( null === $mapped || $requested === $mapped ) {
			return $response;
		}
		if ( 1 > $mapped ) {
			return new WP_Error( 'rest_invalid_featured_media', __( 'The featured image has no translation in the post language.', 'presswow-multilanguage' ), array( 'status' => 400 ) );
		}
		$request->set_param( 'featured_media', $mapped );
		return $response;
	}

	public function guard_add( mixed $check, mixed $post_id = 0, mixed $meta_key = '', mixed $meta_value = null, mixed $unique = false ): mixed {
		if ( ! is_numeric( $post_id ) || '_thumbnail_id' !== $meta_key || ! $this->modes->is_linked_post_type( 'attachment' ) ) {
			return $check;
		}
		$id = (int) $post_id;
		$u  = (bool) $unique;
		return $this->guard_meta_write( $check, $id, $meta_key, $meta_value, static fn( int $mapped ): bool|int => add_post_meta( $id, $meta_key, $mapped, $u ) );
	}

	public function guard_update( mixed $check, mixed $post_id = 0, mixed $meta_key = '', mixed $meta_value = null, mixed $previous_value = '' ): mixed {
		if ( ! is_numeric( $post_id ) || '_thumbnail_id' !== $meta_key || ! $this->modes->is_linked_post_type( 'attachment' ) ) {
			return $check;
		}
		$id = (int) $post_id;
		return $this->guard_meta_write( $check, $id, $meta_key, $meta_value, static fn( int $mapped ): bool|int => update_post_meta( $id, $meta_key, $mapped, $previous_value ), static fn( int $mapped ): bool => (int) get_post_meta( $id, '_thumbnail_id', true ) === $mapped );
	}

	public function guard_update_by_mid( mixed $check, mixed $meta_id = 0, mixed $meta_value = null, mixed $meta_key = false ): mixed {
		if ( $this->writing_mapped_value || ! is_numeric( $meta_id ) || ( ! is_string( $meta_key ) && false !== $meta_key ) || ( is_string( $meta_key ) && '_thumbnail_id' !== $meta_key ) || ! $this->modes->is_linked_post_type( 'attachment' ) ) {
			return $check;
		}
		$mid  = (int) $meta_id;
		$meta = get_metadata_by_mid( 'post', $mid );
		if ( ! is_object( $meta ) ) {
			return $check;
		}
		$stored_key = (string) $meta->meta_key;
		$key        = false === $meta_key ? $stored_key : $meta_key;
		return $this->guard_meta_write( $check, (int) $meta->post_id, $key, $meta_value, static fn( int $mapped ): bool => update_metadata_by_mid( 'post', $mid, (string) $mapped, $meta_key ), static fn( int $mapped ): bool => $stored_key === $key && (int) $meta->meta_value === $mapped );
	}

	/**
	 * @param callable(int): mixed       $write
	 * @param (callable(int): bool)|null $already_stored
	 */
	private function guard_meta_write( mixed $check, int $post_id, string $meta_key, mixed $meta_value, callable $write, ?callable $already_stored = null ): mixed {
		$mapped = $this->mapped_value( $post_id, $meta_key, $meta_value );
		if ( null === $mapped || ( is_numeric( $meta_value ) ? (int) $meta_value : 0 ) === $mapped ) {
			return $check;
		}
		if ( 1 > $mapped ) {
			return false;
		}
		if ( null !== $already_stored && $already_stored( $mapped ) ) {
			return true;
		}
		$this->writing_mapped_value = true;
		try {
			return $write( $mapped );
		} finally {
			$this->writing_mapped_value = false;
		}
	}

	private function mapped_value( int $post_id, string $meta_key, mixed $meta_value ): ?int {
		if ( $this->writing_mapped_value || '_thumbnail_id' !== $meta_key || ! $this->protects_post( $post_id ) ) {
			return null;
		}
		$attachment_id = is_numeric( $meta_value ) ? (int) $meta_value : 0;
		if ( 1 > $attachment_id ) {
			return null;
		}
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return 0;
		}
		$stored        = $this->languages->languages( array( $post_id, $attachment_id ) );
		$post_language = $stored[ $post_id ] ?? '';
		try {
			$mapped = $this->translations->get_translation( $attachment_id, $post_language );
		} catch ( Throwable ) {
			$mapped = null;
		}
		$mapped_post = null !== $mapped && 'attachment' === get_post_type( $mapped ) ? get_post( $mapped ) : null;
		$active      = 'trash' !== get_post_status( $attachment_id );
		$target      = $mapped_post instanceof WP_Post ? new Reference_Candidate( $mapped_post->ID, $this->languages->language( $mapped_post->ID ), 'trash' !== $mapped_post->post_status ) : null;
		$res         = $this->references->resolve( Reference_Kind::FEATURED_IMAGE, $post_language, new Reference_Candidate( $attachment_id, $stored[ $attachment_id ] ?? '', $active ), $target, Reference_Failure_Mode::REJECT );
		return in_array( $res->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true ) ? $res->object_id() : 0;
	}

	private function protects_post( int $post_id ): bool {
		$post_type = get_post_type( $post_id );
		return is_string( $post_type ) && $this->modes->is_linked_post_type( $post_type ) && $this->modes->is_linked_post_type( 'attachment' );
	}

	private function post_id_for_rest_route( WP_REST_Request $request ): int {
		$post_id   = absint( $request->get_param( 'id' ) );
		$post_type = $this->protects_post( $post_id ) ? get_post_type_object( (string) get_post_type( $post_id ) ) : null;
		if ( ! $post_type instanceof WP_Post_Type || ! $post_type->show_in_rest ) {
			return 0;
		}
		$namespace = is_string( $post_type->rest_namespace ) && '' !== $post_type->rest_namespace ? $post_type->rest_namespace : 'wp/v2';
		$base      = is_string( $post_type->rest_base ) && '' !== $post_type->rest_base ? $post_type->rest_base : $post_type->name;
		return '/' . trim( $namespace, '/' ) . '/' . trim( $base, '/' ) . '/' . $post_id === $request->get_route() ? $post_id : 0;
	}
}
