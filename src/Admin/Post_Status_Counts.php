<?php
/**
 * Language-aware post-status counts for administration lists.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use stdClass;
use WP_Screen;
use wpdb;

final class Post_Status_Counts implements Hookable {

	public function __construct( private Content_Mode_Registry $types, private Language_Query_Context $context, private Backfill_Coordination_Repository $backfills, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		add_filter( 'wp_count_posts', array( $this, 'filter' ), 10, 3 );
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		$post_type = $screen instanceof WP_Screen ? sanitize_key( (string) $screen->post_type ) : '';
		if ( $screen instanceof WP_Screen && 'edit' === $screen->base && '' !== $post_type && $this->types->is_linked_post_type( $post_type ) ) {
			add_filter( 'views_' . $screen->id, array( $this, 'filter_views' ) );
		}
	}

	public function filter( mixed $counts, mixed $post_type = 'post', mixed $permission = '' ): mixed {
		$language = $counts instanceof stdClass && is_string( $post_type ) && is_string( $permission ) ? $this->language_for_screen( $post_type ) : null;
		if ( null === $language || ! is_string( $post_type ) || ! is_string( $permission ) ) {
			return $counts;
		}
		$object       = get_post_type_object( $post_type );
		$scope_author = 'readable' === $permission && is_user_logged_in() && null !== $object && ! current_user_can( $object->cap->read_private_posts );
		$compute      = function () use ( $post_type, $language, $scope_author ): stdClass {
			$author_sql = $scope_author ? $this->wpdb->prepare( " AND (post_status != 'private' OR post_author = %d)", get_current_user_id() ) : '';
			$filtered   = (object) array_fill_keys( get_post_stati(), 0 );
			foreach ( (array) $this->wpdb->get_results( $this->wpdb->prepare( "SELECT post_status, COUNT(*) AS num_posts FROM %i WHERE post_type = %s AND {$this->language_predicate( $post_type, $language )}{$author_sql} GROUP BY post_status", $this->wpdb->posts, $post_type ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Prepared predicates.
				$filtered->{ (string) $row['post_status'] } = $row['num_posts'];
			}
			return $filtered;
		};
		return $this->remember( 'posts', $post_type, $language, $permission . ':' . ( $scope_author ? get_current_user_id() : 0 ), $compute );
	}

	public function filter_views( mixed $views ): mixed {
		$post_type = is_array( $views ) ? sanitize_key( (string) ( List_Table_Support::screen()->post_type ?? '' ) ) : '';
		$language  = '' !== $post_type ? $this->language_for_screen( $post_type ) : null;
		if ( ! is_array( $views ) || null === $language ) {
			return $views;
		}
		$user_id = get_current_user_id();
		if ( 0 < $user_id && isset( $views['mine'] ) && is_string( $views['mine'] ) && str_contains( $views['mine'], '<span class="count">' ) ) {
			$mine          = function () use ( $post_type, $language, $user_id ): int {
				$excluded = array_values( get_post_stati( array( 'show_in_admin_all_list' => false ) ) );
				return (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(1) FROM %i WHERE post_type = %s AND post_author = %d AND post_status NOT IN (' . implode( ', ', array_fill( 0, count( $excluded ), '%s' ) ) . ") AND {$this->language_predicate( $post_type, $language )}", $this->wpdb->posts, $post_type, $user_id, ...$excluded ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Prepared predicate and dynamic exclusion list.
			};
			$views['mine'] = $this->replace_count( $views['mine'], $this->remember( 'mine', $post_type, $language, (string) $user_id, $mine ) );
		}
		if ( 'post' === $post_type && isset( $views['sticky'] ) && is_string( $views['sticky'] ) ) {
			$sticky_ids = array_values( array_filter( array_map( 'absint', (array) get_option( 'sticky_posts', array() ) ) ) );
			sort( $sticky_ids );
			$count = array() === $sticky_ids ? 0 : $this->remember( 'sticky', 'post', $language, md5( implode( ',', $sticky_ids ) ), fn(): int => (int) $this->wpdb->get_var( 'SELECT COUNT(1) FROM ' . $this->wpdb->posts . " WHERE post_type = 'post' AND post_status NOT IN ('trash', 'auto-draft') AND ID IN (" . implode( ', ', $sticky_ids ) . ') AND ' . $this->language_predicate( 'post', $language ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- IDs are absint values and predicate is prepared.
			if ( 0 === $count ) {
				unset( $views['sticky'] );
			} else {
				$views['sticky'] = $this->replace_count( $views['sticky'], $count );
			}
		}
		return $views;
	}

	private function replace_count( string $html, int $count ): string {
		return preg_replace( '/<span class="count">\([^<]*\)<\/span>/', '<span class="count">(' . number_format_i18n( $count ) . ')</span>', $html, 1 ) ?? $html;
	}

	/**
	 * @template T
	 * @param callable():T $compute Value factory on cache miss.
	 * @return T
	 */
	private function remember( string $bucket, string $post_type, string $language, string $extra, callable $compute ): mixed {
		$key    = 'pwmlang_' . $bucket . '_' . md5( $post_type . '|' . $language . '|' . implode( ',', $this->context->storage_codes( $language ) ) . '|' . ( $this->is_backfilling_default( $post_type, $language ) ? '1' : '0' ) . '|' . $extra . '|' . (string) wp_cache_get_last_changed( 'posts' ) . '|' . (int) wp_cache_get( 'version_posts', 'pwmlang_database' ) );
		$cached = wp_cache_get( $key, 'counts' );
		if ( false !== $cached ) {
			$resolved = is_object( $cached ) ? clone $cached : $cached;
			/** @var T $resolved */
			return $resolved;
		}
		$value = $compute();
		wp_cache_set( $key, is_object( $value ) ? clone $value : $value, 'counts' );
		return $value;
	}

	private function language_for_screen( string $post_type ): ?string {
		$screen  = List_Table_Support::screen();
		$current = is_admin() && $this->types->is_linked_post_type( $post_type ) && null !== $screen && 'edit' === $screen->base && $post_type === (string) $screen->post_type ? $this->context->scoped()->current() : null;
		return null === $current || $current->all_languages ? null : $current->code;
	}

	private function language_predicate( string $post_type, string $language ): string {
		$column = $this->wpdb->prepare( '%i.language', $this->wpdb->posts );
		$codes  = array_map( fn( string $code ): string => $this->wpdb->prepare( '%s', $code ), $this->context->storage_codes( $language ) );
		$clause = 1 === count( $codes ) ? "{$column} = {$codes[0]}" : "{$column} IN (" . implode( ', ', $codes ) . ')';
		return $this->is_backfilling_default( $post_type, $language ) ? "({$clause} OR {$column} IS NULL)" : $clause;
	}

	private function is_backfilling_default( string $post_type, string $language ): bool {
		return $this->context->default_code() === $language && $this->backfills->is_backfilling_cached( Linked_Object_Type::post_type( $post_type ) );
	}
}
