<?php
/**
 * Frontend routing, redirect negotiation, and Reading Settings resolution.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use WP;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Coordinates frontend language context, front/posts page routing, and safe redirects.
 */
final class Request_Router implements Hookable {

	private static int $resolving_front_page_depth = 0;

	/** @var Closure(WP_Post): string */
	private Closure $exact_post_url;

	private Exact_Request_Path $exact_paths;

	/**
	 * @param callable(WP_Post): string $exact_post_url Exact post URL resolver.
	 */
	public function __construct(
		private Request_Context $request,
		private Language_Catalog $languages,
		private Scoped_Context $context,
		private Post_Translations $translations,
		private Content_Mode_Registry $types,
		private Canonical_Redirect_Policy $canonical_policy,
		private Browser_Language_Parser $browser,
		private Preference_Cookie $cookie,
		callable $exact_post_url,
		?Exact_Request_Path $exact_paths = null
	) {
		$this->exact_post_url = Closure::fromCallable( $exact_post_url );
		$this->exact_paths    = $exact_paths ?? new Exact_Request_Path();
	}

	public function register_hooks(): void {
		add_action( 'after_setup_theme', array( $this, 'resolve_early_context' ), 0 );
		add_action( 'init', array( $this, 'resolve_early_context' ), 0 );
		add_action( 'parse_request', array( $this, 'parse_request' ), 1 );
		add_action( 'pre_get_posts', array( $this, 'route_front_page' ), 0 );
		add_action( 'template_redirect', array( $this, 'dispatch' ), 0 );
		add_filter( 'option_page_on_front', array( $this, 'filter_front_page_id' ) );
		add_filter( 'option_page_for_posts', array( $this, 'filter_posts_page_id' ) );
		add_filter( 'redirect_canonical', array( $this, 'filter_canonical_redirect' ), 10, 2 );
		add_filter( 'old_slug_redirect_url', array( $this, 'filter_old_slug_redirect' ) );
	}

	/**
	 * Resolve an active frontend folder language before init priority 10.
	 */
	public function resolve_early_context(): void {
		if ( ! $this->request->eligible() ) {
			return;
		}
		$code = $this->request->active_folder();
		if ( null !== $code ) {
			$this->context->replace( new Language_Context( $code, false, 'folder', array( 'segment' => $code ) ) );
			return;
		}

		$this->context->replace( new Language_Context( $this->languages->default()?->code, false, 'default' ) );
	}

	public function parse_request( mixed $wp ): void {
		if ( ! $wp instanceof WP || ! $this->request->eligible() ) {
			return;
		}
		$code = $this->request->folder();
		if ( null !== $code ) {
			$wp->query_vars['language'] = $code;
			$this->context->replace( new Language_Context( $code, false, 'folder', array( 'segment' => $code ) ) );
			return;
		}

		$this->context->replace( new Language_Context( $this->languages->default()?->code, false, 'default' ) );
	}

