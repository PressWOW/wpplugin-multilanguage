<?php
/**
 * WordPress core XML sitemap integration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use DateTimeZone;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_Term_Query;

/** Exposes all active languages in WordPress core XML sitemaps with exact language URLs. */
final class Sitemap_Integration implements Hookable {

	private string $query_token;
	private bool $suppress_post_entry_rewrite = false;

	public function __construct( private Language_Catalog $languages, private Content_Mode_Registry $modes, private Rewrite_Manager $rewrites, private Link_Resolver $links, private Scoped_Context $context ) {
		$this->query_token = bin2hex( random_bytes( 16 ) );
	}

	public function register_hooks(): void {
		foreach ( array( array( 'wp_sitemaps_posts_query_args', 'filter_posts_query_args', 10, 2 ), array( 'wp_sitemaps_taxonomies_query_args', 'filter_taxonomies_query_args', 10, 2 ), array( 'wp_sitemaps_posts_entry', 'filter_post_entry', 5, 3 ), array( 'wp_sitemaps_taxonomies_entry', 'filter_taxonomy_entry', 5, 4 ), array( 'wp_sitemaps_posts_pre_max_num_pages', 'filter_posts_max_num_pages', 10, 2 ), array( 'wp_sitemaps_posts_pre_url_list', 'filter_posts_url_list', 10, 3 ), array( 'wp_sitemaps_taxonomies_pre_max_num_pages', 'filter_taxonomies_max_num_pages', 10, 2 ), array( 'wp_sitemaps_taxonomies_pre_url_list', 'filter_taxonomies_url_list', 10, 3 ) ) as list( $hook, $method, $prio, $args ) ) {
			add_filter( $hook, array( $this, $method ), $prio, $args );
		}
	}

	public function authorizes_active_languages( mixed $token ): bool {
		return is_string( $token ) && '' !== $token && hash_equals( $this->query_token, $token );
	}

	public function filter_posts_query_args( mixed $args, mixed $post_type = '' ): mixed {
		if ( is_array( $args ) && is_string( $post_type ) && $this->rewrites->routing_enabled() && $this->modes->is_linked_post_type( $post_type ) ) {
			$args['_pwmlang_sitemap_active_languages'] = $this->query_token;
		}
		return $args;
	}

	public function filter_taxonomies_query_args( mixed $args, mixed $taxonomy = '' ): mixed {
		if ( is_array( $args ) && is_string( $taxonomy ) && $this->rewrites->routing_enabled() && $this->modes->is_linked_taxonomy( $taxonomy ) ) {
			$args['_pwmlang_sitemap_active_languages'] = $this->query_token;
		}
		return $args;
	}

	public function filter_post_entry( mixed $entry, mixed $post = null, mixed $post_type = '' ): mixed {
		$exact = ( ! $this->suppress_post_entry_rewrite && is_array( $entry ) && $post instanceof WP_Post && $this->rewrites->routing_enabled() && $this->modes->is_linked_post_type( is_string( $post_type ) && '' !== $post_type ? $post_type : $post->post_type ) ) ? $this->links->exact_post_url( $post ) : '';
		if ( '' !== $exact ) {
			$entry['loc'] = $exact;
		}
		return $entry;
	}

	public function filter_taxonomy_entry( mixed $entry, mixed $term_id = 0, mixed $taxonomy = '', mixed $term = null ): mixed {
		$target = ( is_array( $entry ) && is_string( $taxonomy ) && $this->rewrites->routing_enabled() && $this->modes->is_linked_taxonomy( $taxonomy ) ) ? ( $term instanceof WP_Term ? $term : ( $term_id instanceof WP_Term ? $term_id : ( is_numeric( $term_id ) ? (int) $term_id : null ) ) ) : null;
		$exact  = null !== $target ? $this->links->exact_term_url( $target, $taxonomy ) : '';
		if ( '' !== $exact ) {
			$entry['loc'] = $exact;
		}
		return $entry;
	}

