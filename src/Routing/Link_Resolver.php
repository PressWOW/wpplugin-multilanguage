<?php
/**
 * WordPress link resolution and URL projection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use WP_Post;
use WP_Term;

/**
 * Generates contextual and exact multilingual object and archive URLs.
 */
final class Link_Resolver implements Hookable {

	private static int $exact_depth = 0;

	/** @var array<int, string> */
	private array $term_languages = array();

	public function __construct(
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Content_Mode_Registry $types,
		private Post_Translations $post_translations,
		private Term_Translations $term_translations,
		private Scoped_Context $context,
		private Language_Path $paths,
		private Canonical_Redirect_Policy $public_origin,
		private Integrated_Link_Projector $integrated_links,
		private Term_Language_Reader $term_language_reader,
		private Term_Identity_Reader $term_identities
	) {}

	public function register_hooks(): void {
		add_filter( 'post_link', array( $this, 'filter_post_link' ), 20, 2 );
		add_filter( 'post_type_link', array( $this, 'filter_post_link' ), 20, 2 );
		add_filter( 'page_link', array( $this, 'filter_page_link' ), 20, 2 );
		add_filter( 'attachment_link', array( $this, 'filter_page_link' ), 20, 2 );
		add_filter( 'preview_post_link', array( $this, 'filter_preview_link' ), 20, 2 );
		add_filter( 'term_link', array( $this, 'filter_term_link' ), 20, 2 );
		add_filter( 'media_row_actions', array( $this, 'filter_media_row_actions' ), 9, 2 );
		add_filter( 'home_url', array( $this, 'filter_generic_link' ), 20 );
		add_action( 'pwmlang_language_changed', array( $this, 'clear_term_language_cache' ), 10, 2 );
		foreach (
			array(
				'post_type_archive_link',
				'post_type_archive_feed_link',
				'author_link',
				'author_feed_link',
				'year_link',
				'month_link',
				'day_link',
				'search_link',
				'search_feed_link',
				'feed_link',
				'taxonomy_feed_link',
				'category_feed_link',
				'tag_feed_link',
				'post_comments_feed_link',
				'get_pagenum_link',
				'get_comments_pagenum_link',
			) as $hook
		) {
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
		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		return $this->exact_post_url( 0 < self::$exact_depth ? $post : $this->select_contextual_post( $post ) );
	}

	public function exact_post_url( int|WP_Post $post, ?string $language = null ): string {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$integrated = $this->types->is_integrated_post_type( $post->post_type );
		$linked     = ! $integrated && $this->types->is_linked_post_type( $post->post_type );
		$url        = $this->with_exact_objects(
			fn(): string => $this->context->with_all_languages(
				$linked && $this->is_front_page_translation( $post )
					? static fn(): string => home_url( '/' )
					: static fn(): string => (string) get_permalink( $post )
			)
		);
		if ( $integrated ) {
			return $this->integrated_url( $url, $language );
		}
		if ( ! $linked ) {
			return $url;
		}

		return $this->prefix_url( $url, $language ?? $this->post_language( $post ), false );
	}

	public function term_url( int|WP_Term $term, string $taxonomy = '' ): string {
		$term = get_term( $term, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}

		return $this->exact_term_url( 0 < self::$exact_depth ? $term : $this->select_contextual_term( $term ) );
	}

	public function exact_term_url( int|WP_Term $term, string $taxonomy = '', ?string $language = null ): string {
		$term = get_term( $term, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$url = $this->with_exact_objects(
			fn(): string => $this->context->with_all_languages(
				static function () use ( $term ): string {
					$link = get_term_link( $term );

					return is_wp_error( $link ) ? '' : $link;
				}
			)
		);
		if ( $this->types->is_integrated_taxonomy( $term->taxonomy ) ) {
			return $this->integrated_url( $url, $language );
		}
		if ( ! $this->types->is_linked_taxonomy( $term->taxonomy ) ) {
			return $url;
		}

		return $this->prefix_url( $url, $language ?? $this->term_language( $term ), false );
	}

	public function contextual_url( string $url ): string {
		if ( 0 < self::$exact_depth || '' === $url || $this->context->current()->all_languages ) {
			return $url;
		}
		$code = $this->context->current()->code;
		if ( null === $code || null === $this->languages->get( $code ) ) {
			return $url;
		}

		return $this->prefix_url( $url, $code );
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
		if ( ! is_string( $url ) || ! $post instanceof WP_Post ) {
			return $url;
		}
		if ( 0 < self::$exact_depth ) {
			return $url;
		}
		if ( $this->types->is_integrated_post_type( $post->post_type ) ) {
			return $this->integrated_url( $url );
		}
		if ( ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return $url;
		}

		$target               = $this->select_contextual_post( $post );
		$post_language        = $this->post_language( $post );
		$contextual           = $this->has_contextual_scope() && ! $this->context->current()->all_languages
		? $this->context->current()->code
		: null;
		$contextual_canonical = null !== $contextual && null !== $this->languages->get( $contextual )
		? $this->availability->canonical_code( $contextual )
		: null;
		if (
			$target->ID !== $post->ID
			|| '' === $url
			|| ( 'attachment' === $post->post_type && 0 < $post->post_parent )
			|| $this->is_front_page_translation( $post )
			|| ( null !== $contextual_canonical && $post_language !== $contextual_canonical )
		) {
			return $this->exact_post_url( $target );
		}

		$strip_codes = null !== $contextual_canonical ? array( $contextual_canonical ) : array();

		return $this->prefix_url_replacing( $url, $post_language, $strip_codes );
	}

	public function filter_page_link( mixed $url, mixed $post_id = 0 ): mixed {
		if ( ! is_string( $url ) || 0 < self::$exact_depth ) {
			return $url;
		}
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return $url;
		}

		return $this->filter_post_link( $url, $post );
	}

	public function filter_term_link( mixed $url, mixed $term = null ): mixed {
		if ( ! is_string( $url ) || ! $term instanceof WP_Term ) {
			return $url;
		}
		if ( 0 < self::$exact_depth ) {
			return $url;
		}
		if ( $this->types->is_integrated_taxonomy( $term->taxonomy ) ) {
			return $this->integrated_url( $url );
		}

		return $this->types->is_linked_taxonomy( $term->taxonomy ) ? $this->term_url( $term ) : $url;
	}

	public function filter_preview_link( mixed $url, mixed $post = null ): mixed {
		if ( ! is_string( $url ) || ! $post instanceof WP_Post ) {
			return $url;
		}
		$exact = $this->exact_post_url( $post );

		return '' === $exact ? $url : $this->project_preview_url( $url, $exact, $post->ID );
	}

	public function filter_media_row_actions( mixed $actions, mixed $post = null ): mixed {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post ) {
			return $actions;
		}
		if ( 'attachment' !== $post->post_type || ! $this->types->is_linked_post_type( 'attachment' ) || ! isset( $actions['view'] ) || ! is_string( $actions['view'] ) ) {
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
		if ( ! is_string( $url ) ) {
			return $url;
		}

		return $this->has_contextual_scope() ? $this->contextual_url( $url ) : $url;
	}

	private function select_contextual_post( WP_Post $post ): WP_Post {
		if ( ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return $post;
		}
		$preferred = $this->preferred_languages();
		if ( isset( $preferred[0] ) && $this->is_linkable_post( $post ) && $preferred[0] === $this->raw_post_language( $post ) ) {
			return $post;
		}
		$map = $this->post_translations->get_map( $post->ID );
		foreach ( $preferred as $language ) {
			$target_id = $map->get( $language );
			$target    = null === $target_id ? null : get_post( $target_id );
			if ( $target instanceof WP_Post && $this->is_linkable_post( $target ) ) {
				return $target;
			}
		}

		return $post;
	}

	private function select_contextual_term( WP_Term $term ): WP_Term {
		if ( ! $this->types->is_linked_taxonomy( $term->taxonomy ) ) {
			return $term;
		}
		$map = $this->term_translations->get_map( (int) $term->term_taxonomy_id );
		foreach ( $this->preferred_languages() as $language ) {
			$target_tt = $map->get( $language );
			$target_id = null === $target_tt ? 0 : $this->term_identities->term_id( $target_tt );
			$target    = 0 === $target_id ? null : get_term( $target_id, $term->taxonomy );
			if ( $target instanceof WP_Term ) {
				return $target;
			}
		}

		return $term;
	}

	private function is_front_page_translation( WP_Post $post ): bool {
		if ( 'page' !== $post->post_type || 'page' !== get_option( 'show_on_front' ) ) {
			return false;
		}
		$front_page_id = absint( get_option( 'page_on_front' ) );
		if ( 0 === $front_page_id || $post->ID === $front_page_id ) {
			return $post->ID === $front_page_id;
		}

		return in_array( $post->ID, $this->post_translations->get_map( $front_page_id )->translations(), true );
	}

	/** @return array<int, string> */
	private function preferred_languages(): array {
		$current = $this->context->current()->code;
		$default = $this->languages->default()?->code;

		return array_values(
			array_filter(
				array_unique( array_filter( array( $current, $default ) ) ),
				fn( string $code ): bool => true === $this->languages->get( $code )?->active
			)
		);
	}

	private function is_linkable_post( WP_Post $post ): bool {
		if ( 'trash' === $post->post_status ) {
			return false;
		}

		return is_post_publicly_viewable( $post )
		|| ( is_user_logged_in() && current_user_can( 'read_post', $post->ID ) );
	}

	private function raw_post_language( WP_Post $post ): string {
		$fields   = get_object_vars( $post );
		$language = is_string( $fields['language'] ?? null ) ? $fields['language'] : '';
		if ( '' === $language ) {
			return '';
		}

		try {
			return $this->availability->canonical_code( $language );
		} catch ( \DomainException ) {
			return '';
		}
	}

	private function post_language( WP_Post $post ): string {
		$language = $this->raw_post_language( $post );

		return '' !== $language ? $language : $this->fallback_language();
	}

	private function term_language( WP_Term $term ): string {
		if ( ! isset( $this->term_languages[ $term->term_id ] ) ) {
			$language                               = $this->term_language_reader->language( $term->term_id );
			$this->term_languages[ $term->term_id ] = '' !== $language
			? $this->availability->canonical_code( $language )
			: $this->fallback_language();
		}

		return $this->term_languages[ $term->term_id ];
	}

	private function fallback_language(): string {
		$current = $this->context->current()->code;
		if ( null !== $current ) {
			return $current;
		}
		$default = $this->languages->default();

		return null === $default ? '' : $default->code;
	}

	private function has_contextual_scope(): bool {
		return in_array( $this->context->current()->source, array( 'folder', 'scoped', 'admin', 'explicit', 'object' ), true );
	}

	private function prefix_url( string $url, string $language, bool $replace_existing = true ): string {
		$codes = $replace_existing ? array_keys( $this->languages->all( true ) ) : array();

		return $this->prefix_url_replacing( $url, $language, $codes );
	}

	/** @param array<int, string> $strip_codes Language codes eligible to strip before prefixing. */
	private function prefix_url_replacing( string $url, string $language, array $strip_codes ): string {
		if ( '' === $url || '' === (string) get_option( 'permalink_structure', '' ) || 1 !== preg_match( '/^[a-z]{2}$/D', $language ) ) {
			return $url;
		}
		$language = $this->availability->canonical_code( $language );
		$home     = wp_parse_url( (string) get_option( 'home' ) );
		$link     = wp_parse_url( $url );
		if ( ! is_array( $link ) || ! is_array( $home ) || ( $link['host'] ?? '' ) !== ( $home['host'] ?? '' ) ) {
			return $url;
		}
		$path = (string) ( $link['path'] ?? '/' );
		if ( $this->paths->is_excluded( $path ) ) {
			return $url;
		}
		$link['path'] = $this->paths->prefix( $path, $language, $strip_codes );

		return $this->build_url( $link );
	}

	private function integrated_url( string $url, ?string $language = null ): string {
		if ( '' === $url ) {
			return $url;
		}
		if ( ! $this->public_origin->is_public_origin( $url, (string) get_option( 'home' ) ) ) {
			return '';
		}
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return $url;
		}
		$link = wp_parse_url( $url );
		if ( ! is_array( $link ) ) {
			return '';
		}
		if ( $this->paths->is_excluded( (string) ( $link['path'] ?? '/' ) ) ) {
			return $url;
		}

		return $this->integrated_links->url( $url, $language );
	}

