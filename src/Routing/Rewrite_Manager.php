<?php
/**
 * Folder rewrite management.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use wpdb;

/**
 * Prefixes core public rewrite rules and flushes only after structural changes.
 */
final class Rewrite_Manager implements Hookable {

	private const FINGERPRINT_OPTION = 'pwmlang_rewrite_fingerprint';

	private static bool $prefixing_suspended = false;

	private bool $flush_pending = false;

	/**
	 * Language folders that must remain explicit 404s in the deactivated ruleset.
	 *
	 * @var array<int, string>
	 */
	private static array $deactivation_codes = array();

	public function __construct(
		private Language_Catalog $languages,
		private Content_Mode_Registry $types,
		private wpdb $wpdb
	) {}

	public function register_hooks(): void {
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'rewrite_rules_array', array( $this, 'prefix_rules' ), 20 );
		add_filter( 'pwmlang_allow_language_activation', array( $this, 'allow_activation' ), PHP_INT_MAX, 2 );
		if (
			is_admin()
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
		) {
			add_action( 'init', array( $this, 'maybe_flush' ), 999 );
		}
		add_action( 'added_option', array( $this, 'flush_after_settings_change' ), PHP_INT_MAX );
		add_action( 'updated_option', array( $this, 'flush_after_settings_change' ), PHP_INT_MAX );
		add_action( 'deleted_option', array( $this, 'flush_after_settings_change' ), PHP_INT_MAX );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'plain_permalink_notice' ) );
		}
	}

	/**
	 * Register the sole public language query variable.
	 */
	public function query_vars( mixed $variables ): mixed {
		if ( ! is_array( $variables ) ) {
			return $variables;
		}
		$variables[] = 'language';

		return array_values( array_unique( $variables ) );
	}

	/**
	 * Place language-prefixed copies before untouched core rules.
	 */
	public function prefix_rules( mixed $rules ): mixed {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		if ( self::$prefixing_suspended ) {
			if ( empty( self::$deactivation_codes ) ) {
				return $rules;
			}
			$capture = '(' . implode(
				'|',
				array_map( static fn( string $code ): string => preg_quote( $code, '#' ), self::$deactivation_codes )
			) . ')';

			return array( '^' . $capture . '(?:/.*)?$' => 'index.php?error=404' ) + $rules;
		}
		if ( ! $this->routing_enabled() ) {
			return $rules;
		}
		$codes = array_keys( $this->languages->all() );
		if ( empty( $codes ) ) {
			return $rules;
		}
		$capture  = '(' . implode( '|', array_map( static fn( string $code ): string => preg_quote( $code, '#' ), $codes ) ) . ')';
		$prefixed = array(
			'^' . $capture . '/?$' => 'index.php?language=$matches[1]',
		);
		foreach ( $rules as $pattern => $query ) {
			if ( ! is_string( $pattern ) || ! is_string( $query ) || ! $this->is_frontend_rule( $pattern, $query ) ) {
				continue;
			}
			$pattern                                     = ltrim( $pattern, '^' );
			$prefixed[ '^' . $capture . '/' . $pattern ] = $this->shift_matches( $query );
		}

		return $prefixed + $rules;
	}

	/**
	 * Prevent a deactivation flush from persisting plugin-owned rewrite rules.
	 *
	 * @param array<int, mixed> $codes Language codes to remove from persisted rules.
	 */
	public static function suspend_prefixing( array $codes = array() ): void {
		self::$prefixing_suspended = true;
		self::$deactivation_codes  = array_values(
			array_unique(
				array_filter(
					$codes,
					static fn( mixed $code ): bool => is_string( $code ) && 1 === preg_match( '/^[a-z]{2}$/D', $code )
				)
			)
		);
	}

	/**
	 * Restore plugin-owned rewrite generation before activation flushes.
	 */
	public static function resume_prefixing(): void {
		self::$prefixing_suspended = false;
		self::$deactivation_codes  = array();
	}

	public function routing_enabled(): bool {
		return '' !== (string) get_option( 'permalink_structure', '' )
		&& null !== $this->languages->default()
		&& ! empty( $this->languages->all( true ) );
	}

	public function allow_activation( mixed $allowed, mixed $code = '' ): bool {
		if ( ! $allowed ) {
			return false;
		}

		return ! is_string( $code ) || ! $this->has_first_segment_conflict( $code );
	}

	public function has_first_segment_conflict( string $code ): bool {
		global $wp_rewrite;

		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return false;
		}
		$reserved = array( 'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'wp-login.php', 'feed', 'author', 'search' );
		foreach ( array( $wp_rewrite->pagination_base ?? 'page', $wp_rewrite->comments_pagination_base ?? 'comment-page' ) as $base ) {
			$reserved[] = (string) $base;
		}
		foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
			if ( is_array( $post_type->rewrite ) && is_string( $post_type->rewrite['slug'] ?? null ) ) {
				$reserved[] = explode( '/', trim( $post_type->rewrite['slug'], '/' ) )[0];
			}
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( is_array( $taxonomy->rewrite ) && is_string( $taxonomy->rewrite['slug'] ?? null ) ) {
				$reserved[] = explode( '/', trim( $taxonomy->rewrite['slug'], '/' ) )[0];
			}
		}
		$registered_rules = array_merge(
			is_array( $wp_rewrite->extra_rules_top ) ? $wp_rewrite->extra_rules_top : array(),
			is_array( $wp_rewrite->extra_rules ) ? $wp_rewrite->extra_rules : array(),
			is_array( $wp_rewrite->non_wp_rules ) ? $wp_rewrite->non_wp_rules : array()
		);
		foreach ( array_keys( $registered_rules ) as $pattern ) {
			$first = explode( '/', ltrim( $pattern, '^' ), 2 )[0];
			if ( 1 === preg_match( '/^[a-z0-9._-]+$/i', $first ) ) {
				$reserved[] = $first;
			}
		}
		if ( in_array( $code, array_filter( array_unique( $reserved ) ), true ) ) {
			return true;
		}
		if (
			$this->post_slug_exists(
				$code,
				array( 'page' ),
				array( 'publish', 'private', 'draft', 'pending', 'future' ),
				0
			)
		) {
			return true;
		}

		return $this->has_dynamic_first_segment( $code );
	}

	/**
	 * Check only content capable of putting the proposed code in segment one.
	 */
	private function has_dynamic_first_segment( string $code ): bool {
		$structure = trim( (string) get_option( 'permalink_structure', '' ), '/' );
		$first     = explode( '/', $structure, 2 )[0];
		if ( '%postname%' === $first || '%pagename%' === $first ) {
			$post_types = array_values( get_post_types( array( 'publicly_queryable' => true ), 'names' ) );
			if ( $this->post_slug_exists( $code, $post_types, array( 'publish', 'private' ) ) ) {
				return true;
			}
		}
		if ( '%category%' === $first && $this->term_slug_exists( $code, 'category' ) ) {
			return true;
		}
		if ( '%author%' === $first && $this->author_slug_exists( $code ) ) {
			return true;
		}

		return $this->has_dynamic_taxonomy_segment( $code );
	}

	/**
	 * Check taxonomies whose archive structure starts directly with the term.
	 */
	private function has_dynamic_taxonomy_segment( string $code ): bool {
		global $wp_rewrite;

		foreach ( get_taxonomies( array( 'publicly_queryable' => true ), 'names' ) as $taxonomy ) {
			$structure = trim( (string) $wp_rewrite->get_extra_permastruct( $taxonomy ), '/' );
			$first     = explode( '/', $structure, 2 )[0];
			if ( '%' . $taxonomy . '%' === $first && $this->term_slug_exists( $code, $taxonomy ) ) {
				return true;
			}
		}

		return false;
	}

	private function term_slug_exists( string $code, string $taxonomy ): bool {
		$wpdb = $this->wpdb;

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON t.term_id = tt.term_id WHERE t.slug = %s AND tt.taxonomy = %s LIMIT 1',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				$code,
				$taxonomy
			)
		);
	}

	/**
	 * Use the post-name index and stop after the first matching route.
	 *
	 * @param array<int, string> $post_types Public post types.
	 * @param array<int, string> $statuses   Routable statuses.
	 */
	private function post_slug_exists( string $code, array $post_types, array $statuses, ?int $parent_id = null ): bool {
		$wpdb = $this->wpdb;

		if ( empty( $post_types ) || empty( $statuses ) ) {
			return false;
		}
		$type_placeholders   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$status_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$parent_clause       = null === $parent_id ? '' : ' AND post_parent = %d';
		$query               = "SELECT ID FROM %i WHERE post_name = %s AND post_type IN ({$type_placeholders}) AND post_status IN ({$status_placeholders}){$parent_clause} LIMIT 1";
		$arguments           = array_merge( array( $wpdb->posts, $code ), $post_types, $statuses );
		if ( null !== $parent_id ) {
			$arguments[] = $parent_id;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The dynamic placeholder list is passed through prepare() here.
		return null !== $wpdb->get_var( $wpdb->prepare( $query, $arguments ) );
	}

	private function author_slug_exists( string $code ): bool {
		$wpdb = $this->wpdb;

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE user_nicename = %s LIMIT 1',
				$wpdb->users,
				$code
			)
		);
	}

	/**
	 * Language settings changed on this request, whatever code path (REST,
	 * admin, CLI, jobs) committed them: refresh the rules once at shutdown,
	 * after every write of the request has landed. maybe_flush() still
	 * flushes only when the structural fingerprint differs.
	 */
	public function flush_after_settings_change( mixed $option ): void {
		if ( Settings_Repository::OPTION !== $option || $this->flush_pending ) {
			return;
		}
		$this->flush_pending = true;
		add_action( 'shutdown', array( $this, 'flush_pending_settings_change' ) );
	}

	public function flush_pending_settings_change(): void {
		if ( ! $this->flush_pending ) {
			return;
		}
		$this->flush_pending = false;
		remove_action( 'shutdown', array( $this, 'flush_pending_settings_change' ) );
		$this->maybe_flush();
	}

	public function maybe_flush(): void {
		$languages = array_keys( $this->languages->all() );
		$posts     = array_values( array_unique( $this->types->linked_post_types() ) );
		$terms     = array_values( array_unique( $this->types->linked_taxonomies() ) );
		$retired   = $this->languages->retired_codes();
		sort( $languages, SORT_STRING );
		sort( $posts, SORT_STRING );
		sort( $terms, SORT_STRING );
		sort( $retired, SORT_STRING );
		$fingerprint = hash(
			'sha256',
			wp_json_encode(
				array(
					'permalink' => get_option( 'permalink_structure', '' ),
					'home_path' => (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ),
					'languages' => $languages,
					'retired'   => $retired,
					'posts'     => $posts,
					'terms'     => $terms,
				)
			)
		);
		if ( hash_equals( (string) get_option( self::FINGERPRINT_OPTION, '' ), $fingerprint ) ) {
			return;
		}
		update_option( self::FINGERPRINT_OPTION, $fingerprint, false );
		flush_rewrite_rules( false );
	}

	public function plain_permalink_notice(): void {
		if ( '' !== (string) get_option( 'permalink_structure', '' ) || empty( $this->languages->all( true ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'PressWOW Multi-Language requires pretty permalinks. Language-folder routing is currently disabled.', 'presswow-multilanguage' )
		);
	}

	private function shift_matches( string $query ): string {
		return (string) preg_replace_callback(
			'/\\$matches\\[(\\d+)\\]/',
			static fn( array $matches ): string => '$matches[' . ( (int) $matches[1] + 1 ) . ']',
			$query
		) . ( str_contains( $query, '?' ) ? '&' : '?' ) . 'language=$matches[1]';
	}

	private function is_frontend_rule( string $pattern, string $query ): bool {
		$query_string = (string) wp_parse_url( $query, PHP_URL_QUERY );
		$variables    = array();
		wp_parse_str( $query_string, $variables );
		foreach ( array_keys( $variables ) as $key ) {
			if (
				in_array( $key, array( 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'robots', 'favicon', 'rest_route' ), true )
				|| 1 === preg_match( '/(?:^|_)sitemap(?:_|$)/', $key )
			) {
				return false;
			}
		}
		return 'old' !== ( $variables['feed'] ?? null )
		&& '403' !== (string) ( $variables['error'] ?? '' )
		&& 'true' !== ( $variables['signup'] ?? null )
		&& 'true' !== ( $variables['activate'] ?? null )
		&& 'true' !== ( $variables['register'] ?? null );
	}
}