	public function filter_posts_max_num_pages( mixed $max_num_pages, mixed $post_type = '' ): mixed {
		$active = ( null === $max_num_pages && is_string( $post_type ) && $this->modes->is_integrated_post_type( $post_type ) ) ? $this->active_codes_if_enabled() : null;
		if ( null === $active ) {
			return $max_num_pages;
		}
		$args                  = $this->query_args( 'post', $post_type, count( $active ) );
		$args['fields']        = 'ids';
		$args['no_found_rows'] = false;
		return max( ( 'page' === $post_type && 'posts' === get_option( 'show_on_front' ) ) ? 1 : 0, (int) ( new WP_Query( $args ) )->max_num_pages );
	}

	public function filter_posts_url_list( mixed $url_list, mixed $post_type = '', mixed $page_num = 1 ): mixed {
		$active = ( null === $url_list && is_string( $post_type ) && is_numeric( $page_num ) ) ? $this->active_codes_if_enabled() : null;
		if ( null === $active ) {
			return $url_list;
		}
		$page_num      = max( 1, (int) $page_num );
		$is_integrated = $this->modes->is_integrated_post_type( $post_type );
		$emit_home     = 'page' === $post_type && 1 === $page_num && 'posts' === get_option( 'show_on_front' );
		if ( ! $is_integrated && ! $emit_home ) {
			return null;
		}
		$entries = array();
		if ( $emit_home ) {
			$posts_linked   = $this->modes->is_linked_post_type( 'post' );
			$shared_lastmod = $posts_linked ? null : $this->latest_post_lastmod();
			foreach ( $active as $code ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
				$entries[] = $this->context->with_language( $code, fn(): array => (array) apply_filters( 'wp_sitemaps_posts_show_on_front_entry', $this->entry( $this->links->contextual_url( home_url( '/' ) ), $posts_linked ? $this->latest_post_lastmod() : $shared_lastmod ) ) );
			}
		}
		$is_linked     = ! $is_integrated && $this->modes->is_linked_post_type( $post_type );
		$args          = $this->query_args( 'post', $post_type, $is_integrated ? count( $active ) : 1 );
		$args['paged'] = $page_num;
		foreach ( ( new WP_Query( $args ) )->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$lastmod = self::format_gmt_lastmod( (string) $post->post_modified_gmt );
			if ( $is_integrated ) {
				$base = $this->links->with_exact_objects( fn(): string => $this->context->with_all_languages( static fn(): string => (string) get_permalink( $post ) ) );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
				array_push( $entries, ...$this->expand_integrated( $base, $active, $lastmod, static fn( array $entry ): array => (array) apply_filters( 'wp_sitemaps_posts_entry', $entry, $post, $post_type ) ) );
			} else {
				$this->suppress_post_entry_rewrite = $is_linked;
				try {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
					$entries[] = (array) apply_filters( 'wp_sitemaps_posts_entry', $this->entry( $is_linked ? $this->links->exact_post_url( $post ) : (string) get_permalink( $post ), $lastmod ), $post, $post_type );
				} finally {
					$this->suppress_post_entry_rewrite = false;
				}
			}
		}
		return $entries;
	}

	public function filter_taxonomies_max_num_pages( mixed $max_num_pages, mixed $taxonomy = '' ): mixed {
		$active = ( null === $max_num_pages && is_string( $taxonomy ) && $this->modes->is_integrated_taxonomy( $taxonomy ) ) ? $this->active_codes_if_enabled() : null;
		if ( null === $active ) {
			return $max_num_pages;
		}
		$args       = $this->query_args( 'term', $taxonomy, count( $active ) );
		$term_count = wp_count_terms( $args );
		return is_wp_error( $term_count ) ? 0 : (int) ceil( (int) $term_count / max( 1, (int) ( $args['number'] ?? 1 ) ) );
	}

