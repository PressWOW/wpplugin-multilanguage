<?php
/**
 * WordPress core XML sitemap integration.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use DateTimeZone;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_Term_Query;

/**
 * Exposes all active languages in WordPress core XML sitemaps with exact language URLs.
 */
final class Sitemap_Integration implements Hookable {

	private string $query_token;

	public function __construct(
		private Language_Catalog $languages,
		private Content_Mode_Registry $modes,
		private Rewrite_Manager $rewrites,
		private Link_Resolver $links,
		private Scoped_Context $context
	) {
		$this->query_token = bin2hex( random_bytes( 16 ) );
	}

	public function register_hooks(): void {
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_posts_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_taxonomies_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'filter_post_entry' ), 5, 3 );
		add_filter( 'wp_sitemaps_taxonomies_entry', array( $this, 'filter_taxonomy_entry' ), 5, 4 );
		add_filter( 'wp_sitemaps_posts_pre_max_num_pages', array( $this, 'filter_posts_max_num_pages' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_pre_url_list', array( $this, 'filter_posts_url_list' ), 10, 3 );
		add_filter( 'wp_sitemaps_taxonomies_pre_max_num_pages', array( $this, 'filter_taxonomies_max_num_pages' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_pre_url_list', array( $this, 'filter_taxonomies_url_list' ), 10, 3 );
	}

	/**
	 * Verify an internal query marker issued for core sitemap generation.
	 */
	public function authorizes_active_languages( mixed $token ): bool {
		return is_string( $token ) && '' !== $token && hash_equals( $this->query_token, $token );
	}

	/**
	 * Allow core post sitemaps to query every active language for linked post types.
	 */
	public function filter_posts_query_args( mixed $args, mixed $post_type = '' ): mixed {
		if ( ! is_array( $args ) || ! is_string( $post_type ) ) {
			return $args;
		}
		if ( $this->rewrites->routing_enabled() && $this->modes->is_linked_post_type( $post_type ) ) {
			$args['_pwmlang_sitemap_active_languages'] = $this->query_token;
		}

		return $args;
	}

	/**
	 * Allow core taxonomy sitemaps to query every active language for linked taxonomies.
	 */
	public function filter_taxonomies_query_args( mixed $args, mixed $taxonomy = '' ): mixed {
		if ( ! is_array( $args ) || ! is_string( $taxonomy ) ) {
			return $args;
		}
		if ( $this->rewrites->routing_enabled() && $this->modes->is_linked_taxonomy( $taxonomy ) ) {
			$args['_pwmlang_sitemap_active_languages'] = $this->query_token;
		}

		return $args;
	}

	/**
	 * Use each linked post's exact language-prefixed URL in sitemap entries.
	 */
	public function filter_post_entry( mixed $entry, mixed $post = null, mixed $post_type = '' ): mixed {
		if ( ! is_array( $entry ) || ! $post instanceof WP_Post ) {
			return $entry;
		}
		$resolved_type = is_string( $post_type ) && '' !== $post_type ? $post_type : $post->post_type;
		if ( ! $this->rewrites->routing_enabled() || ! $this->modes->is_linked_post_type( $resolved_type ) ) {
			return $entry;
		}
		$exact = $this->links->exact_post_url( $post );
		if ( '' !== $exact ) {
			$entry['loc'] = $exact;
		}

		return $entry;
	}

	/**
	 * Use each linked term's exact language-prefixed URL in sitemap entries.
	 */
	public function filter_taxonomy_entry( mixed $entry, mixed $term_id = 0, mixed $taxonomy = '', mixed $term = null ): mixed {
		if ( ! is_array( $entry ) || ! is_string( $taxonomy ) ) {
			return $entry;
		}
		if ( ! $this->rewrites->routing_enabled() || ! $this->modes->is_linked_taxonomy( $taxonomy ) ) {
			return $entry;
		}
		$target = null;
		if ( $term instanceof WP_Term ) {
			$target = $term;
		} elseif ( $term_id instanceof WP_Term ) {
			$target = $term_id;
		} elseif ( is_numeric( $term_id ) ) {
			$target = (int) $term_id;
		}
		if ( null === $target ) {
			return $entry;
		}
		$exact = $this->links->exact_term_url( $target, $taxonomy );
		if ( '' !== $exact ) {
			$entry['loc'] = $exact;
		}

		return $entry;
	}

	/**
	 * Account for per-language expansion when paginating integrated post types.
	 */
	public function filter_posts_max_num_pages( mixed $max_num_pages, mixed $post_type = '' ): mixed {
		if ( null !== $max_num_pages || ! is_string( $post_type ) || ! $this->rewrites->routing_enabled() || ! $this->modes->is_integrated_post_type( $post_type ) ) {
			return $max_num_pages;
		}
		$active_codes = array_keys( $this->languages->all( true ) );
		if ( array() === $active_codes ) {
			return $max_num_pages;
		}

		$args                  = $this->posts_query_args( $post_type, count( $active_codes ) );
		$args['fields']        = 'ids';
		$args['no_found_rows'] = false;
		$query                 = new WP_Query( $args );
		$min_num_pages         = ( 'page' === $post_type && 'posts' === get_option( 'show_on_front' ) ) ? 1 : 0;

		return max( $min_num_pages, (int) $query->max_num_pages );
	}

	/**
	 * Expand integrated post types and posts-mode homepages across all active languages.
	 */
	public function filter_posts_url_list( mixed $url_list, mixed $post_type = '', mixed $page_num = 1 ): mixed {
		if ( null !== $url_list || ! is_string( $post_type ) || ! is_numeric( $page_num ) || ! $this->rewrites->routing_enabled() ) {
			return $url_list;
		}
		$page_num     = max( 1, (int) $page_num );
		$active_codes = array_keys( $this->languages->all( true ) );
		if ( array() === $active_codes ) {
			return $url_list;
		}
		$is_integrated = $this->modes->is_integrated_post_type( $post_type );
		$emit_home     = 'page' === $post_type && 1 === $page_num && 'posts' === get_option( 'show_on_front' );
		if ( ! $is_integrated && ! $emit_home ) {
			return null;
		}

		$entries = array();
		if ( $emit_home ) {
			foreach ( $active_codes as $code ) {
				$entries[] = $this->home_entry( $code );
			}
		}

		$args          = $this->posts_query_args( $post_type, $is_integrated ? count( $active_codes ) : 1 );
		$args['paged'] = $page_num;
		$query         = new WP_Query( $args );
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( $is_integrated ) {
				foreach ( $active_codes as $code ) {
					$entry = $this->integrated_post_entry( $post, $post_type, $code );
					if ( null !== $entry ) {
						$entries[] = $entry;
					}
				}
				continue;
			}

			$sitemap_entry = array(
				'loc' => (string) get_permalink( $post ),
			);
			$lastmod       = self::format_gmt_lastmod( (string) $post->post_modified_gmt );
			if ( null !== $lastmod ) {
				$sitemap_entry['lastmod'] = $lastmod;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
			$entries[] = (array) apply_filters( 'wp_sitemaps_posts_entry', $sitemap_entry, $post, $post_type );
		}

		return $entries;
	}

	/**
	 * Account for per-language expansion when paginating integrated taxonomies.
	 */
	public function filter_taxonomies_max_num_pages( mixed $max_num_pages, mixed $taxonomy = '' ): mixed {
		if ( null !== $max_num_pages || ! is_string( $taxonomy ) || ! $this->rewrites->routing_enabled() || ! $this->modes->is_integrated_taxonomy( $taxonomy ) ) {
			return $max_num_pages;
		}
		$active_codes = array_keys( $this->languages->all( true ) );
		if ( array() === $active_codes ) {
			return $max_num_pages;
		}

		$args       = $this->taxonomies_query_args( $taxonomy, count( $active_codes ) );
		$per_page   = max( 1, (int) ( $args['number'] ?? 1 ) );
		$term_count = wp_count_terms( $args );
		if ( is_wp_error( $term_count ) ) {
			return 0;
		}

		return (int) ceil( (int) $term_count / $per_page );
	}

	/**
	 * Expand integrated taxonomies across all active languages.
	 */
	public function filter_taxonomies_url_list( mixed $url_list, mixed $taxonomy = '', mixed $page_num = 1 ): mixed {
		if ( null !== $url_list || ! is_string( $taxonomy ) || ! is_numeric( $page_num ) || ! $this->rewrites->routing_enabled() || ! $this->modes->is_integrated_taxonomy( $taxonomy ) ) {
			return $url_list;
		}
		$page_num     = max( 1, (int) $page_num );
		$active_codes = array_keys( $this->languages->all( true ) );
		if ( array() === $active_codes ) {
			return $url_list;
		}

		$args           = $this->taxonomies_query_args( $taxonomy, count( $active_codes ) );
		$per_page       = max( 1, (int) ( $args['number'] ?? 1 ) );
		$args['fields'] = 'all';
		$args['offset'] = ( $page_num - 1 ) * $per_page;
		$query          = new WP_Term_Query( $args );
		$entries        = array();
		foreach ( (array) $query->terms as $term ) {
			if ( ! $term instanceof WP_Term ) {
				continue;
			}
			foreach ( $active_codes as $code ) {
				$url = $this->links->exact_term_url( $term, $taxonomy, $code );
				if ( '' === $url ) {
					continue;
				}
				$entries[] = $this->context->with_language(
					$code,
					static function () use ( $url, $term, $taxonomy ): array {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
						return (array) apply_filters( 'wp_sitemaps_taxonomies_entry', array( 'loc' => $url ), $term->term_id, $taxonomy, $term );
					}
				);
			}
		}

		return $entries;
	}

	/**
	 * Format a MySQL UTC timestamp into an ISO-8601 sitemap lastmod string.
	 */
	public static function format_gmt_lastmod( string $mysql_gmt ): ?string {
		if ( '' === $mysql_gmt || str_starts_with( $mysql_gmt, '0000-00-00' ) ) {
			return null;
		}
		$date = date_create_immutable( $mysql_gmt, new DateTimeZone( 'UTC' ) );

		return false === $date ? null : (string) wp_date( DATE_W3C, $date->getTimestamp() );
	}

	/**
	 * Build one active language's homepage entry when show_on_front is 'posts'.
	 *
	 * @return array<string, mixed>
	 */
	private function home_entry( string $code ): array {
		return $this->context->with_language(
			$code,
			function (): array {
				$entry        = array(
					'loc' => $this->links->contextual_url( home_url( '/' ) ),
				);
				$latest_posts = new WP_Query(
					array(
						'post_type'              => 'post',
						'post_status'            => 'publish',
						'orderby'                => 'date',
						'order'                  => 'DESC',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				);
				if ( ! empty( $latest_posts->posts ) ) {
					$sorted  = wp_list_sort( $latest_posts->posts, 'post_modified_gmt', 'DESC' );
					$newest  = $sorted[0] ?? null;
					$lastmod = $newest instanceof WP_Post ? self::format_gmt_lastmod( (string) $newest->post_modified_gmt ) : null;
					if ( null !== $lastmod ) {
						$entry['lastmod'] = $lastmod;
					}
				}

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
				return (array) apply_filters( 'wp_sitemaps_posts_show_on_front_entry', $entry );
			}
		);
	}

	/**
	 * Build one integrated post entry for a specific active language.
	 *
	 * @return array<string, mixed>|null
	 */
	private function integrated_post_entry( WP_Post $post, string $post_type, string $code ): ?array {
		$url = $this->links->exact_post_url( $post, $code );
		if ( '' === $url ) {
			return null;
		}
		$entry   = array( 'loc' => $url );
		$lastmod = self::format_gmt_lastmod( (string) $post->post_modified_gmt );
		if ( null !== $lastmod ) {
			$entry['lastmod'] = $lastmod;
		}

		return $this->context->with_language(
			$code,
			static function () use ( $entry, $post, $post_type ): array {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
				return (array) apply_filters( 'wp_sitemaps_posts_entry', $entry, $post, $post_type );
			}
		);
	}

	/**
	 * Build post-sitemap query arguments through WordPress's standard filter.
	 *
	 * @return array<string, mixed>
	 */
	private function posts_query_args( string $post_type, int $language_multiplier ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
		$args = (array) apply_filters(
			'wp_sitemaps_posts_query_args',
			array(
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'post_type'              => $post_type,
				'posts_per_page'         => wp_sitemaps_get_max_urls( 'post' ),
				'post_status'            => array( 'publish' ),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
				'ignore_sticky_posts'    => true,
			),
			$post_type
		);
		if ( 1 < $language_multiplier ) {
			$max                    = max( 1, (int) ( $args['posts_per_page'] ?? wp_sitemaps_get_max_urls( 'post' ) ) );
			$args['posts_per_page'] = max( 1, intdiv( $max, $language_multiplier ) );
		}

		return $args;
	}

	/**
	 * Build taxonomy-sitemap query arguments through WordPress's standard filter.
	 *
	 * @return array<string, mixed>
	 */
	private function taxonomies_query_args( string $taxonomy, int $language_multiplier ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress sitemap filter.
		$args = (array) apply_filters(
			'wp_sitemaps_taxonomies_query_args',
			array(
				'taxonomy'               => $taxonomy,
				'orderby'                => 'term_order',
				'number'                 => wp_sitemaps_get_max_urls( 'term' ),
				'hide_empty'             => true,
				'hierarchical'           => false,
				'update_term_meta_cache' => false,
			),
			$taxonomy
		);
		if ( 1 < $language_multiplier ) {
			$max            = max( 1, (int) ( $args['number'] ?? wp_sitemaps_get_max_urls( 'term' ) ) );
			$args['number'] = max( 1, intdiv( $max, $language_multiplier ) );
		}

		return $args;
	}
}
