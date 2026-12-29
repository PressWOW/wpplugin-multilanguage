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
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use WP;
use WP_Post;
use WP_Query;
use WP_Term;

/** Coordinates frontend language context, front/posts page routing, and safe redirects. */
final class Request_Router implements Hookable {

	private static int $resolving_front_page_depth = 0;

	/** @var Closure(WP_Post): string */
	private Closure $exact_post_url;

	/** @var array<string, ?int> */
	private array $page_target_cache = array();

	private Cache_Versions $cache_versions;
	private string $page_target_version = '';

	/** @param callable(WP_Post): string $exact_post_url Exact post URL resolver. */
	public function __construct( private Request_Context $request, private Language_Catalog $languages, private Scoped_Context $context, private Post_Translations $translations, private Content_Mode_Registry $types, private Canonical_Redirect_Policy $canonical_policy, private Browser_Language_Parser $browser, private Preference_Cookie $cookie, callable $exact_post_url, private ?Language_Availability $availability = null, private ?Post_Language_Reader $post_languages = null, ?Cache_Versions $cache_versions = null ) {
		$this->exact_post_url = $exact_post_url( ... );
		$this->cache_versions = $cache_versions ?? new Cache_Versions();
	}

	public function register_hooks(): void {
		foreach ( array( array( 'after_setup_theme', 'resolve_early_context', 0, 1 ), array( 'init', 'resolve_early_context', 0, 1 ), array( 'parse_request', 'parse_request', 1, 1 ), array( 'pre_get_posts', 'route_front_page', 0, 1 ), array( 'template_redirect', 'dispatch', 0, 1 ), array( 'option_page_on_front', 'filter_front_page_id', 10, 1 ), array( 'option_page_for_posts', 'filter_posts_page_id', 10, 1 ), array( 'redirect_canonical', 'filter_canonical_redirect', 10, 2 ), array( 'old_slug_redirect_url', 'filter_old_slug_redirect', 10, 1 ) ) as list( $hook, $method, $prio, $args ) ) {
			add_filter( $hook, array( $this, $method ), $prio, $args );
		}
	}

	public function resolve_early_context(): void {
		if ( $this->request->eligible() ) {
			$this->replace_folder_context( $this->request->active_folder() );
		}
	}

	public function parse_request( mixed $wp ): void {
		if ( $wp instanceof WP && $this->request->eligible() ) {
			$code = $this->request->folder();
			if ( null !== $code ) {
				$wp->query_vars['language'] = $code;
			}
			$this->replace_folder_context( $code );
		}
	}

	public function route_front_page( mixed $query ): void {
		$folder = ( $query instanceof WP_Query && $query->is_main_query() && $this->request->eligible() && 'page' === get_option( 'show_on_front' ) && '/' === $this->request->unprefixed_path() ) ? $this->request->folder() : null;
		if ( null === $folder ) {
			return;
		}
		$target = $this->configured_page_target( $this->with_front_guard( static fn(): int => absint( get_option( 'page_on_front' ) ) ), $folder );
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
		return $this->filter_configured_page_id( $page_id, true );
	}

