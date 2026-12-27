<?php
/**
 * Language-aware post slug uniqueness.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use wpdb;

/**
 * Re-evaluates core suffixes within the post's language namespace.
 */
final class Post_Slug_Filter implements Hookable {

	private wpdb $wpdb;

	public function __construct(
		private Content_Mode_Registry $types,
		wpdb $database,
		private Language_Catalog $languages,
		private Language_Availability $availability
	) {
		$this->wpdb = $database;
	}

	public function register_hooks(): void {
		add_filter( 'wp_unique_post_slug', array( $this, 'filter_slug' ), 10, 6 );
	}

	public function filter_slug(
		mixed $slug,
		mixed $post_id = 0,
		mixed $post_status = '',
		mixed $post_type = '',
		mixed $post_parent = 0,
		mixed $original_slug = ''
	): mixed {
		unset( $post_status );
		if (
			! is_string( $slug )
			|| ! is_numeric( $post_id )
			|| ! is_string( $post_type )
			|| ! is_numeric( $post_parent )
			|| ! is_string( $original_slug )
			|| 'attachment' === $post_type
			|| ! $this->types->is_linked_post_type( $post_type )
		) {
			return $slug;
		}
		$post_id     = (int) $post_id;
		$post_parent = (int) $post_parent;

		$language = $this->post_language( $post_id );
		if ( '' === $language || $this->is_core_reserved( $original_slug, $post_type, $post_parent ) ) {
			return $slug;
		}

		$candidate = $original_slug;
		$suffix    = 2;
		while ( $this->conflicts( $candidate, $post_id, $post_type, $post_parent, $language ) ) {
			$candidate = wp_truncate_slug( $original_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
			++$suffix;
		}

		return $candidate;
	}

	private function post_language( int $post_id ): string {
		$query = $this->wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $this->wpdb->posts, $post_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$language = $this->wpdb->get_var( $query );
		if ( is_string( $language ) && 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
			return $language;
		}
		return $this->languages->default()->code ?? '';
	}

	private function conflicts(
		string $slug,
		int $post_id,
		string $post_type,
		int $post_parent,
		string $language
	): bool {
		$codes        = $this->availability->storage_codes( $language );
		$placeholders = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		if ( is_post_type_hierarchical( $post_type ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is constructed above.
			$sql   = "SELECT ID FROM %i WHERE post_name = %s AND ID != %d AND post_parent = %d AND ((post_type = %s AND language IN ({$placeholders})) OR post_type = %s) LIMIT 1";
			$query = $this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only a constructed placeholder list.
				$sql,
				$this->wpdb->posts,
				$slug,
				$post_id,
				$post_parent,
				$post_type,
				...array_merge( $codes, array( 'attachment' ) )
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder count is constructed above.
			$sql   = "SELECT ID FROM %i WHERE post_name = %s AND post_type = %s AND language IN ({$placeholders}) AND ID != %d LIMIT 1";
			$query = $this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL contains only a constructed placeholder list.
				$sql,
				$this->wpdb->posts,
				$slug,
				$post_type,
				...array_merge( $codes, array( $post_id ) )
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches prepare the query above.
		return null !== $this->wpdb->get_var( $query );
	}

	private function is_core_reserved( string $slug, string $post_type, int $post_parent ): bool {
		global $wp_rewrite;
		$feeds = is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : array();
		if ( in_array( $slug, $feeds, true ) || 'embed' === $slug ) {
			return true;
		}
		if ( is_post_type_hierarchical( $post_type ) ) {
			return (bool) preg_match( "@^({$wp_rewrite->pagination_base})?\\d+$@", $slug )
			|| (bool) apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $post_type, $post_parent );
		}

		return (bool) apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $slug, $post_type )
		|| $this->conflicts_with_date_archive( $slug, $post_type );
	}

	private function conflicts_with_date_archive( string $slug, string $post_type ): bool {
		if ( 'post' !== $post_type || 1 !== preg_match( '/^[0-9]+$/D', $slug ) ) {
			return false;
		}
		$number         = (int) $slug;
		$parts          = array_values( array_filter( explode( '/', (string) get_option( 'permalink_structure' ) ) ) );
		$postname_index = array_search( '%postname%', $parts, true );

		return 0 === $postname_index
		|| ( $postname_index && '%year%' === $parts[ $postname_index - 1 ] && 13 > $number )
		|| ( $postname_index && '%monthnum%' === $parts[ $postname_index - 1 ] && 32 > $number );
	}
}