	private function project_preview_url( string $incoming_url, string $exact_url, int $post_id ): string {
		$incoming = wp_parse_url( $incoming_url );
		$target   = wp_parse_url( $exact_url );
		if ( ! is_array( $incoming ) || ! is_array( $target ) ) {
			return $incoming_url;
		}
		$incoming_query = array();
		$target_query   = array();
		parse_str( (string) ( $incoming['query'] ?? '' ), $incoming_query );
		parse_str( (string) ( $target['query'] ?? '' ), $target_query );
		$query = array_merge( $target_query, $incoming_query );
		foreach ( array( 'p', 'page_id', 'attachment_id', 'preview_id' ) as $identifier ) {
			if ( array_key_exists( $identifier, $target_query ) || array_key_exists( $identifier, $incoming_query ) ) {
				$query[ $identifier ] = $post_id;
			}
		}
		$target['query'] = http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		if ( isset( $incoming['fragment'] ) ) {
			$target['fragment'] = $incoming['fragment'];
		}

		return $this->build_url( $target );
	}

	/** @param array<string, mixed> $parts Parsed URL. */
	private function build_url( array $parts ): string {
		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$user     = $parts['user'] ?? '';
		$pass     = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
		$auth     = '' === $user ? '' : $user . $pass . '@';
		$host     = (string) ( $parts['host'] ?? '' );
		$port     = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path     = (string) ( $parts['path'] ?? '/' );
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $scheme . $auth . $host . $port . $path . $query . $fragment;
	}
}
