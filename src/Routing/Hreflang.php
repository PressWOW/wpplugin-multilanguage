<?php
/**
 * Alternate-language discovery links.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Post;
use WP_Term;

/**
 * Projects and emits visible, published, active hreflang links.
 */
final class Hreflang implements Hookable {

	/** @var array<int, array<string, int>> */
	private array $post_maps = array();

	/** @var array<int, array<string, int>> */
	private array $term_maps = array();

	/** @var array<int, string> */
	private array $post_languages = array();

	/** @var array<int, string> */
	private array $term_languages = array();

	private int $post_cache_version = -1;

	private int $term_cache_version = -1;

	public function __construct(
		private Language_Catalog $languages,
		private Translation_Group_Read_Model $translation_groups,
		private Translation_Visibility_Policy $visibility,
		private Link_Resolver $links,
		private Scoped_Context $context,
		private Cache_Versions $cache_versions
	) {}

	public function register_hooks(): void {
		add_action( 'wp_head', array( $this, 'output' ), 2 );
	}

	/**
	 * Build BCP47-to-URL entries for the current document.
	 *
	 * @return array<string, string>
	 */
	public function entries(): array {
		if ( is_admin() || is_404() || is_search() ) {
			return array();
		}
		$object = get_queried_object();

		if ( $object instanceof WP_Post ) {
			return $this->post_entries( $object->ID );
		} elseif ( $object instanceof WP_Term ) {
			return $this->term_entries( $object );
		} elseif ( is_front_page() || is_home() || is_archive() || is_feed() ) {
			$urls = array();
			foreach ( array_keys( $this->languages->all( true ) ) as $code ) {
				$url = $this->context->with_language(
					$code,
					fn(): string => $this->links->contextual_url( $this->current_non_singular_url() )
				);
				if ( '' !== $url ) {
					$urls[ $code ] = $url;
				}
			}

			return $this->context_entries( $urls );
		}

		return array();
	}

	/** @return array<string, string> */
	public function post_entries( int $post_id, bool $strict_public = true ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}
		$active  = $this->languages->all( true );
		$entries = array();
		if ( $this->visibility->post_is_integrated( $post_id ) ) {
			if ( ! $this->post_is_public_resource( $post_id, $strict_public ) ) {
				return array();
			}
			foreach ( $active as $code => $language ) {
				$url = $this->links->exact_post_url( $post_id, $code );
				if ( '' !== $url ) {
					$entries[ $this->locale( $language->locale ) ] = $url;
				}
			}

			return $this->filter_and_sanitize( $entries, $post_id );
		}
		if ( ! $this->visibility->post_is_linked( $post_id ) ) {
			return array();
		}
		$this->refresh_post_cache();
		$map     = $this->post_maps[ $post_id ] ??= $this->translation_groups->post_translations( $post_id );
		$current = $this->post_languages[ $post_id ] ??= $this->visibility->post_language( $post_id );
		if ( ! isset( $active[ $current ] ) || ! $this->post_is_public_resource( $post_id, $strict_public ) ) {
			return array();
		}
		foreach ( $active as $code => $language ) {
			$member_id = $map[ $code ] ?? ( $code === $current ? $post_id : 0 );
			if ( 1 > $member_id || ! $this->post_is_public_resource( $member_id, $strict_public ) ) {
				continue;
			}
			$url = $this->links->exact_post_url( $member_id, $code );
			if ( '' !== $url ) {
				$entries[ $this->locale( $language->locale ) ] = $url;
			}
		}

