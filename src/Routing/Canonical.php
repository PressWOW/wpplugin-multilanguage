<?php
/**
 * Canonical URL ownership and output.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use WP_Post;

/**
 * Keeps singular core canonicals exact and fills unsupported archive contexts.
 */
final class Canonical implements Hookable {

	private Closure $canonical_is_owned;

	/**
	 * @param callable(): bool|null $canonical_is_owned Ownership test seam.
	 */
	public function __construct(
		private Link_Resolver $links,
		?callable $canonical_is_owned = null
	) {
		$this->canonical_is_owned = null === $canonical_is_owned
		? static function (): bool {
			/**
			 * Filters whether an integration emits the current document's canonical tag.
			 *
			 * @param bool $owned Whether another integration owns canonical output.
			 */
			return (bool) apply_filters( 'pwmlang_canonical_is_owned', false );
		}
		: Closure::fromCallable( $canonical_is_owned );
	}

	public function register_hooks(): void {
		add_filter( 'get_canonical_url', array( $this, 'filter_singular' ), 20, 2 );
		add_action( 'wp_head', array( $this, 'output' ), 9 );
	}

	public function filter_singular( mixed $url, mixed $post = null ): mixed {
		if ( ! is_string( $url ) || ! $post instanceof WP_Post ) {
			return $url;
		}
		$exact = $this->links->exact_post_url( $post );
		if ( '' !== $exact && str_starts_with( $url, trailingslashit( $exact ) ) ) {
			return $url;
		}

		return $exact;
	}

	/**
	 * Return the exact current canonical for integration consumers.
	 */
	public function url(): string {
		$object = get_queried_object();
		$url    = $object instanceof WP_Post ? $this->links->exact_post_url( $object ) : $this->non_singular_url();
		$code   = function_exists( 'pwmlang_get_current_language' ) ? pwmlang_get_current_language() : '';

		/**
		 * Filters the exact multilingual canonical URL.
		 *
		 * @param string $url  Exact canonical URL.
		 * @param string $code Current language code.
		 */
		return (string) apply_filters( 'pwmlang_canonical_url', $url, $code );
	}

	public function output(): void {
		if (
			is_admin()
			|| is_404()
			|| is_feed()
			|| ( is_singular() && ! is_attachment() )
			|| ( $this->canonical_is_owned )()
		) {
			return;
		}
		$url = $this->url();
		if ( '' === $url ) {
			return;
		}
		printf( "<link rel=\"canonical\" href=\"%s\" />\n", esc_url( $url ) );
	}

	private function non_singular_url(): string {
		if ( is_front_page() ) {
			return $this->with_pagination( $this->links->contextual_url( (string) get_option( 'home' ) . '/' ) );
		}
		if ( is_home() ) {
			$page = (int) get_option( 'page_for_posts' );

			return $this->with_pagination(
				0 < $page
				? $this->links->exact_post_url( $page )
				: $this->links->contextual_url( (string) get_option( 'home' ) . '/' )
			);
		}
		if ( is_search() ) {
			return $this->with_pagination(
				$this->links->contextual_url(
					add_query_arg( 's', get_search_query( false ), (string) get_option( 'home' ) . '/' )
				)
			);
		}
		if ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			if ( is_array( $post_type ) ) {
				$first     = reset( $post_type );
				$post_type = is_string( $first ) ? $first : '';
			} elseif ( ! is_string( $post_type ) ) {
				$post_type = '';
			}

			return $this->with_pagination(
				$this->links->contextual_url( (string) get_post_type_archive_link( $post_type ) )
			);
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();

			return $term instanceof \WP_Term ? $this->with_pagination( $this->links->exact_term_url( $term ) ) : '';
		}
		if ( is_author() ) {
			return $this->with_pagination(
				$this->links->contextual_url( (string) get_author_posts_url( $this->int_query_var( 'author' ) ) )
			);
		}
		if ( is_day() ) {
			return $this->with_pagination(
				$this->links->contextual_url(
					(string) get_day_link( $this->int_query_var( 'year' ), $this->int_query_var( 'monthnum' ), $this->int_query_var( 'day' ) )
				)
			);
		}
		if ( is_month() ) {
			return $this->with_pagination(
				$this->links->contextual_url(
					(string) get_month_link( $this->int_query_var( 'year' ), $this->int_query_var( 'monthnum' ) )
				)
			);
		}
		if ( is_year() ) {
			return $this->with_pagination(
				$this->links->contextual_url( (string) get_year_link( $this->int_query_var( 'year' ) ) )
			);
		}

		return '';
	}

	private function int_query_var( string $name ): int {
		$value = get_query_var( $name );

		return is_numeric( $value ) ? (int) $value : 0;
	}

	private function with_pagination( string $url ): string {
		$page = max( 1, $this->int_query_var( 'paged' ) );
		if ( 1 === $page || '' === $url ) {
			return $url;
		}
		global $wp_rewrite;
		$pagination_base = isset( $wp_rewrite->pagination_base ) && is_string( $wp_rewrite->pagination_base )
		? $wp_rewrite->pagination_base
		: 'page';
		if ( '' === $pagination_base ) {
			$pagination_base = 'page';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 1 === preg_match( '#/' . preg_quote( $pagination_base, '#' ) . '/' . $page . '/?$#', $path ) ) {
			return $url;
		}
		$parts = explode( '?', $url, 2 );

		return trailingslashit( $parts[0] ) . user_trailingslashit( $pagination_base . '/' . $page, 'paged' )
		. ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}
}
