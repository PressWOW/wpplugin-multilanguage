<?php
/**
 * WordPress link resolution and URL projection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use WP_Comment;
use WP_Post;
use WP_Term;

/** Generates contextual and exact multilingual object and archive URLs. */
final class Link_Resolver implements Hookable {

	private static int $exact_depth = 0;

	/** @var array<int, string> */
	private array $term_languages = array();

	/** @var array<int, true> */
	private array $front_page_cache_ids = array();

	private Cache_Versions $cache_versions;
	private int $front_page_cache_id      = 0;
	private int $front_page_cache_version = -1;
	private ?string $cached_home_url      = null;
	private ?string $cached_home_host     = null;
	private bool $filtering_comment_link  = false;

	public function __construct( private Language_Catalog $languages, private Language_Availability $availability, private Content_Mode_Registry $types, private Post_Translations $post_translations, private Term_Translations $term_translations, private Scoped_Context $context, private Language_Path $paths, private Canonical_Redirect_Policy $public_origin, private Term_Language_Reader $term_language_reader, private Term_Identity_Reader $term_identities, ?Cache_Versions $cache_versions = null ) {
		$this->cache_versions = $cache_versions ?? new Cache_Versions();
	}

	public function register_hooks(): void {
		foreach ( array( array( 'post_link', 'filter_post_link', 20, 2 ), array( 'post_type_link', 'filter_post_link', 20, 2 ), array( 'page_link', 'filter_page_link', 20, 2 ), array( 'attachment_link', 'filter_page_link', 20, 2 ), array( 'preview_post_link', 'filter_preview_link', 20, 2 ), array( 'get_comment_link', 'filter_comment_link', 20, 3 ), array( 'term_link', 'filter_term_link', 20, 2 ), array( 'media_row_actions', 'filter_media_row_actions', 9, 2 ), array( 'pwmlang_language_changed', 'clear_term_language_cache', 10, 2 ) ) as list( $hook, $method, $prio, $args ) ) {
			add_filter( $hook, array( $this, $method ), $prio, $args );
		}
		foreach ( array( 'home_url', 'post_type_archive_link', 'post_type_archive_feed_link', 'author_link', 'author_feed_link', 'year_link', 'month_link', 'day_link', 'search_link', 'search_feed_link', 'feed_link', 'taxonomy_feed_link', 'category_feed_link', 'tag_feed_link', 'post_comments_feed_link', 'get_pagenum_link', 'get_comments_pagenum_link' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_generic_link' ), 20 );
		}
	}

	public function clear_term_language_cache( mixed $kind, mixed $object_id = 0 ): void {
		if ( 'term' === $kind && is_numeric( $object_id ) ) {
			unset( $this->term_languages[ (int) $object_id ] );
		}
	}

	public function post_url( int|WP_Post $post ): string {
		$post = get_post( $post );
		return $post instanceof WP_Post ? $this->exact_post_url( 0 < self::$exact_depth ? $post : $this->select_contextual_post( $post ) ) : '';
	}

	public function exact_post_url( int|WP_Post $post, ?string $language = null ): string {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$integrated = $this->types->is_integrated_post_type( $post->post_type );
		$linked     = ! $integrated && $this->types->is_linked_post_type( $post->post_type );
		return $this->resolve_exact_url( $integrated, $linked, $linked && $this->is_front_page_translation( $post ) ? static fn(): string => home_url( '/' ) : static fn(): string => (string) get_permalink( $post ), $language, fn(): string => $this->canonical_or_empty( get_object_vars( $post )['language'] ?? null, true ) );
	}

	public function term_url( int|WP_Term $term, string $taxonomy = '' ): string {
		$term = get_term( $term, $taxonomy );
		return $term instanceof WP_Term ? $this->exact_term_url( 0 < self::$exact_depth ? $term : $this->select_contextual_term( $term ) ) : '';
	}

	public function exact_term_url( int|WP_Term $term, string $taxonomy = '', ?string $language = null ): string {
		$term = get_term( $term, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$base = static function () use ( $term ): string {
			$link = get_term_link( $term );
			return is_wp_error( $link ) ? '' : $link;
		};
		return $this->resolve_exact_url( $this->types->is_integrated_taxonomy( $term->taxonomy ), $this->types->is_linked_taxonomy( $term->taxonomy ), $base, $language, fn(): string => $this->term_language( $term, true ) );
	}

	public function contextual_url( string $url ): string {
		$code = ( 0 === self::$exact_depth && '' !== $url && ! $this->context->current()->all_languages ) ? $this->context->current()->code : null;
		return ( null === $code || null === $this->languages->get( $code ) ) ? $url : $this->prefix_url( $url, $code );
	}

	public function project_integrated_url( string $url, ?string $language = null ): string {
		if ( '' === $url || ! $this->public_origin->is_public_origin( $url, (string) get_option( 'home' ) ) ) {
			return '';
		}
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return $url;
		}
		$link = wp_parse_url( $url );
		if ( ! is_array( $link ) ) {
			return '';
		}
		$path = (string) ( $link['path'] ?? '/' );
		if ( $this->paths->is_excluded( $path ) ) {
			return $url;
		}
		$active = array_keys( $this->languages->all( true ) );
		$code   = array_find( null !== $language ? array( $this->canonical_or_empty( $language ) ) : array( $this->context->current()->code, $this->languages->default()->code ?? '' ), static fn( mixed $c ): bool => is_string( $c ) && in_array( $c, $active, true ) );
		if ( ! is_string( $code ) ) {
			return '';
		}
		$link['path'] = $this->paths->prefix( $path, $code, $active );
		return Language_Path::build_url( $link );
	}

	/**
	 * @template T
	 * @param callable(): T $callback Exact operation.
	 * @return T
	 */
	public function with_exact_objects( callable $callback ): mixed {
		++self::$exact_depth;
		try {
			return $callback();
		} finally {
			--self::$exact_depth;
		}
	}

	public function filter_post_link( mixed $url, mixed $post = null ): mixed {
		if ( ! is_string( $url ) || ! $post instanceof WP_Post || 0 < self::$exact_depth ) {
			return $url;
		}
		if ( $this->types->is_integrated_post_type( $post->post_type ) ) {
			return $this->project_integrated_url( $url );
		}
		if ( ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return $url;
		}
		$target = $this->select_contextual_post( $post );
		return $this->finish_filtered_link( $url, $this->canonical_or_empty( get_object_vars( $post )['language'] ?? null, true ), $target->ID !== $post->ID || ( 'attachment' === $post->post_type && 0 < $post->post_parent ) || $this->is_front_page_translation( $post ), fn(): string => $this->exact_post_url( $target ) );
	}

	public function filter_page_link( mixed $url, mixed $post_id = 0 ): mixed {
		$post = ( is_string( $url ) && 0 === self::$exact_depth && is_numeric( $post_id ) ) ? get_post( (int) $post_id ) : null;
		return $post instanceof WP_Post ? $this->filter_post_link( $url, $post ) : $url;
	}

	public function filter_term_link( mixed $url, mixed $term = null ): mixed {
		if ( ! is_string( $url ) || ! $term instanceof WP_Term || 0 < self::$exact_depth ) {
			return $url;
		}
		if ( $this->types->is_integrated_taxonomy( $term->taxonomy ) ) {
			return $this->project_integrated_url( $url );
		}
		if ( ! $this->types->is_linked_taxonomy( $term->taxonomy ) ) {
			return $url;
		}
		$target = $this->select_contextual_term( $term );
		return $this->finish_filtered_link( $url, $this->term_language( $term, true ), $target->term_id !== $term->term_id, fn(): string => $this->exact_term_url( $target ) );
	}

	public function filter_preview_link( mixed $url, mixed $post = null ): mixed {
		$exact = ( is_string( $url ) && $post instanceof WP_Post ) ? $this->exact_post_url( $post ) : '';
		return '' === $exact ? $url : $this->project_preview_url( $url, $exact, $post->ID );
	}

	public function filter_comment_link( mixed $link, mixed $comment = null, mixed $args = array() ): mixed {
		if ( $this->filtering_comment_link || ! is_string( $link ) || ! $comment instanceof WP_Comment || 0 < self::$exact_depth ) {
			return $link;
		}
		$post = get_post( (int) $comment->comment_post_ID );
		$lang = ( $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) ) ? $this->canonical_or_empty( get_object_vars( $post )['language'] ?? null, true ) : '';
		if ( '' === $lang || $lang === $this->contextual_canonical_code() || true !== $this->languages->get( $lang )?->active ) {
			return $link;
		}
		$this->filtering_comment_link = true;
		try {
			return $this->context->with_language( $lang, static fn(): string => get_comment_link( $comment, is_array( $args ) ? $args : array() ) );
		} finally {
			$this->filtering_comment_link = false;
		}
	}

