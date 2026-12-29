<?php
/**
 * Alternate-language discovery links.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Post;
use WP_Term;

/** Projects and emits visible, published, active hreflang links. */
final class Hreflang implements Hookable {

	/** @var array<string, array<int, array<string, int>>> */
	private array $maps = array();

	/** @var array<string, array<int, string>> */
	private array $object_languages = array();

	/** @var array<string, int> */
	private array $domain_versions = array();

	public function __construct( private Language_Catalog $languages, private Translation_Group_Read_Model $translation_groups, private Translation_Visibility_Policy $visibility, private Link_Resolver $links, private Scoped_Context $context, private Cache_Versions $cache_versions ) {}

	public function register_hooks(): void {
		add_action( 'wp_head', array( $this, 'output' ), 2 );
	}

	/** @return array<string, string> */
	public function entries(): array {
		if ( is_admin() || is_404() || is_search() ) {
			return array();
		}
		$object = get_queried_object();
		if ( $object instanceof WP_Post || $object instanceof WP_Term ) {
			return $object instanceof WP_Post ? $this->post_entries( $object->ID ) : $this->term_entries( $object );
		}
		if ( ! ( is_front_page() || is_home() || is_archive() || is_feed() ) ) {
			return array();
		}
		global $wp;
		$path = isset( $wp->request ) && is_string( $wp->request ) ? '/' . ltrim( $wp->request, '/' ) : '/';
		$base = Language_Path::with_pagination( (string) get_option( 'home' ) . user_trailingslashit( $path ) );
		return $this->build_entries( 0, fn( string $code ): string => $this->context->with_language( $code, fn(): string => $this->links->contextual_url( $base ) ) );
	}

	/** @return array<string, string> */
	public function post_entries( int $post_id, bool $strict_public = true ): array {
		if ( ! get_post( $post_id ) instanceof WP_Post ) {
			return array();
		}
		$is_public = fn( int $id ): bool => $strict_public ? $this->visibility->post_is_document_public( $id ) : $this->visibility->post_is_public_resource( $id );
		return $this->object_entries( 'posts', $post_id, $post_id, $post_id, $this->visibility->post_is_integrated( $post_id ), $this->visibility->post_is_linked( $post_id ), $is_public( $post_id ), fn( string $code ): string => $this->links->exact_post_url( $post_id, $code ), fn(): array => $this->translation_groups->post_translations( $post_id ), fn(): string => $this->visibility->post_language( $post_id ), fn( int $member_id, string $code ): string => 0 < $member_id && $is_public( $member_id ) ? $this->links->exact_post_url( $member_id, $code ) : '' );
	}

	/**
	 * @param (callable(string): string)|null $paginate Adds the current archive page to a URL.
	 * @return array<string, string>
	 */
	public function term_entries( WP_Term $term, ?callable $paginate = null ): array {
		$paginate ??= static fn( string $url ): string => Language_Path::with_pagination( $url );
		$tt_id      = (int) $term->term_taxonomy_id;
		$member_url = function ( int $member_id, string $code ) use ( $term, $paginate ): string {
			$translation = 0 < $member_id ? get_term( $member_id, $term->taxonomy ) : null;
			return $translation instanceof WP_Term && $this->visibility->term_is_document_public( $translation ) ? $paginate( $this->links->exact_term_url( $translation, '', $code ) ) : '';
		};
		return $this->object_entries( 'terms', $tt_id, $term->term_id, $term->term_id, $this->visibility->term_is_integrated( $tt_id ), $this->visibility->term_is_linked( $tt_id ), $this->visibility->term_is_document_public( $term ), fn( string $code ): string => $paginate( $this->links->exact_term_url( $term, '', $code ) ), fn(): array => $this->translation_groups->term_translations( $tt_id ), fn(): string => $this->visibility->term_language( $term->term_id ), $member_url );
	}

	/**
	 * @param array<string, string> $urls Language-code-to-URL candidates.
	 * @return array<string, string>
	 */
	public function context_entries( array $urls ): array {
		return $this->build_entries( 0, static fn( string $code ): string => $urls[ $code ] ?? '' );
	}

	/**
	 * @param array<string, string> $entries Locale-to-URL candidates.
	 * @return array<string, string>
	 */
	public function filter_and_sanitize( array $entries, int $object_id ): array {
		$filtered  = apply_filters( 'pwmlang_hreflang_entries', $entries, $object_id );
		$sanitized = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $locale => $url ) {
			$safe = ( is_string( $locale ) && is_string( $url ) && 'x-default' !== strtolower( $locale ) && 1 === preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $locale ) ) ? esc_url_raw( $url ) : '';
			if ( '' !== $safe ) {
				$sanitized[ $locale ] = $safe;
			}
		}
		return $sanitized;
	}

	public function output(): void {
		foreach ( $this->entries() as $locale => $url ) {
			printf( "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n", esc_attr( $locale ), esc_url( $url ) );
		}
	}

	/**
	 * @param Closure(string): string       $integrated_url Integrated URL resolver.
	 * @param Closure(): array<string, int> $load_map       Translation group loader.
	 * @param Closure(): string             $load_lang      Object language loader.
	 * @param Closure(int, string): string  $member_url     Linked member URL resolver.
	 * @return array<string, string>
	 */
	private function object_entries( string $domain, int $map_id, int $lang_id, int $object_id, bool $integrated, bool $linked, bool $is_public, Closure $integrated_url, Closure $load_map, Closure $load_lang, Closure $member_url ): array {
		if ( ! $is_public || ( ! $integrated && ! $linked ) ) {
			return array();
		}
		if ( $integrated ) {
			return $this->build_entries( $object_id, $integrated_url );
		}
		$version = $this->cache_versions->get( $domain );
		$cached  = $this->domain_versions[ $domain ] ?? -1;
		if ( $cached !== $version ) {
			$this->maps[ $domain ]             = array();
			$this->object_languages[ $domain ] = array();
			$this->domain_versions[ $domain ]  = $version;
		}
		$map     = $this->maps[ $domain ][ $map_id ] ??= $load_map();
		$current = $this->object_languages[ $domain ][ $lang_id ] ??= $load_lang();
		return isset( $this->languages->all( true )[ $current ] ) ? $this->build_entries( $object_id, static fn( string $code ): string => $member_url( $map[ $code ] ?? ( $code === $current ? $object_id : 0 ), $code ) ) : array();
	}

	/**
	 * @param callable(string, Language): string $url_for_code Resolver returning URL or empty string.
	 * @return array<string, string>
	 */
	private function build_entries( int $object_id, callable $url_for_code ): array {
		$entries = array();
		foreach ( $this->languages->all( true ) as $code => $language ) {
			$url = $url_for_code( $code, $language );
			if ( '' !== $url ) {
				$entries[ str_replace( '_', '-', $language->locale ) ] = $url;
			}
		}
		return $this->filter_and_sanitize( $entries, $object_id );
	}
}