	public function route_front_page( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! $this->request->eligible() || 'page' !== get_option( 'show_on_front' ) ) {
			return;
		}
		$folder = $this->request->folder();
		if ( null === $folder || '/' !== $this->request->unprefixed_path() ) {
			return;
		}
		$target = $this->configured_page_target( $this->raw_front_page_id(), $folder );
		if ( null === $target ) {
			$query->set( 'post__in', array( 0 ) );
			$query->set( '_pwmlang_missing_front_page', true );
			return;
		}
		$query->set( 'page_id', $target );
		$query->set( 'post_type', 'page' );
		$query->is_page     = true;
		$query->is_singular = true;
		$query->is_home     = false;
	}

	public function filter_front_page_id( mixed $page_id ): mixed {
		if ( 0 < self::$resolving_front_page_depth ) {
			return $page_id;
		}
		$source = absint( $page_id );
		if ( 0 === $source || ! $this->request->eligible() ) {
			return $page_id;
		}
		$folder = $this->request->folder();
		if ( null === $folder ) {
			return $page_id;
		}

		++self::$resolving_front_page_depth;
		try {
			return $this->configured_page_target( $source, $folder ) ?? $page_id;
		} finally {
			--self::$resolving_front_page_depth;
		}
	}

	public function filter_posts_page_id( mixed $page_id ): mixed {
		$source = absint( $page_id );
		if ( 0 === $source || ! $this->request->eligible() ) {
			return $page_id;
		}
		$folder = $this->request->folder();
		if ( null === $folder ) {
			return $page_id;
		}

		return $this->configured_page_target( $source, $folder ) ?? $page_id;
	}

	/** @return array{url:string,status:int,preference:bool}|null */
	public function decision( ?WP_Query $query = null ): ?array {
		if ( ! $this->request->eligible() ) {
			return null;
		}
		$folder  = $this->request->folder();
		$query ??= $GLOBALS['wp_query'] ?? null;

		if ( null === $folder ) {
			if ( in_array( $this->request->first_segment(), $this->languages->retired_codes(), true ) ) {
				$this->set_404( $query );
				return null;
			}

			return $this->preference_decision();
		}

		if ( ! in_array( $folder, $this->request->active_codes(), true ) ) {
			$this->enforce_inactive_language( $query );
			return null;
		}

		$decision = $this->exact_post_decision( $query, $folder );
		if ( null !== $decision ) {
			return $decision;
		}
		$this->enforce_missing_front_page( $query, $folder );

		return null;
	}

	public function dispatch(): void {
		$decision = $this->decision();
		if ( null !== $decision ) {
			if ( $this->send_redirect( $decision['url'], $decision['status'], $decision['preference'] ) ) {
				exit;
			}
			return;
		}

		$preference = $this->preference_language();
		if ( null !== $preference ) {
			$this->cookie->store( $preference );
		}
	}

	public function preference_language( ?WP_Query $query = null ): ?string {
		if ( ! $this->request->eligible() ) {
			return null;
		}
		$folder = $this->request->active_folder();
		if ( null === $folder ) {
			return null;
		}
		$query ??= $GLOBALS['wp_query'] ?? null;
		if ( $query instanceof WP_Query && $query->is_404() ) {
			return null;
		}
		if ( $this->cookie->read( $this->request->active_codes() ) === $folder ) {
			return null;
		}

		return $folder;
	}

	public function filter_canonical_redirect( mixed $redirect_url, mixed $requested_url = '' ): mixed {
		if ( ( ! is_string( $redirect_url ) && false !== $redirect_url ) || ! is_string( $requested_url ) ) {
			return $redirect_url;
		}
		$redirect_url = $this->canonical_policy->repair_public_path( $redirect_url, (string) get_option( 'home' ), $this->request->all_codes() );
		$query        = $GLOBALS['wp_query'] ?? null;
		if ( ( is_string( $redirect_url ) && $redirect_url === $requested_url ) || $this->canonical_policy->is_self_redirect( $redirect_url, $this->request->uri() ) ) {
			return false;
		}
		$folder = $this->request->folder();
		if ( in_array( $this->request->first_segment(), $this->languages->retired_codes(), true ) || ( null !== $folder && ! in_array( $folder, $this->request->active_codes(), true ) ) ) {
			return false;
		}
		if ( null !== $folder && $query instanceof WP_Query && $query->is_404() ) {
			return false;
		}

		return $redirect_url;
	}

	public function filter_old_slug_redirect( mixed $redirect_url ): mixed {
		if ( ! is_string( $redirect_url ) && false !== $redirect_url ) {
			return $redirect_url;
		}

		return $this->canonical_policy->is_self_redirect( $redirect_url, $this->request->uri() ) ? false : $redirect_url;
	}

	/**
	 * Return the explicit cache-isolation headers for preference redirects.
	 *
	 * @return array<string, string>
	 */
	public static function preference_headers(): array {
		return array(
			'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
			'Vary'          => 'Cookie, Accept-Language',
		);
	}

	/** @return array{url:string,status:int,preference:bool}|null */
	private function preference_decision(): ?array {
		$selected = $this->cookie->read( $this->request->active_codes() )
		?? $this->browser->match( $this->request->accept_language(), $this->languages->all( true ) )
		?? $this->languages->default()?->code;
		if ( null === $selected ) {
			return null;
		}

		return array(
			'url'        => $this->request->absolute_url( $this->request->prefix( $selected ) ),
			'status'     => 302,
			'preference' => true,
		);
	}

	/** @return array{url:string,status:int,preference:bool}|null */
	private function exact_post_decision( ?WP_Query $query, string $folder ): ?array {
		$object = $query instanceof WP_Query ? $this->resolved_exact_post( $query ) : null;
		if ( ! $object instanceof WP_Post ) {
			return null;
		}
		$url           = ( $this->exact_post_url )( $object );
		$target_folder = $this->request->url_language( $url );
		if ( null === $target_folder || $target_folder === $folder || ! in_array( $target_folder, $this->request->active_codes(), true ) ) {
			return null;
		}

		return array(
			'url'        => $url,
			'status'     => 301,
			'preference' => false,
		);
	}

	private function resolved_exact_post( WP_Query $query ): ?WP_Post {
		$exact_id = $this->exact_post_id( $query );
		if ( 0 === $exact_id ) {
			return null;
		}
		$object = $query->get_queried_object();
		if ( ! $object instanceof WP_Post || $object->ID !== $exact_id ) {
			$object = get_post( $exact_id );
		}
		if ( ! $object instanceof WP_Post ) {
			return null;
		}
		if ( $query->is_preview() ) {
			return $this->exact_paths->is_valid_preview( $object->ID ) && current_user_can( 'edit_post', $object->ID ) ? $object : null;
		}
		if ( ! in_array( $this->request->unprefixed_path(), array( '/', '/index.php', '/index.php/' ), true ) ) {
			return null;
		}

		return is_post_publicly_viewable( $object ) || current_user_can( 'read_post', $object->ID ) ? $object : null;
	}

	private function exact_post_id( WP_Query $query ): int {
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			$id = absint( $query->get( $key ) );
			if ( 0 < $id ) {
				return $id;
			}
		}

		return 0;
	}

	private function enforce_missing_front_page( ?WP_Query $query, string $folder ): void {
		if ( ! $query instanceof WP_Query || 'page' !== get_option( 'show_on_front' ) ) {
			return;
		}
		if ( $query->get( '_pwmlang_missing_front_page' ) ) {
			$this->set_404( $query );
			return;
		}
		if ( $query->is_front_page() && null === $this->configured_page_target( $this->raw_front_page_id(), $folder ) ) {
			$this->set_404( $query );
		}
	}

	private function raw_front_page_id(): int {
		++self::$resolving_front_page_depth;
		try {
			return absint( get_option( 'page_on_front' ) );
		} finally {
			--self::$resolving_front_page_depth;
		}
	}

	private function configured_page_target( int $source, string $folder ): ?int {
		$post = get_post( $source );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		if ( ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return $source;
		}
		if ( $folder === $this->request->url_language( ( $this->exact_post_url )( $post ) ) ) {
			return $source;
		}

		return $this->translations->get_translation( $source, $folder );
	}

	private function enforce_inactive_language( ?WP_Query $query ): void {
		if ( ! $query instanceof WP_Query ) {
			return;
		}
		$object = $query->get_queried_object();
		if ( $object instanceof WP_Post && $query->is_singular() && is_user_logged_in() && current_user_can( 'edit_post', $object->ID ) ) {
			return;
		}
		if ( $object instanceof WP_Term && ( $query->is_category() || $query->is_tag() || $query->is_tax() ) && is_user_logged_in() && current_user_can( 'edit_term', $object->term_id ) ) {
			return;
		}
		$this->set_404( $query );
	}

	private function set_404( ?WP_Query $query ): void {
		if ( $query instanceof WP_Query ) {
			$query->set_404();
			status_header( 404 );
		}
	}

	private function send_redirect( string $url, int $status, bool $preference_dependent = false ): bool {
		if ( ! in_array( $status, array( 301, 302 ), true ) ) {
			return false;
		}
		$url = wp_validate_redirect( str_replace( array( "\r", "\n" ), '', $url ), home_url( '/' ) );
		if ( $preference_dependent && ! headers_sent() ) {
			nocache_headers();
			foreach ( self::preference_headers() as $name => $value ) {
				header( $name . ': ' . $value, 'Cache-Control' === $name );
			}
		}

		return wp_safe_redirect( $url, $status, 'PressWOW Multi-Language' );
	}
}