	public function filter_media_row_actions( mixed $actions, mixed $post = null ): mixed {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post || 'attachment' !== $post->post_type || ! $this->types->is_linked_post_type( 'attachment' ) || ! is_string( $actions['view'] ?? null ) ) {
			return $actions;
		}
		$exact = $this->exact_post_url( $post );
		if ( '' === $exact ) {
			unset( $actions['view'] );
			return $actions;
		}
		$view = new \WP_HTML_Tag_Processor( $actions['view'] );
		if ( $view->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$view->set_attribute( 'href', $exact );
			$actions['view'] = $view->get_updated_html();
		}
		return $actions;
	}

	public function filter_generic_link( mixed $url ): mixed {
		return is_string( $url ) && in_array( $this->context->current()->source, array( 'folder', 'scoped', 'admin', 'explicit', 'object' ), true ) ? $this->contextual_url( $url ) : $url;
	}

	/**
	 * @param Closure(): string $base_url     Base URL resolver.
	 * @param Closure(): string $own_language Object language resolver.
	 */
	private function resolve_exact_url( bool $integrated, bool $linked, Closure $base_url, ?string $language, Closure $own_language ): string {
		$url = $this->with_exact_objects( fn(): string => $this->context->with_all_languages( $base_url ) );
		return $integrated ? $this->project_integrated_url( $url, $language ) : ( $linked ? $this->prefix_url( $url, $language ?? $own_language(), array() ) : $url );
	}

	/** @param Closure(): string $exact */
	private function finish_filtered_link( string $url, string $lang, bool $needs_exact, Closure $exact ): string {
		$ctx = $this->contextual_canonical_code();
		return ( $needs_exact || '' === $url || ( null !== $ctx && $lang !== $ctx ) ) ? $exact() : $this->prefix_url( $url, $lang, null !== $ctx ? array( $ctx ) : array() );
	}

	private function contextual_canonical_code(): ?string {
		$current = $this->context->current();
		$code    = ( ! $current->all_languages && in_array( $current->source, array( 'folder', 'scoped', 'admin', 'explicit', 'object' ), true ) ) ? $current->code : null;
		return null !== $code && null !== $this->languages->get( $code ) ? $this->availability->canonical_code( $code ) : null;
	}

	private function select_contextual_post( WP_Post $post ): WP_Post {
		$linkable  = static fn( WP_Post $p ): bool => 'trash' !== $p->post_status && ( is_post_publicly_viewable( $p ) || ( is_user_logged_in() && current_user_can( 'read_post', $p->ID ) ) );
		$preferred = $this->types->is_linked_post_type( $post->post_type ) ? $this->preferred_languages() : array();
		if ( array() === $preferred || ( $linkable( $post ) && $preferred[0] === $this->canonical_or_empty( get_object_vars( $post )['language'] ?? null ) ) ) {
			return $post;
		}
		$map = $this->post_translations->get_map( $post->ID );
		foreach ( $preferred as $language ) {
			$tid    = $map->get( $language );
			$target = null === $tid ? null : get_post( $tid );
			if ( $target instanceof WP_Post && $linkable( $target ) ) {
				return $target;
			}
		}
		return $post;
	}

	private function select_contextual_term( WP_Term $term ): WP_Term {
		$preferred = $this->types->is_linked_taxonomy( $term->taxonomy ) ? $this->preferred_languages() : array();
		if ( array() === $preferred || $preferred[0] === $this->term_language( $term ) ) {
			return $term;
		}
		$map = $this->term_translations->get_map( (int) $term->term_taxonomy_id );
		foreach ( $preferred as $language ) {
			$tt_id  = $map->get( $language );
			$tid    = null === $tt_id ? 0 : $this->term_identities->term_id( $tt_id );
			$target = 0 === $tid ? null : get_term( $tid, $term->taxonomy );
			if ( $target instanceof WP_Term ) {
				return $target;
			}
		}
		return $term;
	}

	private function is_front_page_translation( WP_Post $post ): bool {
		$front_id = ( 'page' === $post->post_type && 'page' === get_option( 'show_on_front' ) ) ? absint( get_option( 'page_on_front' ) ) : 0;
		if ( 0 === $front_id || $post->ID === $front_id ) {
			return 0 !== $front_id;
		}
		$version = $this->cache_versions->get( 'posts' );
		if ( $front_id !== $this->front_page_cache_id || $version !== $this->front_page_cache_version ) {
			$this->front_page_cache_ids     = array_fill_keys( $this->post_translations->get_map( $front_id )->translations(), true );
			$this->front_page_cache_id      = $front_id;
			$this->front_page_cache_version = $version;
		}
		return isset( $this->front_page_cache_ids[ $post->ID ] );
	}

	/** @return array<int, string> */
	private function preferred_languages(): array {
		return array_values( array_filter( array_unique( array_filter( array( $this->context->current()->code, $this->languages->default()?->code ) ) ), fn( string $code ): bool => true === $this->languages->get( $code )?->active ) );
	}

	private function canonical_or_empty( mixed $raw, bool $fallback = false ): string {
		try {
			$lang = ( is_string( $raw ) && '' !== $raw ) ? $this->availability->canonical_code( $raw ) : '';
		} catch ( \DomainException ) {
			$lang = '';
		}
		return ( '' !== $lang || ! $fallback ) ? $lang : ( $this->context->current()->code ?? $this->languages->default()->code ?? '' );
	}

	private function term_language( WP_Term $term, bool $fallback = false ): string {
		$lang = $this->term_languages[ $term->term_id ] ??= $this->canonical_or_empty( $this->term_language_reader->language( $term->term_id ) );
		return ( '' !== $lang || ! $fallback ) ? $lang : ( $this->context->current()->code ?? $this->languages->default()->code ?? '' );
	}

	/** @param array<int, string>|null $strip_codes Language codes eligible to strip (null = all active). */
	private function prefix_url( string $url, string $language, ?array $strip_codes = null ): string {
		if ( '' === $url || '' === (string) get_option( 'permalink_structure', '' ) || 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			return $url;
		}
		$home_url = (string) get_option( 'home' );
		if ( $home_url !== $this->cached_home_url ) {
			$parsed                 = wp_parse_url( $home_url );
			$this->cached_home_url  = $home_url;
			$this->cached_home_host = is_array( $parsed ) ? (string) ( $parsed['host'] ?? '' ) : null;
		}
		$link = wp_parse_url( $url );
		$path = is_array( $link ) ? (string) ( $link['path'] ?? '/' ) : '';
		if ( null === $this->cached_home_host || ! is_array( $link ) || ( $link['host'] ?? '' ) !== $this->cached_home_host || $this->paths->is_excluded( $path ) ) {
			return $url;
		}
		$link['path'] = $this->paths->prefix( $path, $this->availability->canonical_code( $language ), $strip_codes ?? array_keys( $this->languages->all( true ) ) );
		return Language_Path::build_url( $link );
	}

	private function project_preview_url( string $incoming_url, string $exact_url, int $post_id ): string {
		$incoming = wp_parse_url( $incoming_url );
		$target   = wp_parse_url( $exact_url );
		if ( ! is_array( $incoming ) || ! is_array( $target ) ) {
			return $incoming_url;
		}
		parse_str( (string) ( $target['query'] ?? '' ), $tgt_q );
		parse_str( (string) ( $incoming['query'] ?? '' ), $in_q );
		$query = array_merge( $tgt_q, $in_q );
		foreach ( array( 'p', 'page_id', 'attachment_id', 'preview_id' ) as $key ) {
			if ( array_key_exists( $key, $query ) ) {
				$query[ $key ] = $post_id;
			}
		}
		$target['query'] = http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		if ( isset( $incoming['fragment'] ) ) {
			$target['fragment'] = $incoming['fragment'];
		}
		return Language_Path::build_url( $target );
	}
}