	public function filter_taxonomies_url_list( mixed $url_list, mixed $taxonomy = '', mixed $page_num = 1 ): mixed {
		$active = ( null === $url_list && is_string( $taxonomy ) && is_numeric( $page_num ) && $this->modes->is_integrated_taxonomy( $taxonomy ) ) ? $this->active_codes_if_enabled() : null;
		if ( null === $active ) {
			return $url_list;
		}
		$args           = $this->query_args( 'term', $taxonomy, count( $active ) );
		$args['fields'] = 'all';
		$args['offset'] = ( max( 1, (int) $page_num ) - 1 ) * max( 1, (int) ( $args['number'] ?? 1 ) );
		$entries        = array();
		foreach ( (array) ( new WP_Term_Query( $args ) )->terms as $term ) {
			if ( $term instanceof WP_Term ) {
				$link = $this->links->with_exact_objects( fn(): mixed => $this->context->with_all_languages( static fn(): mixed => get_term_link( $term ) ) );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
				array_push( $entries, ...$this->expand_integrated( is_string( $link ) ? $link : '', $active, null, static fn( array $entry ): array => (array) apply_filters( 'wp_sitemaps_taxonomies_entry', $entry, $term->term_id, $taxonomy, $term ) ) );
			}
		}
		return $entries;
	}

	public static function format_gmt_lastmod( string $mysql_gmt ): ?string {
		$date = ( '' !== $mysql_gmt && ! str_starts_with( $mysql_gmt, '0000-00-00' ) ) ? date_create_immutable( $mysql_gmt, new DateTimeZone( 'UTC' ) ) : false;
		return false === $date ? null : (string) wp_date( DATE_W3C, $date->getTimestamp() );
	}

	/** @return array<int, string>|null */
	private function active_codes_if_enabled(): ?array {
		$active = $this->rewrites->routing_enabled() ? array_keys( $this->languages->all( true ) ) : array();
		return array() === $active ? null : $active;
	}

	/** @return array<string, string> */
	private function entry( string $loc, ?string $lastmod = null ): array {
		$entry = array( 'loc' => $loc );
		if ( null !== $lastmod ) {
			$entry['lastmod'] = $lastmod;
		}
		return $entry;
	}

	/**
	 * @param array<int, string>                                  $active Active codes.
	 * @param Closure(array<string, mixed>): array<string, mixed> $filter Core sitemap entry filter.
	 * @return array<int, array<string, mixed>>
	 */
	private function expand_integrated( string $base_url, array $active, ?string $lastmod, Closure $filter ): array {
		$entries = array();
		foreach ( $active as $code ) {
			$url = $this->links->project_integrated_url( $base_url, $code );
			if ( '' !== $url ) {
				$entry     = $this->entry( $url, $lastmod );
				$entries[] = $this->context->with_language( $code, static fn(): array => $filter( $entry ) );
			}
		}
		return $entries;
	}

	private function latest_post_lastmod(): ?string {
		$posts  = ( new WP_Query(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		) )->posts;
		$newest = array() === $posts ? null : ( wp_list_sort( $posts, 'post_modified_gmt', 'DESC' )[0] ?? null );
		return $newest instanceof WP_Post ? self::format_gmt_lastmod( (string) $newest->post_modified_gmt ) : null;
	}

	/** @return array<string, mixed> */
	private function query_args( string $kind, string $object_type, int $multiplier ): array {
		$is_post   = 'post' === $kind;
		$limit_key = $is_post ? 'posts_per_page' : 'number';
		$max_urls  = wp_sitemaps_get_max_urls( $kind );
		$defaults  = $is_post
		? array(
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'posts_per_page'         => $max_urls,
			'post_type'              => $object_type,
			'post_status'            => array( 'publish' ),
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			'ignore_sticky_posts'    => true,
		)
		: array(
			'taxonomy'               => $object_type,
			'orderby'                => 'term_order',
			'number'                 => $max_urls,
			'hide_empty'             => true,
			'hierarchical'           => false,
			'update_term_meta_cache' => false,
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core WordPress sitemap filter.
		$args = (array) apply_filters( $is_post ? 'wp_sitemaps_posts_query_args' : 'wp_sitemaps_taxonomies_query_args', $defaults, $object_type );
		if ( 1 < $multiplier ) {
			$args[ $limit_key ] = max( 1, intdiv( max( 1, (int) ( $args[ $limit_key ] ?? $max_urls ) ), $multiplier ) );
		}
		return $args;
	}
}
