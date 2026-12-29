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
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Post_Type;
use WP_REST_Request;
use WP_Taxonomy;

/** Persists the list/settings context without changing the WordPress UI locale. */
final class Admin_Context implements Hookable {

	public const USER_META     = 'pwmlang_admin_language';
	private const NONCE_ACTION = 'pwmlang_set_admin_language';

	/** @var array<string, ?string> */
	private array $native_edit_cache = array();

	public function __construct( private Language_Catalog $languages, private Scoped_Context $context, private ?Content_Mode_Registry $types = null, private ?Object_Language_Reader $post_languages = null ) {}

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
		return 0 < $user_id ? ( $this->active_code( sanitize_key( (string) get_user_meta( $user_id, self::USER_META, true ) ) ) ?? 'all' ) : 'all';
	}

	public function select( string $language ): bool {
		$language = sanitize_key( $language );
		$user_id  = get_current_user_id();
		if ( 1 > $user_id || ( 'all' !== $language && null === $this->active_code( $language ) ) ) {
			return false;
		}
		update_user_meta( $user_id, self::USER_META, $language );
		$this->context->replace( $this->language_context( $language, 'admin' ) );
		return true;
	}

	public function apply(): void {
		if ( is_admin() && is_user_logged_in() ) {
			$editor = $this->editor_upload_language();
			$this->context->replace( $this->language_context( $editor ?? $this->selected(), null === $editor ? 'admin' : 'editor-upload' ) );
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
		wp_safe_redirect( $this->validate_admin_redirect( is_string( $raw_redirect ) ? sanitize_text_field( wp_unslash( $raw_redirect ) ) : '' ) );
		exit;
	}

	public function selection_url( string $language, string $redirect = '' ): string {
		if ( '' === $redirect ) {
			$raw_uri  = $_SERVER['REQUEST_URI'] ?? '';
			$redirect = network_site_url( is_string( $raw_uri ) ? sanitize_text_field( wp_unslash( $raw_uri ) ) : '' );
		}
		$args = array(
			'action'      => 'pwmlang_set_admin_language',
			'language'    => $language,
			'redirect_to' => rawurlencode( $this->validate_admin_redirect( $redirect ) ),
		);
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::NONCE_ACTION );
	}

	public function new_content_language( mixed $fallback, mixed $post_id = 0, mixed $_post = null ): mixed {
		unset( $post_id, $_post );
		$default = $this->languages->default();
		return ! is_string( $fallback ) || ( null !== $default && $fallback !== $default->code ) ? $fallback : $this->default_new_language( $fallback );
	}

	public function dispatch_rest( mixed $dispatch_result, mixed $request = null, mixed $_route = '', mixed $handler = array() ): mixed {
		unset( $_route );
		if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request || ! is_array( $handler ) || ! is_callable( $handler['callback'] ?? null ) ) {
			return $dispatch_result;
		}
		$referer = (string) $request->get_header( 'referer' );
		if ( ! is_user_logged_in() || ! $this->allowed() || ! $this->is_admin_referer( $referer ) ) {
			return null;
		}
		$editor = $this->editor_rest_language( $request, $referer );
		$result = $this->context->within_context( $this->language_context( $editor ?? $this->selected(), null === $editor ? 'admin-rest' : 'editor-rest' ), static fn(): mixed => call_user_func( $handler['callback'], $request ) );
		return null === $result ? rest_ensure_response( null ) : $result;
	}

	public function new_term_language( mixed $fallback, mixed $taxonomy = '', mixed $_args = array() ): mixed {
		unset( $_args );
		return ! is_string( $fallback ) || ! is_string( $taxonomy ) ? $fallback : ( $this->native_post_edit_language( $taxonomy ) ?? $this->default_new_language( $fallback ) );
	}

	public function scope_native_term_lookup( mixed $args, mixed $_term = '', mixed $taxonomy = '', mixed $_parent_term = null ): mixed {
		unset( $_term, $_parent_term );
		$language = is_array( $args ) && is_string( $taxonomy ) ? $this->native_post_edit_language( $taxonomy ) : null;
		if ( is_array( $args ) && null !== $language ) {
			$args['language']        = $language;
			$args['suppress_filter'] = false;
		}
		return $args;
	}

	public function allowed(): bool {
		return is_user_logged_in() && (
			array_any( array( 'manage_options', 'edit_posts', 'upload_files', 'moderate_comments' ), static fn( string $cap ): bool => current_user_can( $cap ) )
			|| array_any( get_taxonomies( array( 'show_ui' => true ), 'objects' ), static fn( WP_Taxonomy $tax ): bool => current_user_can( $tax->cap->edit_terms ) )
			|| array_any( get_post_types( array( 'show_ui' => true ), 'objects' ), static fn( WP_Post_Type $pt ): bool => isset( $pt->cap->edit_posts ) && current_user_can( $pt->cap->edit_posts ) )
		);
	}

	private function native_post_edit_language( string $taxonomy ): ?string {
		if ( null === $this->types || null === $this->post_languages || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return null;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verifies the matching inline/bulk nonce before trusting submitted post IDs.
		$action    = is_scalar( $_POST['action'] ?? null ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : '';
		$action2   = is_scalar( $_POST['action2'] ?? null ) ? sanitize_key( wp_unslash( (string) $_POST['action2'] ) ) : '';
		$inline    = 'inline-save' === $action;
		$raw_nonce = $inline || 'edit' === $action || 'edit' === $action2 ? ( $_POST[ $inline ? '_inline_edit' : '_wpnonce' ] ?? null ) : null;
		$nonce     = is_scalar( $raw_nonce ) ? sanitize_text_field( wp_unslash( (string) $raw_nonce ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $inline ? 'inlineeditnonce' : 'bulk-posts' ) ) {
			return null;
		}
		$raw_ids = $inline ? array( $_POST['post_ID'] ?? null ) : ( is_array( $_POST['post'] ?? null ) ? $_POST['post'] : array() );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$post_ids = array_values( array_unique( array_filter( array_map( static fn( mixed $v ): int => is_scalar( $v ) ? absint( wp_unslash( (string) $v ) ) : 0, $raw_ids ) ) ) );
		if ( array() === $post_ids ) {
			return null;
		}
		sort( $post_ids );
		$cache_key = get_current_user_id() . '|' . $action . '|' . $action2 . '|' . $nonce . '|' . implode( ',', $post_ids );
		if ( array_key_exists( $cache_key, $this->native_edit_cache ) ) {
			return $this->native_edit_cache[ $cache_key ];
		}
		_prime_post_caches( $post_ids, false, false );
		$codes    = $this->post_languages->languages( $post_ids );
		$language = null;
		foreach ( $post_ids as $post_id ) {
			$resolved = $this->is_editable_linked_post( $post_id ) ? $this->active_code( $codes[ $post_id ] ?? '', true ) : null;
			if ( null === $resolved || ( null !== $language && $resolved !== $language ) ) {
				$language = null;
				break;
			}
			$language = $resolved;
		}
		$this->native_edit_cache[ $cache_key ] = $language;
		return $language;
	}

	private function editor_rest_language( WP_REST_Request $request, string $referer ): ?string {
		if ( null === $this->types || null === $this->post_languages ) {
			return null;
		}
		$parts = wp_parse_url( $referer );
		if ( ! is_array( $parts ) || ! $this->matches_admin_path( $parts['path'] ?? null, 'post.php' ) ) {
			return null;
		}
		$query = array();
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$post_id = 'edit' === ( $query['action'] ?? '' ) ? absint( $query['post'] ?? 0 ) : 0;
		$route   = $request->get_route();
		$is_ok   = 0 < $post_id && ( ( 'POST' === $request->get_method() && $this->types->is_linked_post_type( 'attachment' ) && ( '/wp/v2/media' === $route || 1 === preg_match( '#^/wp/v2/media/\d+/(?:sideload|finalize)$#', $route ) ) ) || $this->is_linked_taxonomy_route( $route ) );
		return $is_ok && $this->is_editable_linked_post( $post_id ) ? $this->active_code( $this->post_languages->language( $post_id ), true ) : null;
	}

	private function editor_upload_language(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only context before wp_ajax_upload_attachment() verifies the nonce.
		$action  = is_scalar( $_REQUEST['action'] ?? null ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		$raw_uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( null === $this->types || null === $this->post_languages || 'upload-attachment' !== $action || ! $this->types->is_linked_post_type( 'attachment' ) || ! $this->matches_admin_path( wp_parse_url( is_string( $raw_uri ) ? sanitize_text_field( wp_unslash( $raw_uri ) ) : '', PHP_URL_PATH ), 'async-upload.php' ) ) {
			return null;
		}
		$post_id = is_scalar( $_REQUEST['post_id'] ?? null ) ? absint( wp_unslash( (string) $_REQUEST['post_id'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $this->is_editable_linked_post( $post_id ) ? $this->active_code( $this->post_languages->language( $post_id ), true ) : null;
	}

	private function is_editable_linked_post( int $post_id ): bool {
		$post = 0 < $post_id ? get_post( $post_id ) : null;
		return $post instanceof WP_Post && null !== $this->types && $this->types->is_linked_post_type( $post->post_type ) && current_user_can( 'edit_post', $post_id );
	}

	private function default_new_language( string $fallback ): string {
		$current = $this->context->current();
		$editor  = in_array( $current->source, array( 'editor-rest', 'editor-upload' ), true ) && null !== $current->code ? $this->active_code( $current->code, true ) : null;
		if ( null !== $editor ) {
			return $editor;
		}
		$selected = $this->selected();
		return 'all' !== $selected ? $selected : ( $this->languages->default()->code ?? $fallback );
	}

	private function is_linked_taxonomy_route( string $route ): bool {
		return null !== $this->types && array_any(
			$this->types->linked_taxonomies(),
			static function ( string $taxonomy ) use ( $route ): bool {
				$obj = get_taxonomy( $taxonomy );
				return false !== $obj && $obj->show_in_rest && '/' . trim( is_string( $obj->rest_namespace ) && '' !== $obj->rest_namespace ? $obj->rest_namespace : 'wp/v2', '/' ) . '/' . ( is_string( $obj->rest_base ) && '' !== $obj->rest_base ? $obj->rest_base : $taxonomy ) === $route;
			}
		);
	}

	private function active_code( string $code, bool $internal = false ): ?string {
		$language = 2 === strlen( $code ) ? ( $internal ? $this->languages->get_for_internal_read( $code ) : $this->languages->get( $code ) ) : null;
		return null !== $language && $language->active ? $language->code : null;
	}
	private function language_context( string $language, string $source ): Language_Context {
		return new Language_Context( 'all' === $language ? null : $language, 'all' === $language, $source );
	}
	private function matches_admin_path( mixed $path, string $script ): bool {
		$expected = wp_parse_url( admin_url( $script ), PHP_URL_PATH );
		return is_string( $path ) && is_string( $expected ) && hash_equals( $expected, $path );
	}
	private function is_admin_referer( string $referer ): bool {
		$ref   = wp_parse_url( $referer );
		$admin = wp_parse_url( admin_url() );
		return is_array( $ref ) && is_array( $admin ) && strtolower( (string) ( $ref['scheme'] ?? '' ) ) === strtolower( (string) ( $admin['scheme'] ?? '' ) ) && strtolower( (string) ( $ref['host'] ?? '' ) ) === strtolower( (string) ( $admin['host'] ?? '' ) ) && (int) ( $ref['port'] ?? 0 ) === (int) ( $admin['port'] ?? 0 ) && str_starts_with( (string) ( $ref['path'] ?? '' ), (string) ( $admin['path'] ?? '/wp-admin/' ) );
	}
	private function validate_admin_redirect( string $redirect ): string {
		$fallback = admin_url();
		$redirect = wp_validate_redirect( $redirect, $fallback );
		return $this->is_admin_referer( $redirect ) ? $redirect : $fallback;
	}
}
