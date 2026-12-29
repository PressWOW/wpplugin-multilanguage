<?php
/**
 * Language-aware post slug uniqueness.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use wpdb;

/** Re-evaluates core suffixes within the post's language namespace. */
final class Post_Slug_Filter implements Hookable {

	public function __construct( private Content_Mode_Registry $types, private wpdb $wpdb, private Language_Catalog $languages, private Language_Availability $availability ) {}

	public function register_hooks(): void {
		add_filter( 'wp_unique_post_slug', array( $this, 'filter_slug' ), 10, 6 );
	}

	public function filter_slug( mixed $slug, mixed $post_id = 0, mixed $post_status = '', mixed $post_type = '', mixed $post_parent = 0, mixed $original_slug = '' ): mixed {
		unset( $post_status );
		if ( ! is_string( $slug ) || ! is_numeric( $post_id ) || ! is_string( $post_type ) || ! is_numeric( $post_parent ) || ! is_string( $original_slug ) || 'attachment' === $post_type || ! $this->types->is_linked_post_type( $post_type ) ) {
			return $slug;
		}
		$post_id     = (int) $post_id;
		$post_parent = (int) $post_parent;
		$wpdb        = $this->wpdb;
		$raw_lang    = 0 < $post_id ? $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) ) : null;
		$language    = is_string( $raw_lang ) && 1 === preg_match( '/^[a-z]{2}$/D', $raw_lang ) ? $raw_lang : ( $this->languages->default()->code ?? '' );
		if ( '' === $language || $this->is_core_reserved( $original_slug, $post_type, $post_parent ) ) {
			return $slug;
		}
		$codes     = $this->availability->storage_codes( $language );
		$candidate = $original_slug;
		$suffix    = 2;
		while ( self::has_conflict( $this->wpdb, $candidate, $post_id, $codes, $post_type, $post_parent ) ) {
			$candidate = wp_truncate_slug( $original_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}
		return $candidate;
	}

	/**
	 * Shared language-scoped post_name conflict check for posts and attachments (null post_type).
	 *
	 * @param array<int, string> $codes Storage language codes.
	 */
	public static function has_conflict( wpdb $wpdb, string $slug, int $post_id, array $codes, ?string $post_type = null, int $post_parent = 0 ): bool {
		$slots = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		if ( null === $post_type ) {
			$extra = "(language IS NULL OR language IN ({$slots}))";
			$args  = array_merge( array( $wpdb->posts, $slug, $post_id ), $codes );
		} elseif ( is_post_type_hierarchical( $post_type ) ) {
			$extra = "post_parent = %d AND ((post_type = %s AND language IN ({$slots})) OR post_type = %s)";
			$args  = array_merge( array( $wpdb->posts, $slug, $post_id, $post_parent, $post_type ), $codes, array( 'attachment' ) );
		} else {
			$extra = "post_type = %s AND language IN ({$slots})";
			$args  = array_merge( array( $wpdb->posts, $slug, $post_id, $post_type ), $codes );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Bounded placeholders match args.
		$query = $wpdb->prepare( "SELECT ID FROM %i WHERE post_name = %s AND ID != %d AND {$extra} LIMIT 1", ...$args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return null !== $wpdb->get_var( $query );
	}

	private function is_core_reserved( string $slug, string $post_type, int $post_parent ): bool {
		global $wp_rewrite;
		if ( in_array( $slug, is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : array(), true ) || 'embed' === $slug ) {
			return true;
		}
		if ( is_post_type_hierarchical( $post_type ) ) {
			return (bool) preg_match( "@^({$wp_rewrite->pagination_base})?\\d+$@", $slug ) || (bool) apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $post_type, $post_parent );
		}
		if ( (bool) apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $slug, $post_type ) ) {
			return true;
		}
		if ( 'post' !== $post_type || 1 !== preg_match( '/^[0-9]+$/D', $slug ) ) {
			return false;
		}
		$parts = array_values( array_filter( explode( '/', (string) get_option( 'permalink_structure' ) ) ) );
		$index = array_search( '%postname%', $parts, true );
		return 0 === $index || ( $index && '%year%' === $parts[ $index - 1 ] && 13 > (int) $slug ) || ( $index && '%monthnum%' === $parts[ $index - 1 ] && 32 > (int) $slug );
	}
}
