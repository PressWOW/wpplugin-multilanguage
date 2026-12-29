<?php
/**
 * Canonical URL ownership and output.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use WP_Post;
use WP_Term;

/** Keeps singular core canonicals exact and fills unsupported archive contexts. */
final class Canonical implements Hookable {

	/** @var Closure(): bool */
	private Closure $canonical_is_owned;

	/** @param callable(): bool|null $canonical_is_owned Ownership test seam. */
	public function __construct( private Link_Resolver $links, ?callable $canonical_is_owned = null, private ?Scoped_Context $context = null ) {
		$this->canonical_is_owned = null === $canonical_is_owned ? static fn(): bool => (bool) apply_filters( 'pwmlang_canonical_is_owned', false ) : $canonical_is_owned( ... );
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
		return '' !== $exact && str_starts_with( $url, trailingslashit( $exact ) ) ? $url : $exact;
	}

	public function url(): string {
		$queried = get_queried_object();
		$url     = $queried instanceof WP_Post ? $this->links->exact_post_url( $queried ) : $this->non_singular_url( $queried );
		$code    = null !== $this->context ? ( $this->context->current()->code ?? '' ) : pwmlang_get_current_language();
		return (string) apply_filters( 'pwmlang_canonical_url', $url, $code );
	}

	public function output(): void {
		if ( is_admin() || is_404() || is_feed() || ( is_singular() && ! is_attachment() ) || ( $this->canonical_is_owned )() ) {
			return;
		}
		$url = $this->url();
		if ( '' !== $url ) {
			printf( "<link rel=\"canonical\" href=\"%s\" />\n", esc_url( $url ) );
		}
	}

	private function non_singular_url( mixed $queried ): string {
		$home = (string) get_option( 'home' ) . '/';
		$int  = static function ( string $name ): int {
			$val = get_query_var( $name );
			return is_numeric( $val ) ? (int) $val : 0;
		};
		$page = is_home() ? (int) get_option( 'page_for_posts' ) : 0;
		$type = is_post_type_archive() ? get_query_var( 'post_type' ) : '';
		$type = is_array( $type ) ? reset( $type ) : $type;
		$url  = match ( true ) {
			is_front_page()                       => $this->links->contextual_url( $home ),
			is_home()                             => 0 < $page ? $this->links->exact_post_url( $page ) : $this->links->contextual_url( $home ),
			is_search()                           => $this->links->contextual_url( add_query_arg( 's', get_search_query( false ), $home ) ),
			is_post_type_archive()                => $this->links->contextual_url( (string) get_post_type_archive_link( is_string( $type ) ? $type : '' ) ),
			is_category() || is_tag() || is_tax() => $queried instanceof WP_Term ? $this->links->exact_term_url( $queried ) : '',
			is_author()                           => $this->links->contextual_url( (string) get_author_posts_url( $int( 'author' ) ) ),
			is_day()                              => $this->links->contextual_url( (string) get_day_link( $int( 'year' ), $int( 'monthnum' ), $int( 'day' ) ) ),
			is_month()                            => $this->links->contextual_url( (string) get_month_link( $int( 'year' ), $int( 'monthnum' ) ) ),
			is_year()                             => $this->links->contextual_url( (string) get_year_link( $int( 'year' ) ) ),
			default                               => '',
		};
		return '' === $url ? '' : Language_Path::with_pagination( $url );
	}
}
