<?php
/**
 * Folder rewrite management.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use wpdb;

/** Prefixes core public rewrite rules and flushes only after structural changes. */
final class Rewrite_Manager implements Hookable {

	private const FINGERPRINT_OPTION = 'pwmlang_rewrite_fingerprint';

	private static bool $prefixing_suspended = false;
	private bool $flush_pending              = false;

	/** @var array<int, string> */
	private static array $deactivation_codes = array();

	public function __construct( private Language_Catalog $languages, private Content_Mode_Registry $types, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		foreach ( array( array( 'query_vars', 'query_vars', 10, 1 ), array( 'rewrite_rules_array', 'prefix_rules', 20, 1 ), array( 'pwmlang_allow_language_activation', 'allow_activation', PHP_INT_MAX, 2 ), array( 'added_option', 'flush_after_settings_change', PHP_INT_MAX, 1 ), array( 'updated_option', 'flush_after_settings_change', PHP_INT_MAX, 1 ), array( 'deleted_option', 'flush_after_settings_change', PHP_INT_MAX, 1 ) ) as list( $hook, $method, $prio, $args ) ) {
			add_filter( $hook, array( $this, $method ), $prio, $args );
		}
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', array( $this, 'maybe_flush' ), 999 );
		}
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'plain_permalink_notice' ) );
		}
	}

	public function query_vars( mixed $variables ): mixed {
		return is_array( $variables ) ? array_values( array_unique( array_merge( $variables, array( 'language' ) ) ) ) : $variables;
	}

	public function prefix_rules( mixed $rules ): mixed {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		if ( self::$prefixing_suspended ) {
			return array() === self::$deactivation_codes ? $rules : array( '^' . $this->code_capture( self::$deactivation_codes ) . '(?:/.*)?$' => 'index.php?error=404' ) + $rules;
		}
		$codes = $this->routing_enabled() ? array_keys( $this->languages->all() ) : array();
		if ( array() === $codes ) {
			return $rules;
		}
		$capture  = $this->code_capture( $codes );
		$prefixed = array( '^' . $capture . '/?$' => 'index.php?language=$matches[1]' );
		foreach ( $rules as $pattern => $query ) {
			if ( is_string( $pattern ) && is_string( $query ) && $this->is_frontend_rule( $query ) ) {
				$prefixed[ '^' . $capture . '/' . ltrim( $pattern, '^' ) ] = (string) preg_replace_callback( '/\\$matches\\[(\\d+)\\]/', static fn( array $m ): string => '$matches[' . ( (int) $m[1] + 1 ) . ']', $query ) . ( str_contains( $query, '?' ) ? '&' : '?' ) . 'language=$matches[1]';
			}
		}
		return $prefixed + $rules;
	}

	/** @param array<int, mixed> $codes Language codes to remove from persisted rules. */
	public static function suspend_prefixing( array $codes = array() ): void {
		self::$prefixing_suspended = true;
		self::$deactivation_codes  = array_values( array_unique( array_filter( $codes, static fn( mixed $code ): bool => is_string( $code ) && 1 === preg_match( '/^[a-z]{2}$/D', $code ) ) ) );
	}

	public static function resume_prefixing(): void {
		self::$prefixing_suspended = false;
		self::$deactivation_codes  = array();
	}

	public function routing_enabled(): bool {
		return '' !== (string) get_option( 'permalink_structure', '' ) && null !== $this->languages->default() && array() !== $this->languages->all( true );
	}

	public function allow_activation( mixed $allowed, mixed $code = '' ): bool {
		return (bool) $allowed && ( ! is_string( $code ) || ! $this->has_first_segment_conflict( $code ) );
	}

	public function has_first_segment_conflict( string $code ): bool {
		global $wp_rewrite;
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return false;
		}
		$reserved = array( 'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'wp-login.php', 'feed', 'author', 'search', (string) ( $wp_rewrite->pagination_base ?? 'page' ), (string) ( $wp_rewrite->comments_pagination_base ?? 'comment-page' ) );
		foreach ( array_merge( get_post_types( array(), 'objects' ), get_taxonomies( array(), 'objects' ) ) as $object ) {
			if ( is_array( $object->rewrite ) && is_string( $object->rewrite['slug'] ?? null ) ) {
				$reserved[] = explode( '/', trim( $object->rewrite['slug'], '/' ) )[0];
			}
		}
		foreach ( array_keys( array_merge( is_array( $wp_rewrite->extra_rules_top ) ? $wp_rewrite->extra_rules_top : array(), is_array( $wp_rewrite->extra_rules ) ? $wp_rewrite->extra_rules : array(), is_array( $wp_rewrite->non_wp_rules ) ? $wp_rewrite->non_wp_rules : array() ) ) as $pattern ) {
			$first = explode( '/', ltrim( (string) $pattern, '^' ), 2 )[0];
			if ( 1 === preg_match( '/^[a-z0-9._-]+$/i', $first ) ) {
				$reserved[] = $first;
			}
		}
		if ( in_array( $code, array_filter( array_unique( $reserved ) ), true ) || $this->post_slug_exists( $code, array( 'page' ), array( 'publish', 'private', 'draft', 'pending', 'future' ), 0 ) ) {
			return true;
		}
		$first = explode( '/', trim( (string) get_option( 'permalink_structure', '' ), '/' ), 2 )[0];
		if ( ( '%postname%' === $first || '%pagename%' === $first ) && $this->post_slug_exists( $code, array_values( get_post_types( array( 'publicly_queryable' => true ), 'names' ) ), array( 'publish', 'private' ) ) ) {
			return true;
		}
		$wpdb = $this->wpdb;
		if ( ( '%category%' === $first && $this->term_slug_exists( $code, 'category' ) ) || ( '%author%' === $first && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE user_nicename = %s LIMIT 1', $wpdb->users, $code ) ) ) ) {
			return true;
		}
		foreach ( get_taxonomies( array( 'publicly_queryable' => true ), 'names' ) as $taxonomy ) {
			$expected = '%' . $taxonomy . '%';
			if ( explode( '/', trim( (string) $wp_rewrite->get_extra_permastruct( $taxonomy ), '/' ), 2 )[0] === $expected && $this->term_slug_exists( $code, $taxonomy ) ) {
				return true;
			}
		}
		return false;
	}

	public function flush_after_settings_change( mixed $option ): void {
		if ( Settings_Repository::OPTION === $option && ! $this->flush_pending ) {
			$this->flush_pending = true;
			add_action( 'shutdown', array( $this, 'flush_pending_settings_change' ) );
		}
	}

	public function flush_pending_settings_change(): void {
		if ( $this->flush_pending ) {
			$this->flush_pending = false;
			remove_action( 'shutdown', array( $this, 'flush_pending_settings_change' ) );
			$this->maybe_flush();
		}
	}

	public function maybe_flush(): void {
		$sort        = static function ( array $items ): array {
			$items = array_values( array_unique( $items ) );
			sort( $items, SORT_STRING );
			return $items;
		};
		$fingerprint = hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'permalink' => get_option( 'permalink_structure', '' ),
					'home_path' => (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ),
					'languages' => $sort( array_keys( $this->languages->all() ) ),
					'retired'   => $sort( $this->languages->retired_codes() ),
					'posts'     => $sort( $this->types->linked_post_types() ),
					'terms'     => $sort( $this->types->linked_taxonomies() ),
				)
			)
		);
		if ( ! hash_equals( (string) get_option( self::FINGERPRINT_OPTION, '' ), $fingerprint ) ) {
			update_option( self::FINGERPRINT_OPTION, $fingerprint, false );
			flush_rewrite_rules( false );
		}
	}

	public function plain_permalink_notice(): void {
		if ( '' === (string) get_option( 'permalink_structure', '' ) && array() !== $this->languages->all( true ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'PressWOW Multi-Language requires pretty permalinks. Language-folder routing is currently disabled.', 'presswow-multilanguage' ) );
		}
	}

	/** @param array<int, string> $codes Language codes. */
	private function code_capture( array $codes ): string {
		return '(' . implode( '|', array_map( static fn( string $code ): string => preg_quote( $code, '#' ), $codes ) ) . ')';
	}

	private function term_slug_exists( string $code, string $taxonomy ): bool {
		$wpdb = $this->wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON t.term_id = tt.term_id WHERE t.slug = %s AND tt.taxonomy = %s LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $code, $taxonomy ) );
	}

	/**
	 * @param array<int, string> $post_types Public post types.
	 * @param array<int, string> $statuses   Routable statuses.
	 */
	private function post_slug_exists( string $code, array $post_types, array $statuses, ?int $parent_id = null ): bool {
		if ( array() === $post_types || array() === $statuses ) {
			return false;
		}
		$wpdb       = $this->wpdb;
		$t_slots    = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$s_slots    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args       = array_merge( array( $wpdb->posts, $code ), $post_types, $statuses, null === $parent_id ? array() : array( $parent_id ) );
		$parent_sql = null === $parent_id ? '' : ' AND post_parent = %d';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded placeholders match args.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM %i WHERE post_name = %s AND post_type IN ({$t_slots}) AND post_status IN ({$s_slots}){$parent_sql} LIMIT 1", $args ) );
	}

	private function is_frontend_rule( string $query ): bool {
		$vars = array();
		wp_parse_str( (string) wp_parse_url( $query, PHP_URL_QUERY ), $vars );
		return ! array_any( array_keys( $vars ), static fn( int|string $key ): bool => in_array( $key, array( 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'robots', 'favicon', 'rest_route' ), true ) || 1 === preg_match( '/(?:^|_)sitemap(?:_|$)/', (string) $key ) ) && 'old' !== ( $vars['feed'] ?? null ) && '403' !== (string) ( $vars['error'] ?? '' ) && 'true' !== ( $vars['signup'] ?? null ) && 'true' !== ( $vars['activate'] ?? null ) && 'true' !== ( $vars['register'] ?? null );
	}
}