		return $this->filter_and_sanitize( $entries, $post_id );
	}

	/**
	 * @param (callable(string): string)|null $paginate Adds the current archive page to a URL.
	 * @return array<string, string>
	 */
	public function term_entries( WP_Term $term, ?callable $paginate = null ): array {
		$paginate ??= fn( string $url ): string => $this->with_pagination( $url );
		$active     = $this->languages->all( true );
		$entries    = array();
		if ( $this->visibility->term_is_integrated( (int) $term->term_taxonomy_id ) ) {
			if ( ! $this->visibility->term_is_document_public( $term ) ) {
				return array();
			}
			foreach ( $active as $code => $language ) {
				$url = $paginate( $this->links->exact_term_url( $term, '', $code ) );
				if ( '' !== $url ) {
					$entries[ $this->locale( $language->locale ) ] = $url;
				}
			}

			return $this->filter_and_sanitize( $entries, $term->term_id );
		}
		if ( ! $this->visibility->term_is_linked( (int) $term->term_taxonomy_id ) ) {
			return array();
		}
		$this->refresh_term_cache();
		$term_taxonomy_id = (int) $term->term_taxonomy_id;
		$map              = $this->term_maps[ $term_taxonomy_id ] ??= $this->translation_groups->term_translations( $term_taxonomy_id );
		$current          = $this->term_languages[ $term->term_id ] ??= $this->visibility->term_language( $term->term_id );
		if ( ! isset( $active[ $current ] ) || ! $this->visibility->term_is_document_public( $term ) ) {
			return array();
		}
		foreach ( $active as $code => $language ) {
			$term_id     = $map[ $code ] ?? ( $code === $current ? $term->term_id : 0 );
			$translation = 0 < $term_id ? get_term( $term_id, $term->taxonomy ) : null;
			if ( ! $translation instanceof WP_Term || ! $this->visibility->term_is_document_public( $translation ) ) {
				continue;
			}
			$url = $paginate( $this->links->exact_term_url( $translation, '', $code ) );
			if ( '' !== $url ) {
				$entries[ $this->locale( $language->locale ) ] = $url;
			}
		}

		return $this->filter_and_sanitize( $entries, $term->term_id );
	}

	/**
	 * @param array<string, string> $urls Language-code-to-URL candidates.
	 * @return array<string, string>
	 */
	public function context_entries( array $urls ): array {
		$entries = array();
		foreach ( $this->languages->all( true ) as $code => $language ) {
			$url = $urls[ $code ] ?? '';
			if ( '' !== $url ) {
				$entries[ $this->locale( $language->locale ) ] = $url;
			}
		}

		return $this->filter_and_sanitize( $entries, 0 );
	}

	/**
	 * @param array<string, string> $entries Locale-to-URL candidates.
	 * @return array<string, string>
	 */
	public function filter_and_sanitize( array $entries, int $object_id ): array {
		/**
		 * Filters visibility-safe BCP 47 locale-to-URL hreflang entries.
		 *
		 * @param mixed $entries   Invalid callback values are discarded.
		 * @param int   $object_id Post/term ID, or zero for non-object views.
		 */
		$filtered = apply_filters( 'pwmlang_hreflang_entries', $entries, $object_id );
		if ( ! is_array( $filtered ) ) {
			return array();
		}
		$sanitized = array();
		foreach ( $filtered as $locale => $url ) {
			if ( ! is_string( $locale ) || ! is_string( $url ) || 'x-default' === strtolower( $locale )
				|| 1 !== preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $locale ) ) {
				continue;
			}
			$safe_url = esc_url_raw( $url );
			if ( '' !== $safe_url ) {
				$sanitized[ $locale ] = $safe_url;
			}
		}

		return $sanitized;
	}

	public function output(): void {
		foreach ( $this->entries() as $locale => $url ) {
			printf(
				"<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n",
				esc_attr( $locale ),
				esc_url( $url )
			);
		}
	}

	private function post_is_public_resource( int $post_id, bool $strict_public ): bool {
		return $strict_public
		? $this->visibility->post_is_document_public( $post_id )
		: $this->visibility->post_is_public_resource( $post_id );
	}

	private function refresh_post_cache(): void {
		$version = $this->cache_versions->get( 'posts' );
		if ( $version === $this->post_cache_version ) {
			return;
		}
		$this->post_maps          = array();
		$this->post_languages     = array();
		$this->post_cache_version = $version;
	}

	private function refresh_term_cache(): void {
		$version = $this->cache_versions->get( 'terms' );
		if ( $version === $this->term_cache_version ) {
			return;
		}
		$this->term_maps          = array();
		$this->term_languages     = array();
		$this->term_cache_version = $version;
	}

	private function locale( string $locale ): string {
		return str_replace( '_', '-', $locale );
	}

	private function current_non_singular_url(): string {
		global $wp;

		$path = isset( $wp->request ) && is_string( $wp->request ) ? '/' . ltrim( $wp->request, '/' ) : '/';
		$url  = (string) get_option( 'home' ) . user_trailingslashit( $path );
		if ( is_search() ) {
			$url = add_query_arg( 's', get_search_query( false ), (string) get_option( 'home' ) . '/' );
		}
		$raw_page = get_query_var( 'paged' );
		$page     = max( 1, is_numeric( $raw_page ) ? (int) $raw_page : 0 );
		if ( 1 < $page ) {
			$pagination_base = $this->pagination_base();
			if ( 1 !== preg_match( '#/' . preg_quote( $pagination_base, '#' ) . '/' . $page . '/?$#', $path ) ) {
				$url = trailingslashit( $url ) . user_trailingslashit( $pagination_base . '/' . $page );
			}
		}

		return $url;
	}

	private function with_pagination( string $url ): string {
		$raw_page = get_query_var( 'paged' );
		$page     = max( 1, is_numeric( $raw_page ) ? (int) $raw_page : 0 );
		if ( 1 === $page || '' === $url ) {
			return $url;
		}
		$pagination_base = $this->pagination_base();
		$path            = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 1 === preg_match( '#/' . preg_quote( $pagination_base, '#' ) . '/' . $page . '/?$#', $path ) ) {
			return $url;
		}
		$parts = explode( '?', $url, 2 );

		return trailingslashit( $parts[0] ) . user_trailingslashit( $pagination_base . '/' . $page, 'paged' )
		. ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}

	private function pagination_base(): string {
		global $wp_rewrite;

		$pagination_base = isset( $wp_rewrite->pagination_base ) && is_string( $wp_rewrite->pagination_base )
		? $wp_rewrite->pagination_base
		: 'page';

		return '' === $pagination_base ? 'page' : $pagination_base;
	}
}
