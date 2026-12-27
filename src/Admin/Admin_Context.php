<?php
/**
 * Per-user admin language context.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_REST_Request;

/**
 * Persists the list/settings context without changing the WordPress UI locale.
 */
final class Admin_Context implements Hookable {

	public const USER_META = 'pwmlang_admin_language';

	private const NONCE_ACTION = 'pwmlang_set_admin_language';

	public function __construct(
		private Language_Catalog $languages,
		private Scoped_Context $context,
		private ?Content_Mode_Registry $types = null,
		private ?Post_Language_Reader $post_languages = null
	) {}

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'apply' ), 0 );
		add_action( 'admin_post_pwmlang_set_admin_language', array( $this, 'handle_selection' ) );
		add_filter( 'rest_dispatch_request', array( $this, 'dispatch_rest' ), PHP_INT_MAX, 4 );
		add_filter( 'pwmlang_new_post_language', array( $this, 'new_content_language' ), 10, 3 );
		add_filter( 'pwmlang_new_term_language', array( $this, 'new_term_language' ), 10, 3 );
		add_filter( 'term_exists_default_query_args', array( $this, 'scope_native_term_lookup' ), 1, 4 );
	}

	public function selected(): string {
		$user_id = get_current_user_id();
		if ( 1 > $user_id ) {
			return 'all';
		}
		$selected = sanitize_key( (string) get_user_meta( $user_id, self::USER_META, true ) );
		$language = 2 === strlen( $selected ) ? $this->languages->get( $selected ) : null;

		return null !== $language && $language->active ? $language->code : 'all';
	}

	public function select( string $language ): bool {
		$language = sanitize_key( $language );
		if ( 'all' !== $language ) {
			$record = 2 === strlen( $language ) ? $this->languages->get( $language ) : null;
			if ( null === $record || ! $record->active ) {
				return false;
			}
		}
		if ( 1 > get_current_user_id() ) {
			return false;
		}
		update_user_meta( get_current_user_id(), self::USER_META, $language );
		$this->replace( $language );

		return true;
	}

	public function apply(): void {
		if ( is_admin() && is_user_logged_in() ) {
			$editor_language = $this->editor_upload_language();
			$this->replace(
				$editor_language ?? $this->selected(),
				null === $editor_language ? 'admin' : 'editor-upload'
			);
		}
	}

	public function handle_selection(): void {
		if ( ! $this->allowed() ) {
			wp_die( esc_html__( 'You are not allowed to change the language context.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$raw_language = $_GET['language'] ?? '';
		$raw_redirect = $_GET['redirect_to'] ?? '';
		if ( ! $this->select( is_string( $raw_language ) ? sanitize_key( wp_unslash( $raw_language ) ) : '' ) ) {
			wp_die( esc_html__( 'The selected language is unavailable.', 'presswow-multilanguage' ), '', array( 'response' => 400 ) );
		}
		$redirect = $this->validate_admin_redirect( is_string( $raw_redirect ) ? sanitize_text_field( wp_unslash( $raw_redirect ) ) : '' );
		wp_safe_redirect( $redirect );
		exit;
	}

	public function selection_url( string $language, string $redirect = '' ): string {
		$redirect = $this->validate_admin_redirect( '' === $redirect ? $this->current_admin_url() : $redirect );

		return wp_nonce_url(
			add_query_arg(
				array(
					'action'      => 'pwmlang_set_admin_language',
					'language'    => $language,
					'redirect_to' => rawurlencode( $redirect ),
				),
				admin_url( 'admin-post.php' )
			),
			self::NONCE_ACTION
		);
	}

	public function new_content_language( mixed $fallback, mixed $post_id = 0, mixed $_post = null ): mixed {
		unset( $post_id, $_post );
		if ( ! is_string( $fallback ) ) {
			return $fallback;
		}
		$default = $this->languages->default();
		if ( null !== $default && $fallback !== $default->code ) {
			return $fallback;
		}
		$editor_language = $this->current_editor_language();
		if ( null !== $editor_language ) {
			return $editor_language;
		}

		return $this->language_for_new_content( $fallback );
	}

	/**
	 * Execute an authenticated wp-admin REST callback in its exact operation context.
	 *
	 * Core treats null as "not dispatched", so a callback's legitimate null result is
	 * normalized before returning it from this dispatch override.
	 */
	public function dispatch_rest( mixed $dispatch_result, mixed $request = null, mixed $_route = '', mixed $handler = array() ): mixed {
		unset( $_route );
		if (
			null !== $dispatch_result
			|| ! $request instanceof WP_REST_Request
			|| ! is_array( $handler )
			|| ! is_callable( $handler['callback'] ?? null )
		) {
			return $dispatch_result;
		}
		$referer = (string) $request->get_header( 'referer' );
		if ( ! is_user_logged_in() || ! $this->allowed() || ! $this->is_admin_referer( $referer ) ) {
			return null;
		}
		$editor_language = $this->editor_taxonomy_language( $request, $referer ) ?? $this->editor_media_upload_language( $request, $referer );
		$operation       = null === $editor_language
		? $this->language_context( $this->selected(), 'admin-rest' )
		: $this->language_context( $editor_language, 'editor-rest' );
		$result          = $this->context->within_context(
			$operation,
			static fn(): mixed => call_user_func( $handler['callback'], $request )
		);

		return null === $result ? rest_ensure_response( null ) : $result;
	}

	public function new_term_language( mixed $fallback, mixed $taxonomy = '', mixed $_args = array() ): mixed {
		unset( $_args );
		if ( ! is_string( $fallback ) || ! is_string( $taxonomy ) ) {
			return $fallback;
		}
		$operation_language = $this->native_post_edit_language( $taxonomy );
		if ( null !== $operation_language ) {
			return $operation_language;
		}
		$current = $this->context->current();
		if ( 'editor-rest' === $current->source && null !== $current->code ) {
			$language = $this->languages->get( $current->code );
			if ( null !== $language && $language->active ) {
				return $language->code;
			}
		}
		$editor_language = $this->current_editor_language();
		if ( null !== $editor_language ) {
			return $editor_language;
		}

		return $this->language_for_new_content( $fallback );
	}

	/**
	 * Scope native post-list term-name resolution to the edited post language.
	 */
	public function scope_native_term_lookup( mixed $args, mixed $_term = '', mixed $taxonomy = '', mixed $_parent_term = null ): mixed {
		unset( $_term, $_parent_term );
		if ( ! is_array( $args ) || ! is_string( $taxonomy ) ) {
			return $args;
		}
		$operation_language = $this->native_post_edit_language( $taxonomy );
		if ( null !== $operation_language ) {
			$args['language']        = $operation_language;
			$args['suppress_filter'] = false;
		}

		return $args;
	}

	/** Resolve one verified native Quick/Bulk operation without retaining request state. */
	private function native_post_edit_language( string $taxonomy ): ?string {
		if ( null === $this->types || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return null;
		}
		$action  = $this->request_action( 'action' );
		$action2 = $this->request_action( 'action2' );
		if ( ! $this->native_post_edit_nonce_is_valid( $action, $action2 ) ) {
			return null;
		}
		$post_ids = array();
		if ( 'inline-save' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately above.
			$post_value = $_POST['post_ID'] ?? null;
			if ( is_scalar( $post_value ) ) {
				$post_ids[] = absint( wp_unslash( (string) $post_value ) );
			}
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately above.
			$post_values = $_POST['post'] ?? null;
			if ( is_array( $post_values ) ) {
				foreach ( $post_values as $candidate ) {
					if ( is_scalar( $candidate ) ) {
						$post_ids[] = absint( wp_unslash( (string) $candidate ) );
					}
				}
			}
		}
		$post_ids = array_values( array_unique( array_filter( $post_ids ) ) );
		$language = null;
		foreach ( $post_ids as $post_id ) {
			$candidate = $this->language_for_edited_post( $post_id );
			if ( null === $candidate || ( null !== $language && $candidate !== $language ) ) {
				return null;
			}
			$language = $candidate;
		}

		return $language;
	}

	private function request_action( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Used only to select the nonce verified before request data is trusted.
		$value = $_POST[ $key ] ?? '';

		return is_scalar( $value ) ? sanitize_key( (string) wp_unslash( $value ) ) : '';
	}

	private function native_post_edit_nonce_is_valid( string $action, string $action2 ): bool {
		$key          = 'inline-save' === $action ? '_inline_edit' : '_wpnonce';
		$nonce_action = 'inline-save' === $action ? 'inlineeditnonce' : 'bulk-posts';
		if ( 'inline-save' !== $action && 'edit' !== $action && 'edit' !== $action2 ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This method performs the verification.
		$value = $_POST[ $key ] ?? '';
		if ( ! is_scalar( $value ) ) {
			return false;
		}

		return false !== wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $value ) ), $nonce_action );
	}

	private function language_for_edited_post( int $post_id ): ?string {
		if ( null === $this->types || null === $this->post_languages ) {
			return null;
		}
		$post = get_post( $post_id );
		if (
			! $post instanceof WP_Post
			|| ! $this->types->is_linked_post_type( $post->post_type )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return null;
		}
		$code     = $this->post_languages->language( $post_id );
		$language = '' === $code ? null : $this->languages->get_for_internal_read( $code );

		return null !== $language && $language->active ? $language->code : null;
	}

	private function editor_taxonomy_language( WP_REST_Request $request, string $referer ): ?string {
		if ( null === $this->types || null === $this->post_languages || null === $this->linked_taxonomy_for_route( $request->get_route() ) ) {
			return null;
		}
		$post_id = $this->editor_post_id( $referer );

		return $this->exact_editable_post_language( $post_id );
	}

	private function editor_media_upload_language( WP_REST_Request $request, string $referer ): ?string {
		if (
			null === $this->types
			|| null === $this->post_languages
			|| ! $this->types->is_linked_post_type( 'attachment' )
			|| 'POST' !== $request->get_method()
		) {
			return null;
		}
		$route = $request->get_route();
		if ( '/wp/v2/media' !== $route && 1 !== preg_match( '#^/wp/v2/media/\d+/(?:sideload|finalize)$#', $route ) ) {
			return null;
		}

		return $this->exact_editable_post_language( $this->editor_post_id( $referer ) );
	}

	private function editor_upload_language(): ?string {
		// Core verifies the media-form nonce after admin_init; this reads context only and checks the owner capability below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only context before wp_ajax_upload_attachment() verifies the nonce.
		$action = $_REQUEST['action'] ?? null;
		$action = is_scalar( $action ) ? sanitize_key( (string) wp_unslash( $action ) ) : '';
		if (
			null === $this->types
			|| null === $this->post_languages
			|| ! $this->types->is_linked_post_type( 'attachment' )
			|| 'upload-attachment' !== $action
		) {
			return null;
		}
		$raw_uri      = $_SERVER['REQUEST_URI'] ?? '';
		$request_path = wp_parse_url( is_string( $raw_uri ) ? sanitize_text_field( wp_unslash( $raw_uri ) ) : '', PHP_URL_PATH );
		$upload_path  = wp_parse_url( admin_url( 'async-upload.php' ), PHP_URL_PATH );
		if ( ! is_string( $request_path ) || ! is_string( $upload_path ) || ! hash_equals( $upload_path, $request_path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only context before wp_ajax_upload_attachment() verifies the nonce.
		$post_id = $_REQUEST['post_id'] ?? null;
		$post_id = is_scalar( $post_id ) ? absint( (string) wp_unslash( $post_id ) ) : 0;

		return $this->exact_editable_post_language( $post_id );
	}

	private function exact_editable_post_language( int $post_id ): ?string {
		$post = 0 < $post_id ? get_post( $post_id ) : null;
		if (
			! $post instanceof WP_Post
			|| null === $this->types
			|| null === $this->post_languages
			|| ! $this->types->is_linked_post_type( $post->post_type )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return null;
		}
		$code     = $this->post_languages->language( $post_id );
		$language = '' === $code ? null : $this->languages->get_for_internal_read( $code );

		return null !== $language && $language->active ? $language->code : null;
	}

	private function current_editor_language(): ?string {
		$current = $this->context->current();
		if ( ! in_array( $current->source, array( 'editor-rest', 'editor-upload' ), true ) || null === $current->code ) {
			return null;
		}
		$language = $this->languages->get_for_internal_read( $current->code );

		return null !== $language && $language->active ? $language->code : null;
	}

	private function linked_taxonomy_for_route( string $route ): ?string {
		if ( null === $this->types ) {
			return null;
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( false === $object || ! $object->show_in_rest ) {
				continue;
			}
			$base      = is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $taxonomy;
			$namespace = is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2';
			if ( '/' . trim( $namespace, '/' ) . '/' . $base === $route ) {
				return $taxonomy;
			}
		}

		return null;
	}

	private function editor_post_id( string $referer ): int {
		$referer_parts = wp_parse_url( $referer );
		$editor_path   = wp_parse_url( admin_url( 'post.php' ), PHP_URL_PATH );
		if ( ! is_array( $referer_parts ) || ! is_string( $editor_path ) || ! hash_equals( $editor_path, (string) ( $referer_parts['path'] ?? '' ) ) ) {
			return 0;
		}
		$query = array();
		parse_str( (string) ( $referer_parts['query'] ?? '' ), $query );
		if ( 'edit' !== ( $query['action'] ?? '' ) ) {
			return 0;
		}

		return absint( $query['post'] ?? 0 );
	}

	private function language_for_new_content( string $fallback ): string {
		$selected = $this->selected();
		if ( 'all' !== $selected ) {
			return $selected;
		}
		$language = $this->languages->default();

		return null === $language ? $fallback : $language->code;
	}

	private function replace( string $language, string $source = 'admin' ): void {
		$this->context->replace( $this->language_context( $language, $source ) );
	}

	private function language_context( string $language, string $source ): Language_Context {
		return 'all' === $language
		? new Language_Context( null, true, $source )
		: new Language_Context( $language, false, $source );
	}

	private function is_admin_referer( string $referer ): bool {
		$referer_parts = wp_parse_url( $referer );
		$admin_parts   = wp_parse_url( admin_url() );
		if ( ! is_array( $referer_parts ) || ! is_array( $admin_parts ) ) {
			return false;
		}

		return strtolower( (string) ( $referer_parts['scheme'] ?? '' ) ) === strtolower( (string) ( $admin_parts['scheme'] ?? '' ) )
		&& strtolower( (string) ( $referer_parts['host'] ?? '' ) ) === strtolower( (string) ( $admin_parts['host'] ?? '' ) )
		&& (int) ( $referer_parts['port'] ?? 0 ) === (int) ( $admin_parts['port'] ?? 0 )
		&& str_starts_with( (string) ( $referer_parts['path'] ?? '' ), (string) ( $admin_parts['path'] ?? '/wp-admin/' ) );
	}

	private function current_admin_url(): string {
		$raw_uri = $_SERVER['REQUEST_URI'] ?? '';
		$uri     = is_string( $raw_uri ) ? sanitize_text_field( wp_unslash( $raw_uri ) ) : '';

		return $this->validate_admin_redirect( network_site_url( $uri ) );
	}

	private function validate_admin_redirect( string $redirect ): string {
		$fallback = admin_url();
		$redirect = wp_validate_redirect( $redirect, $fallback );

		return $this->is_admin_referer( $redirect ) ? $redirect : $fallback;
	}

	public function allowed(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) || current_user_can( 'edit_posts' ) || current_user_can( 'upload_files' ) || current_user_can( 'moderate_comments' ) ) {
			return true;
		}
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $taxonomy ) {
			if ( current_user_can( $taxonomy->cap->edit_terms ) ) {
				return true;
			}
		}
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $post_type ) {
			if ( isset( $post_type->cap->edit_posts ) && current_user_can( $post_type->cap->edit_posts ) ) {
				return true;
			}
		}

		return false;
	}
}