	public function filter_posts_page_id( mixed $page_id ): mixed {
		return $this->filter_configured_page_id( $page_id, false );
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
			$selected = $this->cookie->read( $this->request->active_codes() ) ?? $this->browser->match( $this->request->accept_language(), $this->languages->all( true ) ) ?? $this->languages->default()?->code;
			return null === $selected ? null : $this->redirect_decision( $this->request->absolute_url( $this->request->prefix( $selected ) ), 302, true );
		}
		if ( ! in_array( $folder, $this->request->active_codes(), true ) ) {
			$object = $query instanceof WP_Query ? $query->get_queried_object() : null;
			if ( $query instanceof WP_Query && ( ! is_user_logged_in() || ! ( ( $object instanceof WP_Post && $query->is_singular() && current_user_can( 'edit_post', $object->ID ) ) || ( $object instanceof WP_Term && ( $query->is_category() || $query->is_tag() || $query->is_tax() ) && current_user_can( 'edit_term', $object->term_id ) ) ) ) ) {
				$this->set_404( $query );
			}
			return null;
		}
		$object = $query instanceof WP_Query ? $this->resolved_exact_post( $query ) : null;
		if ( $object instanceof WP_Post ) {
			$url           = ( $this->exact_post_url )( $object );
			$target_folder = $this->request->url_language( $url );
			if ( null !== $target_folder && $target_folder !== $folder && in_array( $target_folder, $this->request->active_codes(), true ) ) {
				return $this->redirect_decision( $url, 301, false );
			}
		}
		if ( $query instanceof WP_Query && 'page' === get_option( 'show_on_front' ) && ( $query->get( '_pwmlang_missing_front_page' ) || ( $query->is_front_page() && null === $this->configured_page_target( $this->with_front_guard( static fn(): int => absint( get_option( 'page_on_front' ) ) ), $folder ) ) ) ) {
			$this->set_404( $query );
		}
		return null;
	}

	public function dispatch(): void {
		$decision = $this->decision();
		if ( null === $decision ) {
			$preference = $this->preference_language();
			if ( null !== $preference ) {
				$this->cookie->store( $preference );
			}
			return;
		}
		if ( ! in_array( $decision['status'], array( 301, 302 ), true ) ) {
			return;
		}
		$url = wp_validate_redirect( str_replace( array( "\r", "\n" ), '', $decision['url'] ), home_url( '/' ) );
		if ( $decision['preference'] && ! headers_sent() ) {
			nocache_headers();
			foreach ( self::preference_headers() as $name => $value ) {
				header( $name . ': ' . $value, 'Cache-Control' === $name );
			}
		}
		if ( wp_safe_redirect( $url, $decision['status'], 'PressWOW Multi-Language' ) ) {
			exit;
		}
	}

	public function preference_language( ?WP_Query $query = null ): ?string {
		$folder  = $this->request->eligible() ? $this->request->active_folder() : null;
		$query ??= $GLOBALS['wp_query'] ?? null;
		return ( null === $folder || ( $query instanceof WP_Query && $query->is_404() ) || $this->cookie->read( $this->request->active_codes() ) === $folder ) ? null : $folder;
	}

	public function filter_canonical_redirect( mixed $redirect_url, mixed $requested_url = '' ): mixed {
		if ( ( ! is_string( $redirect_url ) && false !== $redirect_url ) || ! is_string( $requested_url ) ) {
			return $redirect_url;
		}
		$redirect_url = $this->canonical_policy->repair_public_path( $redirect_url, (string) get_option( 'home' ), $this->request->all_codes() );
		$query        = $GLOBALS['wp_query'] ?? null;
		$folder       = $this->request->folder();
		if ( ( is_string( $redirect_url ) && $redirect_url === $requested_url ) || $this->canonical_policy->is_self_redirect( $redirect_url, $this->request->uri() ) || in_array( $this->request->first_segment(), $this->languages->retired_codes(), true ) || ( null !== $folder && ( ! in_array( $folder, $this->request->active_codes(), true ) || ( $query instanceof WP_Query && $query->is_404() ) ) ) ) {
			return false;
		}
		return $redirect_url;
	}

	public function filter_old_slug_redirect( mixed $redirect_url ): mixed {
		return ( is_string( $redirect_url ) || false === $redirect_url ) && $this->canonical_policy->is_self_redirect( $redirect_url, $this->request->uri() ) ? false : $redirect_url;
	}

	/** @return array<string, string> */
	public static function preference_headers(): array {
		return array(
			'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
			'Vary'          => 'Cookie, Accept-Language',
		);
	}

	/** @return array{url:string,status:int,preference:bool} */
	private function redirect_decision( string $url, int $status, bool $preference ): array {
		return array(
			'url'        => $url,
			'status'     => $status,
			'preference' => $preference,
		);
	}

	private function replace_folder_context( ?string $code ): void {
		$this->context->replace( null !== $code ? new Language_Context( $code, false, 'folder', array( 'segment' => $code ) ) : new Language_Context( $this->languages->default()?->code, false, 'default' ) );
	}

	private function filter_configured_page_id( mixed $page_id, bool $guard_front ): mixed {
		$source = absint( $page_id );
		$folder = ( ! ( $guard_front && 0 < self::$resolving_front_page_depth ) && 0 < $source && $this->request->eligible() ) ? $this->request->folder() : null;
		if ( null === $folder ) {
			return $page_id;
		}
		return $guard_front ? $this->with_front_guard( fn(): mixed => $this->configured_page_target( $source, $folder ) ?? $page_id ) : ( $this->configured_page_target( $source, $folder ) ?? $page_id );
	}

	/**
	 * @template T
	 * @param callable(): T $callback Guarded operation.
	 * @return T
	 */
	private function with_front_guard( callable $callback ): mixed {
		++self::$resolving_front_page_depth;
		try {
			return $callback();
		} finally {
			--self::$resolving_front_page_depth;
		}
	}

	private function resolved_exact_post( WP_Query $query ): ?WP_Post {
		$exact_id = array_values( array_filter( array( absint( $query->get( 'p' ) ), absint( $query->get( 'page_id' ) ), absint( $query->get( 'attachment_id' ) ) ) ) )[0] ?? 0;
		$object   = 0 < $exact_id ? $query->get_queried_object() : null;
		$object   = ( $object instanceof WP_Post && $object->ID === $exact_id ) ? $object : ( 0 < $exact_id ? get_post( $exact_id ) : null );
		if ( ! $object instanceof WP_Post ) {
			return null;
		}
		return $query->is_preview()
		? ( Request_Context::is_valid_preview( $object->ID ) && current_user_can( 'edit_post', $object->ID ) ? $object : null )
		: ( in_array( $this->request->unprefixed_path(), array( '/', '/index.php', '/index.php/' ), true ) && ( is_post_publicly_viewable( $object ) || current_user_can( 'read_post', $object->ID ) ) ? $object : null );
	}

	private function configured_page_target( int $source, string $folder ): ?int {
		$post = get_post( $source );
		if ( ! $post instanceof WP_Post || ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return $post instanceof WP_Post ? $source : null;
		}
		$version = $this->cache_versions->get( 'posts' ) . ':' . (string) wp_cache_get_last_changed( 'posts' );
		if ( $version !== $this->page_target_version ) {
			$this->page_target_cache   = array();
			$this->page_target_version = $version;
		}
		$key = $source . ':' . $folder;
		if ( ! array_key_exists( $key, $this->page_target_cache ) ) {
			$raw = get_object_vars( $post )['language'] ?? null;
			$raw = is_string( $raw ) && '' !== $raw ? $raw : ( $this->post_languages?->language( $post->ID ) ?? '' );
			try {
				$raw = ( '' !== $raw && null !== $this->availability ) ? $this->availability->canonical_code( $raw ) : $raw;
			} catch ( \DomainException ) {
				$raw = '';
			}
			$this->page_target_cache[ $key ] = $folder === $raw ? $source : $this->translations->get_translation( $source, $folder );
		}
		return $this->page_target_cache[ $key ];
	}

	private function set_404( ?WP_Query $query ): void {
		if ( $query instanceof WP_Query ) {
			$query->set_404();
			status_header( 404 );
		}
	}
}
