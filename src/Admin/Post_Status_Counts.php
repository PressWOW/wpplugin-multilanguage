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
use wpdb;

/** Keeps WordPress status-view totals aligned with the selected admin language. */
final class Post_Status_Counts implements Hookable {

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Query_Context $context,
		private Backfill_Coordination_Repository $backfills,
		private wpdb $wpdb
	) {}

	public function register_hooks(): void {
		add_filter( 'wp_count_posts', array( $this, 'filter' ), 10, 3 );
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		$post_type = sanitize_key( (string) $screen->post_type );
		if ( 'edit' !== $screen->base || '' === $post_type || ! $this->types->is_linked_post_type( $post_type ) ) {
			return;
		}

		add_filter( 'views_' . $screen->id, array( $this, 'filter_views' ) );
	}

	public function filter( mixed $counts, mixed $post_type = 'post', mixed $permission = '' ): mixed {
		if ( ! $counts instanceof stdClass || ! is_string( $post_type ) || ! is_string( $permission ) ) {
			return $counts;
		}
		$language = $this->language_for_screen( $post_type );
		if ( null === $language ) {
			return $counts;
		}

		$predicate = $this->language_predicate( $post_type, $language );
		$object    = get_post_type_object( $post_type );
		if (
			'readable' === $permission
			&& is_user_logged_in()
			&& null !== $object
			&& ! current_user_can( $object->cap->read_private_posts )
		) {
			$query = "
				SELECT post_status, COUNT(*) AS num_posts
				FROM (
					SELECT post_status
					FROM {$this->wpdb->posts}
					WHERE post_type = %s AND post_status != 'private' AND {$predicate}
					UNION ALL
					SELECT post_status
					FROM {$this->wpdb->posts}
					WHERE post_type = %s AND post_status = 'private' AND post_author = %d AND {$predicate}
				) AS filtered_posts
				GROUP BY post_status
			";
			$args  = array( $post_type, $post_type, get_current_user_id() );
		} else {
			$query = "
				SELECT post_status, COUNT(*) AS num_posts
				FROM {$this->wpdb->posts}
				WHERE post_type = %s AND {$predicate}
				GROUP BY post_status
			";
			$args  = array( $post_type );
		}

		$filtered = (object) array_fill_keys( get_post_stati(), 0 );
		$results  = (array) $this->wpdb->get_results(
			$this->wpdb->prepare( $query, ...$args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query contains fixed SQL plus prepared language predicates.
			ARRAY_A
		);
		foreach ( $results as $row ) {
			$filtered->{ (string) $row['post_status'] } = $row['num_posts'];
		}

		return $filtered;
	}

	public function filter_views( mixed $views ): mixed {
		if ( ! is_array( $views ) ) {
			return $views;
		}
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = $screen instanceof \WP_Screen ? sanitize_key( (string) $screen->post_type ) : '';
		$language  = '' !== $post_type ? $this->language_for_screen( $post_type ) : null;
		if ( null === $language ) {
			return $views;
		}

		$user_id = get_current_user_id();
		if ( 0 < $user_id && isset( $views['mine'] ) && is_string( $views['mine'] ) && str_contains( $views['mine'], '<span class="count">' ) ) {
			$excluded     = array_values( get_post_stati( array( 'show_in_admin_all_list' => false ) ) );
			$placeholders = implode( ', ', array_fill( 0, count( $excluded ), '%s' ) );
			$predicate    = $this->language_predicate( $post_type, $language );
			$query        = "
				SELECT COUNT(1)
				FROM {$this->wpdb->posts}
				WHERE post_type = %s
					AND post_author = %d
					AND post_status NOT IN ({$placeholders})
					AND {$predicate}
			";
			$args         = array_merge( array( $post_type, $user_id ), $excluded );
			$count        = (int) $this->wpdb->get_var(
				$this->wpdb->prepare( $query, ...$args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query contains fixed SQL plus prepared status and language predicates.
			);
			$replacement  = '<span class="count">(' . number_format_i18n( $count ) . ')</span>';
			$mine         = preg_replace( '/<span class="count">\([^<]*\)<\/span>/', $replacement, $views['mine'], 1 );
			if ( is_string( $mine ) ) {
				$views['mine'] = $mine;
			}
		}

		if ( 'post' === $post_type && isset( $views['sticky'] ) && is_string( $views['sticky'] ) ) {
			$count = $this->sticky_count( $language );
			if ( 0 === $count ) {
				unset( $views['sticky'] );
			} else {
				$replacement = '<span class="count">(' . number_format_i18n( $count ) . ')</span>';
				$sticky      = preg_replace( '/<span class="count">\([^<]*\)<\/span>/', $replacement, $views['sticky'], 1 );
				if ( is_string( $sticky ) ) {
					$views['sticky'] = $sticky;
				}
			}
		}

		return $views;
	}

	private function language_for_screen( string $post_type ): ?string {
		if ( ! is_admin() || ! $this->types->is_linked_post_type( $post_type ) ) {
			return null;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'edit' !== $screen->base || $post_type !== (string) $screen->post_type ) {
			return null;
		}
		$current = $this->context->scoped()->current();

		return $current->all_languages || null === $current->code ? null : $current->code;
	}

	private function language_predicate( string $post_type, string $language ): string {
		$column = $this->wpdb->prepare( '%i.language', $this->wpdb->posts );
		$codes  = array_map( fn( string $code ): string => $this->wpdb->prepare( '%s', $code ), $this->context->storage_codes( $language ) );
		$clause = 1 === count( $codes )
		? $column . ' = ' . $codes[0]
		: $column . ' IN (' . implode( ', ', $codes ) . ')';
		if (
			$this->context->default_code() === $language
			&& $this->backfills->is_backfilling_cached( Linked_Object_Type::post_type( $post_type ) )
		) {
			$clause = '(' . $clause . ' OR ' . $column . ' IS NULL)';
		}

		return $clause;
	}

	private function sticky_count( string $language ): int {
		$sticky_ids = array_values( array_filter( array_map( 'absint', (array) get_option( 'sticky_posts', array() ) ) ) );
		if ( array() === $sticky_ids ) {
			return 0;
		}

		$ids       = implode( ', ', $sticky_ids );
		$predicate = $this->language_predicate( 'post', $language );
		$query     = "
			SELECT COUNT( 1 )
			FROM {$this->wpdb->posts}
			WHERE post_type = 'post'
			AND post_status NOT IN ('trash', 'auto-draft')
			AND ID IN ({$ids})
			AND {$predicate}
		";

		return (int) $this->wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- IDs are absint values and the language predicate is prepared above.
	}
}
